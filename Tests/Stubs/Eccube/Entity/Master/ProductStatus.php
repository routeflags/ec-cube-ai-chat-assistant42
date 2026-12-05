<?php

namespace Eccube\Entity\Master;

/**
 * EC-CUBE 4.2 の商品公開ステータス（マスタ）。プラグイン単体のテスト用最小スタブ。
 *
 * 注文ツールは「公開（DISPLAY_SHOW）以外は売らない」ことだけを見る。
 */
class ProductStatus
{
    public const DISPLAY_SHOW = 1;
    public const DISPLAY_HIDE = 2;
    public const DISPLAY_DISABLE = 3;

    public function getId()
    {
        return self::DISPLAY_SHOW;
    }

    public function getName()
    {
        return null;
    }
}
