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
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Order;
use Eccube\Entity\Payment;
use Eccube\Service\MailService;
use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Entity\OrderDraftItem;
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
 * 3. 商品の在庫・公開状態・販売制限と、明細の数量・単価が提示時と一致するか再検証する
 * 4. 支払方法の現在設定と、draft の金額での上限（5 万円と rule_min/max）を確かめる
 * 5. 受注を作って購入フローを適用する（採番 → validate → 在庫減算 → 確定）
 * 6. 再計算された金額 5 つが提示額と一致するか確かめる。違えばロールバックして作り直させる
 * 7. ドラフトを `placed` にしてコミット（入れ子なら savepoint を解放）
 * 8. コミット後に注文完了メールを送る（失敗しても注文は成立させる）
 *
 * 途中で止める場合はすべて例外にして 1 か所でロールバックする。EC-CUBE はリクエストを
 * トランザクションで括っているため（`TransactionListener`）、ここでは入れ子の
 * トランザクションになる。DBAL 3.5 の入れ子 `rollBack()` は SQL を発行せず
 * rollback-only を立てるだけなので、失敗後に監査ログの flush まで巻き込まれる。
 * そこで自前のトランザクションを張る間だけ savepoint を切り、自分の分だけを
 * 巻き戻して外側のトランザクションを生かす。
 *
 * 注意: `Connection::setNestTransactionsWithSavepoints()` は DBAL 3.5 では
 * トランザクション中（外側が既に張られている）に呼ぶと例外になる。
 * そのためここでは `createSavepoint()` / `rollbackSavepoint()` /
 * `releaseSavepoint()` を直接使う（接続全体の設定は変えない）。
 * ここを誤ると「注文番号の無い受注（`order_status_id = 8`）」が残る。
 */
class OrderPlacementService
{
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    /** 入れ子トランザクションのセーブポイント名。 */
    private const SAVEPOINT = 'plg_ai_chat_assistant_place';

