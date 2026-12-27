<?php

/*
 * This file is part of EC-CUBE
 *
 * Copyright(c) EC-CUBE CO.,LTD. All Rights Reserved.
 *
 * http://www.ec-cube.co.jp/
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Plugin\AiChatAssistant42\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Repository\AbstractRepository;
use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Entity\OrderDraftItem;

/**
 * 注文ドラフトのリポジトリ。
 *
 * token は生値を検索条件にしない。呼び出し側は必ず SHA-256 にしてから渡し、
 * 会員条件も必ずクエリに入れる（他人の token を引けないようにするため）。
 *
 * 確定処理の排他は「条件付き UPDATE の affected rows」で行う。DQL の UPDATE でも
 * 同じことはできるが、MySQL / PostgreSQL / SQLite で同じ結果になる形を明示するため
 * DBAL で直接書いている。
 */
class OrderDraftRepository extends AbstractRepository
{
    private const DRAFT_TABLE = 'plg_ai_chat_assistant_order_draft';

    /** 受注テーブル（EC-CUBE 本体）。紐付けと集計の結合先。 */
    private const ORDER_TABLE = 'dtb_order';

    public function __construct(
        ManagerRegistry $registry,
        private EntityManagerInterface $entityManager,
    ) {
        parent::__construct($registry, OrderDraft::class);
    }

