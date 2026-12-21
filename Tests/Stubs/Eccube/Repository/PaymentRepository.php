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

    /**
     * 配送 1 件に紐づく visible な支払方法。
     *
     * 本体は `PaymentOption` で紐づく支払方法を返す（`$returnType = true` で
     * Payment エンティティの配列）。候補の和集合を作るのに使う。
     */
    public function findPayments($delivery, $returnType = false)
    {
        return [];
    }
}
