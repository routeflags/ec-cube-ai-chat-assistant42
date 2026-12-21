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

use Eccube\Entity\Delivery;
use Eccube\Entity\Payment;
use Eccube\Repository\DeliveryRepository;
use Eccube\Repository\PaymentRepository;

/**
 * 管理画面「外部AI接続（MCP）」カードの支払方法の選択肢（計画 T-04b の 3・4）。
 *
 * 候補は「実行時に使える可能性のあるもの」に限る。すなわち、visible な配送に
 * 紐づく（`PaymentOption` がある）かつ決済クラスが `Cash` のもの。
 * 使えないものを選ばせると、保存したのに注文が必ず失敗する設定になる。
 *
 * 複数の販売種別・複数の配送がある店舗では、配送ごとに使える支払方法が違う。
 * 候補は**和集合**（いずれかの visible 配送に紐づく Cash）にする。
 * `findAllowedPayments($deliveries)` は「全配送に共通する支払方法」の積集合を
 * 返すため、候補に使うと販売種別が 2 つ以上ある店舗で有力な支払方法が消える。
 *
 * 初期選択（銀行振込）は**入力補助**でしかない。保存されるのは ID で、実行時には
 * 名前を見ない（`OrderPaymentResolver`）。
 */
final class OrderPaymentSettings
{
    /**
     * 初期選択の手がかり。振込系の表示名。
     *
     * ここだけは名前を使うが、あくまでフォームの初期値。保存も実行時判定もしない。
     */
    private const BANK_TRANSFER_KEYWORDS = ['銀行振込', '銀行振替', '振込'];

    public function __construct(
        private PaymentRepository $paymentRepository,
        private DeliveryRepository $deliveryRepository,
    ) {
    }

    /**
     * select の選択肢と初期値。
     *
     * `default` は「振込系の名前がちょうど 1 件のとき」だけその ID。
     * 0 件・複数件は未選択（null）にする。
     *
     * @return array{choices: array<int, array{id: int, label: string}>, default: int|null}
     */
    public function formOptions(): array
    {
        $choices = [];
        $bankTransfers = [];

        foreach ($this->cashPayments() as $paymentId => $payment) {
            $label = (string) $payment->getMethod();
            $choices[] = ['id' => $paymentId, 'label' => $label];
            if ($this->looksLikeBankTransfer($label)) {
                $bankTransfers[] = $paymentId;
            }
        }

        return [
            'choices' => $choices,
            'default' => count($bankTransfers) === 1 ? $bankTransfers[0] : null,
        ];
    }

    /**
     * 保存してよい ID か（現在の候補に含まれるか）。
     *
     * フォームから送られた値を信用せず、候補を引き直して確かめる。
     */
    public function isAllowedChoice(int $paymentId): bool
    {
        return $paymentId > 0 && isset($this->cashPayments()[$paymentId]);
    }

    /**
     * 実行時に使える可能性のある支払方法（id => Payment）。
     *
     * 配送ごとに `findPayments($delivery, true)` を集め、重複を除いた和集合にする。
     * `findAllowedPayments()`（積集合）は使わない。決済クラスと表示状態は
     * 実行時と同じ条件（`Cash` かつ visible）に揃える。
     *
     * @return array<int, Payment>
     */
    private function cashPayments(): array
    {
        $deliveries = $this->deliveryRepository->findBy(['visible' => true]);
        if ($deliveries === []) {
            return [];
        }

        $payments = [];
        foreach ($deliveries as $delivery) {
            if (!$delivery instanceof Delivery) {
                continue;
            }
            foreach ($this->paymentRepository->findPayments($delivery, true) as $payment) {
                if (!$payment instanceof Payment) {
                    continue;
                }
                if (!$payment->isVisible()) {
                    continue;
                }
                if ($payment->getMethodClass() !== OrderPaymentResolver::CASH_METHOD_CLASS) {
                    continue;
                }
                $payments[(int) $payment->getId()] = $payment;
            }
        }

        ksort($payments);

        return $payments;
    }

    private function looksLikeBankTransfer(string $label): bool
    {
        foreach (self::BANK_TRANSFER_KEYWORDS as $keyword) {
            if ($label !== '' && mb_strpos($label, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }
}
