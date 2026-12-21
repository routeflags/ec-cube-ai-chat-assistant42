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
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Repository\McpOAuthRepository;

/**
 * 管理画面「接続中のアプリ」が使う 2 つのクエリを固定する。
 *
 * 実際の DB 方言の差が出るのは WHERE 句と時刻比較なので、SQLite で
 * 行を入れて「どれが見えるか」を確認する。
 */
class McpOAuthRepositoryTest extends TestCase
{
    private const DDL = <<<'SQL'
CREATE TABLE plg_ai_chat_assistant_mcp_oauth (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code_hash VARCHAR(64) NULL,
  code_expires_at VARCHAR(19) NULL,
  code_used_at VARCHAR(19) NULL,
  access_hash VARCHAR(64) NULL,
  access_expires_at VARCHAR(19) NULL,
  refresh_hash VARCHAR(64) NULL,
  refresh_expires_at VARCHAR(19) NULL,
  client_id VARCHAR(255) NOT NULL,
  redirect_uri VARCHAR(255) NOT NULL,
  code_challenge VARCHAR(128) NULL,
  code_challenge_method VARCHAR(8) NULL,
  scopes VARCHAR(255) NOT NULL,
  customer_id INTEGER NULL,
  resource VARCHAR(255) NOT NULL,
  revoked_at VARCHAR(19) NULL,
  created_at VARCHAR(19) NOT NULL
)
SQL;

    private Connection $connection;
    private McpOAuthRepository $repository;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $this->connection->executeStatement(self::DDL);
        $this->repository = new McpOAuthRepository($this->connection);
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function insertRow(array $overrides = []): int
    {
        $row = array_merge([
            'code_hash' => null,
            'code_expires_at' => null,
            'code_used_at' => null,
            'access_hash' => 'access-hash',
            'access_expires_at' => '2026-09-10 11:00:00',
            'refresh_hash' => 'refresh-hash',
            'refresh_expires_at' => '2026-10-10 10:00:00',
            'client_id' => 'https://chatgpt.com/oauth/client.json',
            'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect',
            'code_challenge' => null,
            'code_challenge_method' => null,
            'scopes' => 'catalog.read',
            'customer_id' => 42,
            'resource' => 'https://shop.example.com/mcp',
            'revoked_at' => null,
            'created_at' => '2026-09-10 10:00:00',
        ], $overrides);

        $this->connection->insert(McpOAuthRepository::TABLE, $row);

        return (int) $this->connection->lastInsertId();
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-09-10 10:30:00');
    }

    public function testListActiveHidesRevokedExpiredAndCodeOnlyRows(): void
    {
        $active = $this->insertRow();
        $this->insertRow(['revoked_at' => '2026-09-10 10:10:00']);
        $this->insertRow(['refresh_expires_at' => '2026-09-01 00:00:00']);
        // 認可コードだけ発行された行（トークン未交換）
        $this->insertRow(['access_hash' => null, 'refresh_hash' => null, 'refresh_expires_at' => null]);

        $rows = $this->repository->listActive($this->now());

        $this->assertCount(1, $rows);
        $this->assertSame($active, (int) $rows[0]['id']);
        $this->assertSame('catalog.read', $rows[0]['scopes']);
        $this->assertSame(42, (int) $rows[0]['customer_id']);
    }

    public function testListActiveReturnsNewestFirst(): void
    {
        $older = $this->insertRow(['created_at' => '2026-09-01 00:00:00']);
        $newer = $this->insertRow(['created_at' => '2026-09-09 00:00:00']);

        $rows = $this->repository->listActive($this->now());

        $this->assertSame([$newer, $older], array_map(static fn (array $r): int => (int) $r['id'], $rows));
    }

    public function testRevokeByIdRemovesTheConnectionFromTheList(): void
    {
        $id = $this->insertRow();

        $this->assertSame(1, $this->repository->revokeById($id, $this->now()));
        $this->assertSame([], $this->repository->listActive($this->now()));
    }

    public function testRevokeByIdReturnsZeroForUnknownId(): void
    {
        $this->assertSame(0, $this->repository->revokeById(999, $this->now()));
    }

    // ------------------------------------------------------------------
    //  条件付き UPDATE の原子的な消費（#38）
    // ------------------------------------------------------------------

    public function testMarkCodeUsedOnlyUpdatesAnUnusedCode(): void
    {
        $this->insertRow(['code_hash' => 'code-hash-1', 'code_used_at' => null]);

        $this->assertSame(1, $this->repository->markCodeUsed('code-hash-1', $this->now()));
        $row = $this->repository->findCode('code-hash-1');
        $this->assertSame('2026-09-10 10:30:00', $row['code_used_at']);

        // すでに使用済みなら 0 行（同時交換の敗者はここで負ける）
        $this->assertSame(0, $this->repository->markCodeUsed('code-hash-1', $this->now()->modify('+5 seconds')));
        $row = $this->repository->findCode('code-hash-1');
        $this->assertSame('2026-09-10 10:30:00', $row['code_used_at'], '使用済みの時刻は上書きしない');

        $this->assertSame(0, $this->repository->markCodeUsed('unknown-hash', $this->now()));
    }

    public function testRotateRefreshUpdatesOnlyMatchingActiveRow(): void
    {
        $this->insertRow(['refresh_hash' => 'old-hash']);
        $this->insertRow(['refresh_hash' => 'revoked-hash', 'revoked_at' => '2026-09-10 10:00:00']);
        $this->insertRow(['refresh_hash' => 'expired-hash', 'refresh_expires_at' => '2026-09-01 00:00:00']);

        $args = fn (string $oldHash): array => [
            $oldHash,
            'new-access',
            $this->now()->modify('+1 hour'),
            'new-refresh',
            $this->now()->modify('+30 days'),
            $this->now(),
        ];

        $this->assertSame(1, $this->repository->rotateRefresh(...$args('old-hash')));
        $row = $this->repository->findByRefreshHash('old-hash');
        $this->assertNull($row, '旧 refresh_hash は置き換わっている');
        $rotated = $this->repository->findByRefreshHash('new-refresh');
        $this->assertNotNull($rotated);
        $this->assertSame('new-access', $rotated['access_hash']);

        // 同時ローテーションの敗者：同じ旧ハッシュではもう 0 行
        $this->assertSame(0, $this->repository->rotateRefresh(...$args('old-hash')));
        // 失効済み・期限切れは回転できない
        $this->assertSame(0, $this->repository->rotateRefresh(...$args('revoked-hash')));
        $this->assertSame(0, $this->repository->rotateRefresh(...$args('expired-hash')));
    }

    public function testTransactionalCommitsAndRollsBack(): void
    {
        $this->insertRow(['code_hash' => 'tx-commit']);
        $this->insertRow(['code_hash' => 'tx-rollback']);

        $this->repository->transactional(function (): void {
            $this->repository->markCodeUsed('tx-commit', $this->now());
        });
        $this->assertSame('2026-09-10 10:30:00', $this->repository->findCode('tx-commit')['code_used_at']);

        try {
            $this->repository->transactional(function (): void {
                $this->repository->markCodeUsed('tx-rollback', $this->now());
                throw new \RuntimeException('boom');
            });
            $this->fail('exception must propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertNull($this->repository->findCode('tx-rollback')['code_used_at'], 'ロールバックで未消費に戻る');
        $this->assertSame(0, $this->connection->getTransactionNestingLevel());
    }
}
