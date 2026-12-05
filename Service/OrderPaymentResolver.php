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

use Eccube\Entity\Payment;
use Eccube\Repository\DeliveryRepository;
use Eccube\Repository\PaymentRepository;
use Eccube\Service\Payment\Method\Cash;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Psr\Log\LoggerInterface;

/**
 * 注文系ツールが使う支払方法を選ぶ（計画 T-04b）。
 *
 * この店の `dtb_payment` は 4 件とも `Eccube\Service\Payment\Method\Cash`（郵便振替・
 * 現金書留・銀行振込・代金引換）なので、クラスや名前から「銀行振込」を特定できない。
 * 名前で推定すると、AI や店舗のデータ変更で支払方法がすり替わる。
 * そこで **管理者が保存した ID** を正本とし、実行時に使えるかをここで検証する。
 *
 * 失敗の文言は 1 つの汎用文言にし（D-11）、理由の詳細はログにだけ出す。
 * 設定ミスを AI 経由で店舗の利用者に見せないため。
 *
 * `prepare_order` と `place_order` の両方が同じ検証を通る。`place_order` は
 * prepare 後に設定が変わる場合があるため必須（T-04b の 5）。
 */
final class OrderPaymentResolver
{
    /**
     * 注文系ツールで許可する決済クラス。
     *
     * Cash = «注文後に店舗が入金確認する» 方法（銀行振込・代引など）。
     * クレジットカード等の決済クラスが設定されたら拒否する（同じ 1 回の API 呼び出しで
     * 課金まで済ませるわけではないため）。
     */
    public const CASH_METHOD_CLASS = Cash::class;

    public function __construct(
        private ConfigRepository $configRepository,
        private PaymentRepository $paymentRepository,
        private DeliveryRepository $deliveryRepository,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * 管理者が設定した支払方法 ID（未設定なら null）。
     */
    public function configuredPaymentId(): ?int
    {
        $config = $this->configRepository->get();

        return $config?->getMcpOrderPaymentId();
    }

    /**
     * 販売種別に対して使える支払方法を返す。使えなければ null。
     *
     * 検証手順は計画 T-04b の 1〜4：
     * 1. 管理者設定があるか 2. Payment が取得でき `visible` か
     * 3. 決済クラスが Cash か 4. その販売種別の配送の `findAllowedPayments()` にあるか
     */
    public function select(int $saleTypeId): ?Payment
    {
        $paymentId = $this->configuredPaymentId();
        if ($paymentId === null) {
            $this->logUnavailable('mcp_order_payment_id is not configured', null, $saleTypeId);

            return null;
        }

        $payment = $this->paymentRepository->find($paymentId);
        if (!$payment instanceof Payment) {
            $this->logUnavailable('payment not found', $paymentId, $saleTypeId);

            return null;
        }

        if (!$payment->isVisible()) {
            $this->logUnavailable('payment is not visible', $paymentId, $saleTypeId);

            return null;
        }

        if ($payment->getMethodClass() !== self::CASH_METHOD_CLASS) {
            $this->logUnavailable('payment method class is not Cash', $paymentId, $saleTypeId);

            return null;
        }

        if (!$this->isAllowedForSaleType($payment, $saleTypeId)) {
            $this->logUnavailable('payment is not allowed for the sale type', $paymentId, $saleTypeId);

            return null;
        }

        return $payment;
    }

    /**
     * 金額の上限・下限を検証する。問題なければ null、だめなら利用者向けの文言。
     *
     * ①プラグインの上限（50,000 円）と ②支払方法の `rule_min` / `rule_max` の
     * **両方**を満たす必要がある。`total` は手数料を含むので、店頭（OrderType の
     * `filterPayments()`）と同じく `total` をそのまま比較する。
     */
    public function checkLimits(Payment $payment, OrderAmounts $amounts): ?string
    {
        if ($amounts->total() > OrderAmounts::MAX_TOTAL) {
            return OrderToolMessages::TOTAL_LIMIT;
        }

        $total = $amounts->total();
        $ruleMax = $payment->getRuleMax();
        if ($ruleMax !== null && $total > (int) $ruleMax) {
            return OrderToolMessages::PAYMENT_LIMIT;
        }

        $ruleMin = $payment->getRuleMin();
        if ($ruleMin !== null && $total < (int) $ruleMin) {
            return OrderToolMessages::PAYMENT_LIMIT;
        }

        return null;
    }

    /**
     * その販売種別の配送（visible）から使える支払方法に入っているか。
     *
     * `findAllowedPayments()` は `rule_min` / `rule_max` を見ないので、
     * 金額の条件は `checkLimits()` が別途見る。
     */
    private function isAllowedForSaleType(Payment $payment, int $saleTypeId): bool
    {
        $deliveries = $this->deliveryRepository->getDeliveries([$saleTypeId]);
        if ($deliveries === []) {
            return false;
        }

        $allowed = $this->paymentRepository->findAllowedPayments($deliveries, true);

        return isset($allowed[$payment->getId()]);
    }

    /**
     * 設定不備の理由はログにだけ残す（応答は汎用文言）。
     */
    private function logUnavailable(string $reason, ?int $paymentId, int $saleTypeId): void
    {
        $this->logger->warning('AiChatAssistant42: order payment is unavailable', [
            'reason' => $reason,
            'payment_id' => $paymentId,
            'sale_type_id' => $saleTypeId,
        ]);
    }
}
