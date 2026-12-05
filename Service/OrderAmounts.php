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

use Plugin\AiChatAssistant42\Entity\OrderDraft;

/**
 * 注文の 5 つの金額（subtotal / 送料 / 手数料 / 税 / total）。
 *
 * `total` だけで提示額と確定額を比べると、手数料や税の内訳が変わったケースを
 * 「一致」と誤判定する。ただし `total` は他の 4 つを含むので、
 * 突き合わせは 5 つすべてで行う（設計書 §4）。
 *
 * 金額は日本円の整数として持つ。DB（DECIMAL(12,2)）からは PostgreSQL が
 * "1500.00"、SQLite が数値を返すため、取り込み時に必ず int に寄せる。
 */
final class OrderAmounts
{
    /** プラグインの合計上限（税・送料・手数料込みの total）。 */
    public const MAX_TOTAL = 50000;

    public function __construct(
        private int $subtotal,
        private int $deliveryFeeTotal,
        private int $charge,
        private int $tax,
        private int $total,
    ) {
    }

    /**
     * 受注（validate 後の Order）から金額を読む。
     *
     * `object` を受け取るのは、EC-CUBE の Order をプラグイン単体では組み立てられない
     * ため（Unit テストはスタブのモックを渡す）。
     */
    public static function fromOrder(object $order): self
    {
        return new self(
            (int) $order->getSubtotal(),
            (int) $order->getDeliveryFeeTotal(),
            (int) $order->getCharge(),
            (int) $order->getTax(),
            (int) $order->getTotal()
        );
    }

    /**
     * 提示済みドラフトの金額（スナップショット）。
     */
    public static function fromDraft(OrderDraft $draft): self
    {
        return new self(
            $draft->getSubtotal(),
            $draft->getDeliveryFeeTotal(),
            $draft->getCharge(),
            $draft->getTax(),
            $draft->getTotal()
        );
    }

    public function subtotal(): int
    {
        return $this->subtotal;
    }

    public function deliveryFeeTotal(): int
    {
        return $this->deliveryFeeTotal;
    }

    public function charge(): int
    {
        return $this->charge;
    }

    public function tax(): int
    {
        return $this->tax;
    }

    public function total(): int
    {
        return $this->total;
    }

    /**
     * 5 つの金額が完全に一致するか（提示額と再計算額の照合）。
     */
    public function equals(?self $other): bool
    {
        if ($other === null) {
            return false;
        }

        return $this->subtotal === $other->subtotal
            && $this->deliveryFeeTotal === $other->deliveryFeeTotal
            && $this->charge === $other->charge
            && $this->tax === $other->tax
            && $this->total === $other->total;
    }

    /**
     * ツール応答用の表現。既存の注文系ツールと同じキー名にそろえる。
     *
     * @return array{subtotal: int, delivery_fee: int, charge: int, tax: int, total: int}
     */
    public function toArray(): array
    {
        return [
            'subtotal' => $this->subtotal,
            'delivery_fee' => $this->deliveryFeeTotal,
            'charge' => $this->charge,
            'tax' => $this->tax,
            'total' => $this->total,
        ];
    }
}
