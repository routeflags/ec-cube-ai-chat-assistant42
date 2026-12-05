<?php

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Plugin\AiChatAssistant42\Service;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Customer;
use Eccube\Entity\Payment;
use Eccube\Repository\CustomerRepository;
use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Entity\OrderDraftItem;
use Plugin\AiChatAssistant42\Repository\OrderDraftRepository;

/**
 * `prepare_order` の本体。
 *
 * 注文は作らない。金額と明細・届け先・支払方法を提示し、確定用の 1 回きりの token を返す。
 * 会員（誰の注文か）は OAuth トークンから決まり、ツール引数では受け取らない。
 *
 * 検証順は「引数 → 会員 → 明細 → 商品/在庫 → 届け先 → 支払方法 → 合計上限」。
 * 途中で失敗したらドラフトを作らない（中途半端な行を残さない）。
 * 想定内の失敗は例外ではなく `['error' => ...]` で返す（D-12）。
 */
class OrderPreparationService
{
    /** token のエントロピー（base64url で 43 文字になる）。 */
    private const TOKEN_BYTES = 32;

    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private OrderDraftRepository $orderDraftRepository,
        private CustomerRepository $customerRepository,
        private OrderCatalogService $orderCatalogService,
        private OrderPaymentResolver $orderPaymentResolver,
        private OrderFlowInterface $orderFlow,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<mixed>
     */
    public function prepare(int $customerId, array $args): array
    {
        try {
            $items = $this->normalizeItems($args['items'] ?? null);
            $customer = $this->loadCustomer($customerId);
            $lines = $this->orderCatalogService->resolve($items);
            [$prefId, $addr01, $addr02] = $this->resolveShippingAddress($customer, $args['shipping'] ?? null);

            $payment = $this->orderPaymentResolver->select($this->orderCatalogService->saleTypeId($lines));
            if ($payment === null) {
                return ['error' => OrderToolMessages::ORDERING_UNAVAILABLE];
            }

            // token はここで 1 度だけ作る。DB に入るのはハッシュだけで、生値は応答にだけ載せる。
            $token = $this->generateToken();
            $draft = $this->createDraft(
                $customerId,
                $lines,
                $prefId,
                $addr01,
                $addr02,
                $payment,
                $this->hashToken($token)
            );

            // 金額は EC-CUBE 本体と同じ計算で出す。一時受注に対して validate するだけで、
            // 受注もドラフトもこの時点では保存しない（R-01）。
            $amounts = OrderAmounts::fromOrder($this->orderFlow->apply($draft));

            $limitError = $this->orderPaymentResolver->checkLimits($payment, $amounts);
            if ($limitError !== null) {
                return ['error' => $limitError];
            }

            $this->persistDraft($draft, $amounts);

            return $this->buildResponse($draft, $lines, $payment, $token, $amounts);
        } catch (OrderRejectedException $e) {
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * token の生値。DB には SHA-256 hex だけを入れる。
     */
    private function generateToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::TOKEN_BYTES)), '+/', '-_'), '=');
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * ドラフトを組む（まだ保存しない）。
     *
     * @param OrderLine[] $lines
     */
    private function createDraft(
        int $customerId,
        array $lines,
        int $prefId,
        string $addr01,
        ?string $addr02,
        Payment $payment,
        string $tokenHash
    ): OrderDraft {
        $now = new \DateTimeImmutable();

        return (new OrderDraft())
            ->setCustomerId($customerId)
            ->setTokenHash($tokenHash)
            ->setPaymentId((int) $payment->getId())
            ->setPrefId($prefId)
            ->setAddr01($addr01)
            ->setAddr02($addr02)
            ->setExpiresAt($now->modify('+' . OrderDraft::DRAFT_TTL_MINUTES . ' minutes'))
            ->setStatus(OrderDraft::STATUS_PREPARED)
            ->setCreateDate($now)
            ->setUpdateDate($now)
            ->setOrderLines($lines);
    }

    /**
     * ドラフトと明細を保存する。
     *
     * 古いドラフトの失効は**挿入前**に行う（後だと新しい行まで失効する）。
     * 行は消さずに `expired` に倒す（監査のため、計画 D-14）。
     *
     * @param OrderLine[] $lines
     */
    private function persistDraft(OrderDraft $draft, OrderAmounts $amounts): void
    {
        $draft->setSubtotal($amounts->subtotal())
            ->setDeliveryFeeTotal($amounts->deliveryFeeTotal())
            ->setCharge($amounts->charge())
            ->setTax($amounts->tax())
            ->setTotal($amounts->total());

        $this->orderDraftRepository->expirePreparedForCustomer($draft->getCustomerId());

        $this->entityManager->persist($draft);
        $this->entityManager->flush();

        $draftId = (int) $draft->getId();
        foreach ($draft->getOrderLines() as $line) {
            $this->entityManager->persist(
                (new OrderDraftItem())
                    ->setDraftId($draftId)
                    ->setProductClassId($line->productClassId())
                    ->setQuantity($line->quantity())
                    ->setUnitPrice($line->unitPrice())
            );
        }
        $this->entityManager->flush();

        // ここでは生 token を返さない。返す経路を 1 つ（prepare の応答）に限定する。
    }

    /**
     * 応答。生 token を含むのはこの 1 回だけ。
     *
     * @param OrderLine[] $lines
     *
     * @return array<string, mixed>
     */
    private function buildResponse(
        OrderDraft $draft,
        array $lines,
        Payment $payment,
        string $token,
        OrderAmounts $amounts
    ): array {
        $expiresAt = $draft->getExpiresAt();

        return [
            'prepared' => true,
            'token' => $token,
            'expires_at' => $expiresAt instanceof \DateTimeInterface
                ? $expiresAt->format(self::DATETIME_FORMAT)
                : null,
            'amounts' => $amounts->toArray(),
            'items' => array_map(static fn (OrderLine $line): array => $line->toArray(), $lines),
            'shipping' => [
                'pref_id' => $draft->getPrefId(),
                'addr01' => $draft->getAddr01(),
                'addr02' => $draft->getAddr02(),
            ],
            'payment' => ['method' => (string) $payment->getMethod()],
            'note' => OrderToolMessages::PREPARE_NOTE,
        ];
    }

    /**
     * items 引数を `{product_class_id, quantity}` の配列に正規化する。
     *
     * AI が形を間違えてくる前提なので、エラーメッセージに添字を入れて返し、
     * 呼び出し側がそのまま直せるようにする。`(int) null = 0` のような黙った変換を避けるため、
     * int か整数文字列以外は受け付けない（小数の数量も拒否）。
     *
     * @return array<int, array{product_class_id: int, quantity: int}>
     */
    private function normalizeItems(mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            throw new OrderRejectedException(OrderToolMessages::ITEMS_EMPTY);
        }

        $items = [];
        foreach (array_values($raw) as $index => $item) {
            $productClassId = is_array($item) ? $this->positiveInt($item['product_class_id'] ?? null) : null;
            if ($productClassId === null) {
                throw new OrderRejectedException(sprintf(OrderToolMessages::ITEM_PRODUCT_CLASS_REQUIRED, $index));
            }

            $quantity = $this->positiveInt($item['quantity'] ?? null);
            if ($quantity === null) {
                throw new OrderRejectedException(sprintf(OrderToolMessages::ITEM_QUANTITY_INVALID, $index));
            }

            $items[] = [
                'product_class_id' => $productClassId,
                'quantity' => $quantity,
            ];
        }

        return $items;
    }

    /**
     * 正の整数だけを受け付ける。小数・空文字・配列・真偽値は null。
     */
    private function positiveInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (!is_string($value)) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($parsed) && $parsed > 0 ? $parsed : null;
    }

    private function loadCustomer(int $customerId): Customer
    {
        $customer = $this->customerRepository->find($customerId);
        if (!$customer instanceof Customer) {
            throw new OrderRejectedException(OrderToolMessages::MEMBER_NOT_FOUND);
        }

        return $customer;
    }

    /**
     * 届け先（1 配送）。引数に無い項目は会員の既定の届け先で埋める。
     *
     * 都道府県と住所1 が埋まらない会員は受注を作れないので、ここで弾く（設計書 §6）。
     *
     * @return array{0: int, 1: string, 2: string|null}
     */
    private function resolveShippingAddress(Customer $customer, mixed $shipping): array
    {
        $shipping = is_array($shipping) ? $shipping : [];

        $defaultPref = $customer->getPref();
        $prefId = $defaultPref === null ? null : (int) $defaultPref->getId();

        $rawPrefId = $shipping['pref_id'] ?? null;
        if ($rawPrefId !== null && $rawPrefId !== '') {
            $prefId = $this->positiveInt($rawPrefId);
            if ($prefId === null) {
                throw new OrderRejectedException(OrderToolMessages::SHIPPING_PREF_INVALID);
            }
        }

        $addr01 = $this->textOrFallback($shipping['addr01'] ?? null, $customer->getAddr01());
        $addr02 = $this->textOrFallback($shipping['addr02'] ?? null, $customer->getAddr02());

        if ($prefId === null || $prefId <= 0 || $addr01 === null) {
            throw new OrderRejectedException(OrderToolMessages::SHIPPING_REQUIRED);
        }

        return [$prefId, $addr01, $addr02];
    }

    /**
     * 引数の文字列があればそれを、無ければ会員の値を使う。空白だけは「未指定」として扱う。
     */
    private function textOrFallback(mixed $provided, mixed $fallback): ?string
    {
        $text = is_string($provided) ? trim($provided) : '';
        if ($text !== '') {
            return $text;
        }

        $fallbackText = is_string($fallback) ? trim($fallback) : '';

        return $fallbackText === '' ? null : $fallbackText;
    }
}