    /**
     * 会員と token ハッシュの両方で 1 件引く。
     *
     * 会員条件を PHP 側で判定すると、書くのを忘れたときに他人のドラフトが読める。
     */
    public function findByTokenHashForCustomer(string $tokenHash, int $customerId): ?OrderDraft
    {
        return $this->entityManager->createQueryBuilder()
            ->select('d')
            ->from(OrderDraft::class, 'd')
            ->where('d.token_hash = :hash')
            ->andWhere('d.customer_id = :customerId')
            ->setParameter('hash', $tokenHash)
            ->setParameter('customerId', $customerId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * ドラフトの明細を表示順（id 昇順）で返す。
     *
     * @return OrderDraftItem[]
     */
    public function findItems(int $draftId): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('i')
            ->from(OrderDraftItem::class, 'i')
            ->where('i.draft = :draftId')
            ->setParameter('draftId', $draftId)
            ->orderBy('i.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * 同会員の未確定ドラフトを失効させる（行は消さない）。
     *
     * 新しい prepare_order の直前に呼ぶ。DDL で expires_at を追う cron を作らないため、
     * 行が使い回されずに残り続けることをここで防ぐ（計画 D-14）。
     *
     * @return int 失効させた件数
     */
    public function expirePreparedForCustomer(int $customerId): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->update(OrderDraft::class, 'd')
            ->set('d.status', ':expired')
            ->set('d.update_date', ':now')
            ->where('d.customer_id = :customerId')
            ->andWhere('d.status = :prepared')
            ->setParameter('expired', OrderDraft::STATUS_EXPIRED)
            ->setParameter('prepared', OrderDraft::STATUS_PREPARED)
            ->setParameter('customerId', $customerId)
            ->setParameter('now', new DateTimeImmutable(), Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    /**
     * 確定処理に入る権利を原子的に取る（計画 R-03）。
     *
     * `status = prepared` かつ期限内の行だけを `placing` に倒し、affected rows = 1 を
     * 「取れた」と判定する。同じ token で 2 本同時に来ても、倒せるのは 1 本だけ。
     * 0 件なら「存在しない・期限切れ・使用済み・他の処理中」のいずれかで、呼び出し側は
     * 同じ「見つからない」応答を返す（存在を遡及させない）。
     */
    public function claimForPlacement(int $draftId, DateTimeImmutable $now): bool
    {
        $affected = $this->entityManager->getConnection()->executeStatement(
            'UPDATE ' . self::DRAFT_TABLE
            . ' SET status = :placing, update_date = :now'
            . ' WHERE id = :id AND status = :prepared AND expires_at > :now',
            [
                'placing' => OrderDraft::STATUS_PLACING,
                'prepared' => OrderDraft::STATUS_PREPARED,
                'now' => $now,
                'id' => $draftId,
            ],
            [
                'placing' => ParameterType::INTEGER,
                'prepared' => ParameterType::INTEGER,
                // 列は datetimetz。SQL の NOW() ではなく PHP の時刻を束縛する
                // （PostgreSQL はタイムゾーン付き、MySQL / SQLite は DATETIME）。
                'now' => Types::DATETIMETZ_IMMUTABLE,
                'id' => ParameterType::INTEGER,
            ]
        );

        return $affected === 1;
    }

    /**
     * 確定に失敗したドラフトを `prepared` に戻す（ベストエフォート）。
     *
     * 通常は同じトランザクション内でロールバックされるため既に `prepared` であり、
     * この更新は 0 件になる。将来 claim を別トランザクションに切り出す場合の
     * 後始末をここに集約しておく。`placed` の行は倒さない。
     */
    public function release(int $draftId): void
    {
        $this->entityManager->createQueryBuilder()
            ->update(OrderDraft::class, 'd')
            ->set('d.status', ':prepared')
            ->set('d.update_date', ':now')
            ->where('d.id = :draftId')
            ->andWhere('d.status = :placing')
            ->setParameter('prepared', OrderDraft::STATUS_PREPARED)
            ->setParameter('placing', OrderDraft::STATUS_PLACING)
            ->setParameter('draftId', $draftId)
            ->setParameter('now', new DateTimeImmutable(), Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    /**
     * 確定済みにする。呼ぶのは注文の作成が成功したときだけ。
     *
     * 注文番号と経路を一緒に残す。これが「どの受注が MCP 経由か」の正本になる。
     */
    public function markPlaced(int $draftId, DateTimeImmutable $now, string $orderNo, string $channel): void
    {
        $this->entityManager->createQueryBuilder()
            ->update(OrderDraft::class, 'd')
            ->set('d.status', ':placed')
            ->set('d.order_no', ':orderNo')
            ->set('d.channel', ':channel')
            ->set('d.update_date', ':now')
            ->where('d.id = :draftId')
            ->setParameter('placed', OrderDraft::STATUS_PLACED)
            ->setParameter('orderNo', $orderNo)
            ->setParameter('channel', $channel)
            ->setParameter('draftId', $draftId)
            ->setParameter('now', $now, Types::DATETIMETZ_IMMUTABLE)
            ->getQuery()
            ->execute();
    }

    /**
     * MCP 経由の注文を経路別に集計する（管理画面レポート用）。
     *
     * 確定済みドラフトを受注と `order_no` で結合し、注文日が期間内のものを数える。
     * キャンセルは受注ステータス（`OrderStatus::CANCEL`）で判定する。
     * 金額は提示額（確定時に一致検証済みのドラフトの `total`）を使う。
     *
     * @return array<int, array{channel: string, count: int, total: int, cancelled: int}>
     */
    public function fetchOrderStats(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $sql = 'SELECT d.channel AS channel,'
            . ' COUNT(*) AS order_count,'
            . ' COALESCE(SUM(d.total), 0) AS total,'
            . ' COALESCE(SUM(CASE WHEN o.order_status_id = :cancel THEN 1 ELSE 0 END), 0) AS cancelled'
            . ' FROM ' . self::DRAFT_TABLE . ' d'
            . ' INNER JOIN ' . self::ORDER_TABLE . ' o ON o.order_no = d.order_no'
            . ' WHERE d.status = :placed'
            . ' AND d.channel IS NOT NULL'
            . ' AND o.order_date >= :start AND o.order_date < :end'
            . ' GROUP BY d.channel'
            . ' ORDER BY d.channel';

        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            $sql,
            [
                'cancel' => OrderStatus::CANCEL,
                'placed' => OrderDraft::STATUS_PLACED,
                'start' => $start,
                'end' => $end,
            ],
            [
                'cancel' => ParameterType::INTEGER,
                'placed' => ParameterType::INTEGER,
                'start' => Types::DATETIMETZ_IMMUTABLE,
                'end' => Types::DATETIMETZ_IMMUTABLE,
            ]
        );

        return array_map(static fn (array $row): array => [
            'channel' => (string) $row['channel'],
            'count' => (int) $row['order_count'],
            'total' => (int) $row['total'],
            'cancelled' => (int) $row['cancelled'],
        ], $rows);
    }
}
