<?php

namespace Eccube\Entity;

/**
 * EC-CUBE 4.2 の受注明細。プラグイン単体のテスト用最小スタブ。
 *
 * 商品明細と送料・手数料・値引きなどの明細が同じクラスで、判別は isProduct() 系で行う。
 * 値はテスト側でモックして与える。
 */
class OrderItem
{
    public function isProduct()
    {
        return false;
    }

    public function isDeliveryFee()
    {
        return false;
    }

    public function getProductName()
    {
        return null;
    }

    public function getProductCode()
    {
        return null;
    }

    public function getQuantity()
    {
        return 0;
    }

    public function getPrice()
    {
        return 0;
    }

    public function getTotalPrice()
    {
        return 0;
    }
}
