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

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Order;
use Eccube\Entity\Payment;
use Eccube\Service\MailService;
use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Repository\OrderDraftRepository;
use Psr\Log\LoggerInterface;

/**
 * `place_order` の本体。
 *
 * token は 1 回だけ・15 分で失効。誰の注文かは OAuth トークンの会員で決まる。
 *
 * 手順（設計書 §4・計画 R-02 / R-03）:
 *
 * 1. `token_hash` と会員でドラフトを引く（prepared かつ期限内）
 * 2. 条件付き UPDATE で `prepared → placing` を取れた 1 本だけが続行する（二重実行の排他）
 * 3. 商品の在庫・公開状態・販売制限と支払方法の設定を再検証する
 * 4. 受注を作って購入フローを適用する（採番 → validate → 在庫減算 → 確定）
 * 5. 金額 5 つが提示額と一致するか確かめる。違えばローノバックして作り直させる
 * 6. 合計上限（プラグイン 5 万円と支払方法の rule_min/max）を確かめる
 * 7. ドラフトを `placed` にしてコミット
 * 8. コミット後に注文完了メールを送る（失敗しても注文は成立させる）
 *
 * 途中で止める場合はすべて例外にして 1 か所でローノバックする。EC-CUBE はリクエストを
 * トランザクションで括っているため、入れ子のときは `setRollbackOnly()` で外側ごと
 * 巻き戻す（DBAL の `commit()` は rollback-only なら `rollBack()` になる）。
 * ここを誤ると「注文番号の無い受注（`order_status_id = 8`）」が残る。
 */
