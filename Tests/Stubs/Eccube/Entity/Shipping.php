<?php

namespace Eccube\Entity;

/**
 * EC-CUBE 4.2 の配送。プラグイン単体のテスト用最小スタブ。
 *
 * 発送状態は shipping_date（発送日）で判定するため、そのアクセサだけを持つ。
 */
class Shipping
{
    public function getShippingDate()
    {
        return null;
    }
}
