<?php

namespace Eccube\Entity;

/**
 * EC-CUBE 4.2 の規格。プラグイン単体のテスト用最小スタブ。
 *
 * 注文ツールは「存在・公開・在庫・販売制限・単価・販売種別」しか読まない。
 * 商品の検証は `OrderCatalogService`、単価は `OrderLine`、受注の組み立ては
 * `OrderFactory` が使う。値はテスト側でモックして与える。
 */
class ProductClass
{
    public function getId()
    {
        return null;
    }

    public function getCode()
    {
        return null;
    }

    public function getStock()
    {
        return 0;
    }

    public function isStockUnlimited()
    {
        return false;
    }

    public function getSaleLimit()
    {
        return null;
    }

    public function getPrice02()
    {
        return 0;
    }

    public function isVisible()
    {
        return true;
    }

    public function getProduct()
    {
        return null;
    }

    public function getSaleType()
    {
        return null;
    }
}