class OrderPlacementService
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private OrderDraftRepository $orderDraftRepository,
        private OrderCatalogService $orderCatalogService,
        private OrderPaymentResolver $orderPaymentResolver,
        private OrderFlowInterface $orderFlow,
        private EntityManagerInterface $entityManager,
        private LoggerInterface $logger,
        // カタログだけの構成（メールサービスなし）でも起動できるよう nullable。
        private ?MailService $mailService = null,
    ) {
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<mixed>
     */
    public function place(int $customerId, array $args): array
    {
        $token = is_string($args['token'] ?? null) ? trim($args['token']) : '';
        if ($token === '') {
            // input_schema.required でも弾くが、空文字で呼ばれた場合の防御。
            return ['error' => OrderToolMessages::DRAFT_NOT_FOUND];
        }

        $draftId = null;
        // catch は必ず return するので、try を抜けた時点では必ず値が入っている。
        $order = null;
        $amounts = null;
        $payment = null;
        $lines = [];
        $this->entityManager->getConnection()->beginTransaction();

        try {
            $draft = $this->claimDraft($token, $customerId);
            $draftId = (int) $draft->getId();

            // 明細を読み直し、在庫・公開状態・販売制限を再検証する。
            $lines = $this->orderCatalogService->resolve($this->draftItemArguments($draftId));
            $draft->setOrderLines($lines);

            // 支払方法は現在の設定から引き直す。prepare 後に変わっていたら注文しない（T-04b の 5）。
            $payment = $this->resolvePayment($draft);

            // 受注の作成・採番・validate・在庫減算・確定はここ（R-02）。
            $order = $this->orderFlow->apply($draft);
            $amounts = OrderAmounts::fromOrder($order);

            if (!$amounts->equals(OrderAmounts::fromDraft($draft))) {
                throw new OrderRejectedException(OrderToolMessages::PRICES_CHANGED);
            }

            $limitError = $this->orderPaymentResolver->checkLimits($payment, $amounts);
            if ($limitError !== null) {
                throw new OrderRejectedException($limitError);
            }

            $this->orderDraftRepository->markPlaced($draftId, new DateTimeImmutable());
            $this->entityManager->getConnection()->commit();
        } catch (OrderRejectedException $e) {
            $this->rollback($draftId);

            return ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->rollback($draftId);
            $this->logger->error('AiChatAssistant42: place_order failed', ['exception' => $e]);

            return ['error' => OrderToolMessages::UNEXPECTED_ERROR];
        }

        if ($order === null || $amounts === null || $payment === null) {
            // ここには来ない（上の try が値を揃えるか return する）。
            return ['error' => OrderToolMessages::UNEXPECTED_ERROR];
        }

        // ここから先はコミット済み。メールの失敗で注文を巻き戻さない（D-03）。
        $this->sendOrderMail($order);

        return $this->buildResponse($order, $amounts, $payment, $lines);
    }

    /**
     * ドラフトを引き、確定処理に入る権利を取る。
     *
     * 「存在しない・期限切れ・使用済み・他の会員の token・他の処理中」は
     * すべて同じ文言にする（D-04）。区別しても利用者の次の行動は変わらないし、
     * 他人の token が存在するかどうかも漏らさない。
     */
    private function claimDraft(string $token, int $customerId): OrderDraft
    {
        $draft = $this->orderDraftRepository->findByTokenHashForCustomer(
            hash('sha256', $token),
            $customerId
        );
        $now = new DateTimeImmutable();

        if (
            $draft === null
            || $draft->getStatus() !== OrderDraft::STATUS_PREPARED
            || !$this->isFresh($draft, $now)
        ) {
            throw new OrderRejectedException(OrderToolMessages::DRAFT_NOT_FOUND);
        }

        $draftId = (int) $draft->getId();
        if (!$this->orderDraftRepository->claimForPlacement($draftId, $now)) {
            throw new OrderRejectedException(OrderToolMessages::DRAFT_NOT_FOUND);
        }

        return $draft;
    }

    private function isFresh(OrderDraft $draft, DateTimeImmutable $now): bool
    {
        $expiresAt = $draft->getExpiresAt();

        return $expiresAt instanceof \DateTimeInterface && $expiresAt > $now;
    }

    /**
     * ドラフト明細を購入フローの入力形に直す。
     *
     * @return array<int, array{product_class_id: int, quantity: int}>
     */
    private function draftItemArguments(int $draftId): array
    {
        $arguments = [];
        foreach ($this->orderDraftRepository->findItems($draftId) as $item) {
            $arguments[] = [
                'product_class_id' => $item->getProductClassId(),
                'quantity' => $item->getQuantity(),
            ];
        }

        return $arguments;
    }

    /**
     * 現在の設定から支払方法を引き直す。ドラフトの `payment_id` と一致することも確かめる。
     */
    private function resolvePayment(OrderDraft $draft): Payment
    {
        if ($this->orderPaymentResolver->configuredPaymentId() !== $draft->getPaymentId()) {
            $this->logger->warning('AiChatAssistant42: order payment setting changed after prepare', [
                'draft_payment_id' => $draft->getPaymentId(),
            ]);

            throw new OrderRejectedException(OrderToolMessages::ORDERING_UNAVAILABLE);
        }

        $payment = $this->orderPaymentResolver->select(
            $this->orderCatalogService->saleTypeId($draft->getOrderLines())
        );

        if ($payment === null) {
            throw new OrderRejectedException(OrderToolMessages::ORDERING_UNAVAILABLE);
        }

        return $payment;
    }

    /**
     * 失敗時の後始末。
     *
     * 入れ子（EC-CUBE のリクエストトランザクションの中）なら rollback-only を立てて
     * 外側ごと巻き戻す。自分が最も外側ならその場で rollBack する。
     *
     * ドラフトを `prepared` に戻すのはベストエフォート。通常はローノバックで claim ごと
     * 取り消され、ドラフトは既に `prepared` のまま残る（利用者はやり直せる）。
     */
    private function rollback(?int $draftId): void
    {
        $connection = $this->entityManager->getConnection();

        try {
            if ($connection->getTransactionNestingLevel() > 1) {
                $connection->setRollbackOnly();
            } elseif ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        } catch (\Throwable $e) {
            $this->logger->error('AiChatAssistant42: place_order could not roll back', ['exception' => $e]);
        }

        if ($draftId === null) {
            return;
        }

        try {
            $this->orderDraftRepository->release($draftId);
        } catch (\Throwable $e) {
            $this->logger->warning('AiChatAssistant42: order draft release failed', ['exception' => $e]);
        }
    }

    /**
     * 注文完了メール。店頭と同じ MailService を使い、失敗はログだけに残す（Q-04）。
     * ログには注文番号と例外メッセージを入れ、どの注文で送れなかったかを追えるようにする。
     */
    private function sendOrderMail(?Order $order): void
    {
        if ($this->mailService === null || $order === null) {
            return;
        }

        try {
            $this->mailService->sendOrderMail($order);
        } catch (\Throwable $e) {
            $this->logger->warning('AiChatAssistant42: order mail could not be sent', [
                'order_no' => (string) $order->getOrderNo(),
                'exception_message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 応答。token もそのハッシュも含めない（D-13）。
     *
     * @param OrderLine[] $lines
     *
     * @return array<string, mixed>
     */
    private function buildResponse(?Order $order, OrderAmounts $amounts, Payment $payment, array $lines): array
    {
        $orderDate = $order?->getOrderDate();

        return [
            'placed' => true,
            'order_no' => $order === null ? '' : (string) $order->getOrderNo(),
            'order_date' => $orderDate instanceof \DateTimeInterface
                ? $orderDate->format(self::DATETIME_FORMAT)
                : null,
            'amounts' => $amounts->toArray(),
            'items' => array_map(static fn (OrderLine $line): array => $line->toArray(), $lines),
            'payment' => ['method' => (string) $payment->getMethod()],
            'note' => OrderToolMessages::PLACED_NOTE,
        ];
    }
}
