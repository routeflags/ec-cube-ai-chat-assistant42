<?php

namespace Eccube\Repository;

/**
 * EC-CUBE 4.2 の支払方法リポジトリ。プラグイン単体のテスト用最小スタブ。
 *
 * 注文ツールは `find()`（管理者設定の 1 件）と `findAllowedPayments()`（配送に
 * 紐づく使える支払方法）を使う。本体は Symfony の EntityRepository を継承し、
 * `findAllowedPayments($deliveries, true)` は「支払方法 ID => Payment」を返す。
 */
class PaymentRepository extends AbstractRepository
{
    public function findAllowedPayments($deliveries, $returnType = false)
    {
        return [];
    }
}
