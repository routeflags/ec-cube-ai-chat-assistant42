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

use Eccube\Entity\ProductClass;

/**
 * 検証済みの注文明細（規格 1 行）。
 *
 * 「どの規格を何個か」を、商品検証を済ませた「実体（`ProductClass`）」と組みにして持つ。
 * 後続の処理（受注の組み立て・在庫確認・応答の生成）が商品を取り直さないので、
 * 検証した商品と受注に入る商品がずれない。
 *
 * 単価は税抜（`ProductClass::getPrice02()`）。税込単価は購入フローが税額から計算する。
 */
final class OrderLine
{
    public function __construct(
        private ProductClass $productClass,
        private int $quantity,
    ) {
    }

    public function productClass(): ProductClass
    {
        return $this->productClass;
    }

    public function quantity(): int
    {
        return $this->quantity;
    }

    public function productClassId(): int
    {
        return (int) $this->productClass->getId();
    }

    public function productName(): string
    {
        $product = $this->productClass->getProduct();

        return $product === null ? '' : (string) $product->getName();
    }

    public function productCode(): ?string
    {
        $code = $this->productClass->getCode();

        return ($code === null || $code === '') ? null : (string) $code;
    }

    /**
     * 提示単価（税抜）。
     */
    public function unitPrice(): int
    {
        return (int) $this->productClass->getPrice02();
    }

    /**
     * 販売種別。1 注文 1 販売種別の検証に使う。
     */
    public function saleTypeId(): int
    {
        $saleType = $this->productClass->getSaleType();

        return $saleType === null ? 0 : (int) $saleType->getId();
    }

    /**
     * ツール応答用の明細。
     *
     * @return array{product_class_id: int, name: string, code: string|null, quantity: int, unit_price: int, total: int}
     */
    public function toArray(): array
    {
        return [
            'product_class_id' => $this->productClassId(),
            'name' => $this->productName(),
            'code' => $this->productCode(),
            'quantity' => $this->quantity,
            'unit_price' => $this->unitPrice(),
            'total' => $this->unitPrice() * $this->quantity,
        ];
    }
}
