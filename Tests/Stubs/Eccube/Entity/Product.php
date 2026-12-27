<?php

namespace Eccube\Entity;

/**
 * EC-CUBE 4.2 の商品。プラグイン単体のテスト用最小スタブ。
 */
class Product
{
    public function getId()
    {
        return null;
    }

    public function getName()
    {
        return null;
    }

    public function getStatus()
    {
        return null;
    }

    /**
     * 商品カテゴリの関連。EC-CUBE 4.2 の Product::getProductCategories() に対応。
     *
     * @return iterable<object>
     */
    public function getProductCategories()
    {
        return [];
    }
}