    public function __construct(
        private OrderDraftRepository $orderDraftRepository,
        private OrderCatalogService $orderCatalogService,
        private OrderDeliveryResolver $orderDeliveryResolver,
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
     * @param string               $channel 注文の経路（`OrderDraft::CHANNEL_MCP_DIRECT` / `CHANNEL_MCP_GATEWAY`）。
     *                                      不明な値は直接接続として記録する。
     *
     * @return array<mixed>
     */
    public function place(int $customerId, array $args, string $channel = OrderDraft::CHANNEL_MCP_DIRECT): array
    {
        $channel = $this->normalizeChannel($channel);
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

        $connection = $this->entityManager->getConnection();
        $transactionStarted = false;
        $savepoint = null;

        try {
            if ($connection->getTransactionNestingLevel() === 0) {
                $connection->beginTransaction();
                $transactionStarted = true;
            } else {
                // 外側（EC-CUBE のリクエストトランザクション）が生きている。
                // 自分の分だけを巻き戻せるよう savepoint を張る。
                $savepoint = self::SAVEPOINT;
                $connection->createSavepoint($savepoint);
            }

            $draft = $this->claimDraft($token, $customerId);
            $draftId = (int) $draft->getId();

            // 明細を読み直し、在庫・公開状態・販売制限を再検証する。
            $draftItems = $this->orderDraftRepository->findItems($draftId);
            $lines = $this->orderCatalogService->resolve($this->draftItemArguments($draftItems));
            $this->assertLinesMatchDraft($draftItems, $lines);
            $draft->setOrderLines($lines);

            // 支払方法は現在の設定から引き直す。prepare 後に変わっていたら注文しない（T-04b の 5）。
            $payment = $this->resolvePayment($draft);

            // 上限は apply() の前に draft の金額で確かめる（受注作成・在庫減算を
            // してから失敗するのを避ける）。apply() の後は金額の一致確認だけにする。
            $draftAmounts = OrderAmounts::fromDraft($draft);
            $limitError = $this->orderPaymentResolver->checkLimits($payment, $draftAmounts);
            if ($limitError !== null) {
                throw new OrderRejectedException($limitError);
            }

            // 受注の作成・採番・validate・在庫減算・確定はここ（R-02）。
            $order = $this->orderFlow->apply($draft);
            $amounts = OrderAmounts::fromOrder($order);

            if (!$amounts->equals($draftAmounts)) {
                throw new OrderRejectedException(OrderToolMessages::PRICES_CHANGED);
            }

            $this->orderDraftRepository->markPlaced(
                $draftId,
                new DateTimeImmutable(),
                (string) $order->getOrderNo(),
                $channel
            );

            if ($transactionStarted) {
                $connection->commit();
            } else {
                $connection->releaseSavepoint((string) $savepoint);
            }
        } catch (OrderRejectedException $e) {
            $this->rollback($connection, $transactionStarted, $savepoint, $draftId);

            return ['error' => $e->getMessage()];
        } catch (\Throwable $e) {
            $this->rollback($connection, $transactionStarted, $savepoint, $draftId);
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
     * 経路名を既知の値に揃える（不明な値は直接接続に倒す）。
     */
    private function normalizeChannel(string $channel): string
    {
        return in_array($channel, [OrderDraft::CHANNEL_MCP_DIRECT, OrderDraft::CHANNEL_MCP_GATEWAY], true)
            ? $channel
            : OrderDraft::CHANNEL_MCP_DIRECT;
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
     * @param OrderDraftItem[] $items
     *
     * @return array<int, array{product_class_id: int, quantity: int}>
     */
    private function draftItemArguments(array $items): array
    {
        $arguments = [];
        foreach ($items as $item) {
            $arguments[] = [
                'product_class_id' => $item->getProductClassId(),
                'quantity' => $item->getQuantity(),
            ];
        }

        return $arguments;
    }

    /**
     * 明細の数量・単価が prepare 時のスナップショットと一致するか。
     *
     * 金額 5 つの一致だけでは、2 明細の値上がりと値下がりが相殺された場合を
     * 検出できない。`product_class_id` ごとに数量と税抜単価を突き合わせる。
     * 不一致は金額変更と同じ扱い（`prepare_order` からやり直させる）。
     *
     * @param OrderDraftItem[] $draftItems
     * @param OrderLine[]      $lines
     */
    private function assertLinesMatchDraft(array $draftItems, array $lines): void
    {
        $snapshot = [];
        foreach ($draftItems as $item) {
            $snapshot[$item->getProductClassId()] = [$item->getQuantity(), $item->getUnitPrice()];
        }

        $current = [];
        foreach ($lines as $line) {
            $current[$line->productClassId()] = [$line->quantity(), $line->unitPrice()];
        }

        ksort($snapshot);
        ksort($current);

        if ($snapshot !== $current) {
            throw new OrderRejectedException(OrderToolMessages::PRICES_CHANGED);
        }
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

        $saleTypeId = $this->orderCatalogService->saleTypeId($draft->getOrderLines());
        // 受注に使う配送と同じ 1 件で支払方法を検証する（選ぶのは 1 か所だけ）。
        $delivery = $this->orderDeliveryResolver->forSaleType($saleTypeId);
        $payment = $this->orderPaymentResolver->select($saleTypeId, $delivery);

        if ($payment === null) {
            throw new OrderRejectedException(OrderToolMessages::ORDERING_UNAVAILABLE);
        }

        return $payment;
    }

    /**
     * 失敗時の後始末。
     *
     * 自分が最も外側ならその場で rollBack する。入れ子（EC-CUBE のリクエスト
     * トランザクションの中）なら、自分の savepoint まで巻き戻すだけで外側は
     * 生かす。外側を巻き戻さないので、失敗応答を返した後の監査ログの flush が
     * 成功する（旧実装は rollback-only を立てて外側ごと巻き戻していた）。
     *
     * ドラフトを `prepared` に戻すのはベストエフォート。通常はロールバックで claim ごと
     * 取り消され、ドラフトは既に `prepared` のまま残る（利用者はやり直せる）。
     */
    private function rollback(
        Connection $connection,
        bool $transactionStarted,
        ?string $savepoint,
        ?int $draftId
    ): void {
        try {
            if ($transactionStarted) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
            } elseif ($savepoint !== null) {
                $connection->rollbackSavepoint($savepoint);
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
