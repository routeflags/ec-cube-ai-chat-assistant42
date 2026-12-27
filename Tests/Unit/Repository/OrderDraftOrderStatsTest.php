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

namespace Plugin\AiChatAssistant42\Tests\Unit\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Repository\OrderDraftRepository;

/**
 * MCP 経由の注文集計（repo fetchOrderStats）。
 *
 * 確定済みドラフトを受注と `order_no` で結合し、注文日で期間を切ること、
 * キャンセルを受注ステータスで数えること、経路別に分かれることを SQLite で検証する。
 */
class OrderDraftOrderStatsTest extends TestCase
{
    private Connection $connection;
    private OrderDraftRepository $repository;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement(
            'CREATE TABLE plg_ai_chat_assistant_order_draft (
                id INTEGER PRIMARY KEY,
                status SMALLINT NOT NULL DEFAULT 1,
                order_no VARCHAR(255) NULL,
                channel VARCHAR(16) NULL,
                total DECIMAL(12,2) NOT NULL DEFAULT 0
            )'
        );
        $this->connection->executeStatement(
            'CREATE TABLE dtb_order (
                id INTEGER PRIMARY KEY,
                order_no VARCHAR(255) NULL,
                order_status_id INT NOT NULL,
                order_date DATETIME NULL
            )'
        );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);
        $registry = $this->createMock(ManagerRegistry::class);

        $this->repository = new OrderDraftRepository($registry, $entityManager);

        // 確定済み・直接接続・キャンセル
        $this->seed(1, OrderDraft::STATUS_PLACED, '1000-1', 'mcp_direct', 3000, 1, '2026-12-10 10:00:00');
        $this->seed(2, OrderDraft::STATUS_PLACED, '1000-2', 'mcp_direct', 5000, 3, '2026-12-12 10:00:00');
        // 確定済み・ゲートウェイ経由
        $this->seed(3, OrderDraft::STATUS_PLACED, '1000-3', 'mcp_gateway', 2000, 1, '2026-12-15 10:00:00');
        // 期間外（注文日が古い）
        $this->seed(4, OrderDraft::STATUS_PLACED, '1000-4', 'mcp_gateway', 9999, 1, '2026-06-01 10:00:00');
        // 機能追加前の確定済みドラフト（channel なし）
        $this->seed(5, OrderDraft::STATUS_PLACED, '1000-5', null, 7000, 1, '2026-12-15 10:00:00');
        // 未確定のドラフト（受注なし）
        $this->connection->insert('plg_ai_chat_assistant_order_draft', [
            'id' => 6,
            'status' => OrderDraft::STATUS_PREPARED,
            'order_no' => null,
            'channel' => null,
            'total' => 1000,
        ]);
    }

    private function seed(
        int $id,
        int $status,
        ?string $orderNo,
        ?string $channel,
        int $total,
        int $orderStatusId,
        string $orderDate
    ): void {
        $this->connection->insert('plg_ai_chat_assistant_order_draft', [
            'id' => $id,
            'status' => $status,
            'order_no' => $orderNo,
            'channel' => $channel,
            'total' => $total,
        ]);
        if ($orderNo !== null) {
            $this->connection->insert('dtb_order', [
                'id' => $id,
                'order_no' => $orderNo,
                'order_status_id' => $orderStatusId,
                'order_date' => $orderDate,
            ]);
        }
    }

    public function testAggregatesByChannelAndCountsCancellations(): void
    {
        $stats = $this->repository->fetchOrderStats(
            new DateTimeImmutable('2026-12-01 00:00:00'),
            new DateTimeImmutable('2027-01-01 00:00:00')
        );

        $this->assertSame([
            ['channel' => 'mcp_direct', 'count' => 2, 'total' => 8000, 'cancelled' => 1],
            ['channel' => 'mcp_gateway', 'count' => 1, 'total' => 2000, 'cancelled' => 0],
        ], $stats);
    }

    public function testReturnsEmptyWhenNoOrdersFallInThePeriod(): void
    {
        $stats = $this->repository->fetchOrderStats(
            new DateTimeImmutable('2025-01-01 00:00:00'),
            new DateTimeImmutable('2025-02-01 00:00:00')
        );

        $this->assertSame([], $stats);
    }
}
