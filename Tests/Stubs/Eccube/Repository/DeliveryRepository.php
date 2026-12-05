<?php

namespace Eccube\Repository;

/**
 * EC-CUBE 4.2 の配送業者リポジトリ。プラグイン単体のテスト用最小スタブ。
 *
 * 注文ツールは `getDeliveries([$saleType])`（販売種別の visible な配送業者）を使う。
 */
class DeliveryRepository extends AbstractRepository
{
    public function getDeliveries($saleTypes)
    {
        return [];
    }
}
