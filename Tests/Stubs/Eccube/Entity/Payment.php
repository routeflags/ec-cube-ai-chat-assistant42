<?php

namespace Eccube\Entity;

/**
 * EC-CUBE 4.2 の支払方法。プラグイン単体のテスト用最小スタブ。
 *
 * 注文ツールは「管理者が選んだ 1 件を、実行時に使えるか」だけを見る。
 * 決済クラス（method_class）は文字列で、実測では銀行振込も代引も同じ Cash クラス。
 */
class Payment
{
    public function getId()
    {
        return null;
    }

    public function getMethod()
    {
        return null;
    }

    public function isVisible()
    {
        return true;
    }

    public function getMethodClass()
    {
        return null;
    }

    public function getCharge()
    {
        return 0;
    }

    public function getRuleMin()
    {
        return null;
    }

    public function getRuleMax()
    {
        return null;
    }
}
