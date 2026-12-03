<?php

namespace Eccube\Repository;

/**
 * EC-CUBE 4.2 の受注リポジトリ。プラグイン単体のテスト用最小スタブ。
 *
 * 本体は ServiceEntityRepository を継承し、findBy / findOneBy を Doctrine に委譲する。
 * テストではモックして、会員での絞り込みがクエリ条件に入っているかを見る。
 */
class OrderRepository extends AbstractRepository
{
}
