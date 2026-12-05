<?php

namespace Eccube\Entity;

/**
 * EC-CUBE 4.2 の会員。プラグイン単体のテスト・静解析用の最小スタブ。
 *
 * 注文ツールは既定の届け先（Pref / addr01 / addr02）と、受注に写す注文者情報を読む。
 */
class Customer
{
    public function getId()
    {
        return 1;
    }

    public function getName01()
    {
        return null;
    }

    public function getName02()
    {
        return null;
    }

    public function getKana01()
    {
        return null;
    }

    public function getKana02()
    {
        return null;
    }

    public function getCompanyName()
    {
        return null;
    }

    public function getPostalCode()
    {
        return null;
    }

    public function getPhoneNumber()
    {
        return null;
    }

    public function getEmail()
    {
        return null;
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
