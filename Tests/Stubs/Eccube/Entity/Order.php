<?php

namespace Eccube\Entity;

/**
 * EC-CUBE 4.2 の受注。プラグイン単体のテスト用最小スタブ。
 *
 * 本体のエンティティは Doctrine のマッピング情報（アノテーション）を持つ巨大な
 * クラスで、プラグイン単体では組み立てられない。ここでは ProductToolExecutor が
 * 読むアクセサだけを型なしの宣言として置き、値はテスト側でモックして与える
 * （スタブ側に集計ロジックを写すと本体との差分が静かに育つため）。
 *
 * 並びは本体（src/Eccube/Entity/Order.php）のアクセサに合わせる。
 */
class Order
{
    public function getId()
    {
        return null;
    }

    public function getOrderNo()
    {
        return null;
    }

    public function getOrderDate()
    {
        return null;
    }

    public function getTotal()
    {
        return 0;
    }

    public function getSubtotal()
    {
        return 0;
    }

    public function getDeliveryFeeTotal()
    {
        return 0;
    }

    public function getCharge()
    {
        return 0;
    }

    public function getDiscount()
    {
        return 0;
    }

    public function getTax()
    {
        return 0;
    }

    public function getPaymentMethod()
    {
        return null;
    }

    public function getPaymentDate()
    {
        return null;
    }

    public function getPayment()
    {
        return null;
    }

    public function getOrderStatus()
    {
        return null;
    }

    public function getOrderItems()
    {
        return [];
    }

    public function getShippings()
    {
        return [];
    }

    public function getPref()
    {
        return null;
    }

    public function getAddr01()
    {
        return null;
    }

    public function getAddr02()
    {
        return null;
    }
}
