<?php

declare(strict_types=1);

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

namespace Plugin\AiChatAssistant42\Tests\Unit\DoctrineMigrations;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use PDO;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\DoctrineMigrations\PlatformDdl;
use RuntimeException;

/**
 * マイグレーションの DDL が DB ごとに妥当な形になることの回帰テスト。
 *
 * 本番は MySQL。MySQL の出力が従来のマイグレーションと同じ形（INT UNSIGNED
 * AUTO_INCREMENT / 索引は CREATE TABLE 内 / utf8mb4 + InnoDB）であることと、
 * PostgreSQL / SQLite でも実行できる形になることを両方固定する。
 */
class PlatformDdlTest extends TestCase
{
    private function ddl(AbstractPlatform $platform): PlatformDdl
    {
        return new PlatformDdl($platform);
    }

    /**
     * テスト用の小さなテーブル定義。
     *
     * @return array<string, string>
     */
    private function columns(PlatformDdl $ddl): array
    {
        return [
            'name' => 'VARCHAR(64) NOT NULL',
            'amount' => $ddl->unsignedInt() . ' NOT NULL DEFAULT 0',
            'payload' => $ddl->json() . ' DEFAULT NULL',
            'created_at' => $ddl->datetime() . ' NOT NULL',
        ];
    }

    public function testCreateTableOnMysqlMatchesLegacyDdl(): void
    {
        $ddl = $this->ddl(new MySQLPlatform());

        $sql = $ddl->createTable(
            'plg_example',
            $this->columns($ddl),
            uniqueIndexes: ['uniq_name' => ['name']],
            indexes: ['idx_amount' => ['amount', 'name']]
        );

        // MySQL は索引を CREATE TABLE の中に入れ、1 文で完結する
        $this->assertSame([
            "CREATE TABLE IF NOT EXISTS plg_example (\n"
            . "    id INT UNSIGNED AUTO_INCREMENT NOT NULL,\n"
            . "    name VARCHAR(64) NOT NULL,\n"
            . "    amount INT UNSIGNED NOT NULL DEFAULT 0,\n"
            . "    payload JSON DEFAULT NULL,\n"
            . "    created_at DATETIME NOT NULL,\n"
            . "    PRIMARY KEY (id),\n"
            . "    UNIQUE INDEX uniq_name (name),\n"
            . "    INDEX idx_amount (amount, name)\n"
            . ') DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci` ENGINE = InnoDB',
        ], $sql);
    }

    public function testCreateTableOnMysqlKeepsBigintIdAndCollation(): void
    {
        $ddl = $this->ddl(new MySQLPlatform());

        $sql = $ddl->createTable(
            'plg_example',
            ['name' => 'VARCHAR(64) NOT NULL'],
            bigintId: true,
            collation: 'utf8mb4_bin'
        );

        $this->assertCount(1, $sql);
        $this->assertStringContainsString('id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL', $sql[0]);
        $this->assertStringContainsString('COLLATE `utf8mb4_bin`', $sql[0]);
    }

    public function testCreateTableOnPostgresqlUsesSerialAndTimestamptz(): void
    {
        $ddl = $this->ddl(new PostgreSQLPlatform());

        $sql = $ddl->createTable(
            'plg_example',
            $this->columns($ddl),
            uniqueIndexes: ['uniq_name' => ['name']],
            indexes: ['idx_amount' => ['amount', 'name']],
            bigintId: true
        );

        $this->assertSame([
            "CREATE TABLE IF NOT EXISTS plg_example (\n"
            . "    id BIGSERIAL NOT NULL,\n"
            . "    name VARCHAR(64) NOT NULL,\n"
            . "    amount INTEGER NOT NULL DEFAULT 0,\n"
            . "    payload JSON DEFAULT NULL,\n"
            . "    created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL,\n"
            . "    PRIMARY KEY (id),\n"
            . "    CONSTRAINT uniq_name UNIQUE (name)\n"
            . ')',
            'CREATE INDEX IF NOT EXISTS idx_amount ON plg_example (amount, name)',
        ], $sql);
    }

    public function testCreateTableOnSqliteUsesAutoincrementPrimaryKey(): void
    {
        $ddl = $this->ddl(new SqlitePlatform());

        $sql = $ddl->createTable(
            'plg_example',
            $this->columns($ddl),
            uniqueIndexes: ['uniq_name' => ['name']],
            indexes: ['idx_amount' => ['amount', 'name']]
        );

        // SQLite は自動採番を列定義に書く必要があり、表制約の PRIMARY KEY は使わない
        $this->assertSame([
            "CREATE TABLE IF NOT EXISTS plg_example (\n"
            . "    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,\n"
            . "    name VARCHAR(64) NOT NULL,\n"
            . "    amount INTEGER NOT NULL DEFAULT 0,\n"
            . "    payload TEXT DEFAULT NULL,\n"
            . "    created_at DATETIME NOT NULL,\n"
            . "    CONSTRAINT uniq_name UNIQUE (name)\n"
            . ')',
            'CREATE INDEX IF NOT EXISTS idx_amount ON plg_example (amount, name)',
        ], $sql);
    }

    public function testColumnCommentsAreMysqlOnly(): void
    {
        $definition = 'VARCHAR(45) DEFAULT NULL';

        $this->assertSame(
            "VARCHAR(45) DEFAULT NULL COMMENT 'client IP'",
            $this->ddl(new MySQLPlatform())->withComment($definition, 'client IP')
        );
        $this->assertSame(
            $definition,
            $this->ddl(new PostgreSQLPlatform())->withComment($definition, 'client IP')
        );
        $this->assertSame(
            $definition,
            $this->ddl(new SqlitePlatform())->withComment($definition, 'client IP')
        );
    }

    public function testAddColumnKeepsAfterAndCommentOnlyOnMysql(): void
    {
        $mysql = $this->ddl(new MySQLPlatform())->addColumn(
            'plg_example',
            'client_ip',
            'VARCHAR(45) DEFAULT NULL',
            after: 'session_id',
            comment: 'client IP'
        );
        $this->assertSame(
            "ALTER TABLE plg_example ADD COLUMN client_ip VARCHAR(45) DEFAULT NULL COMMENT 'client IP' AFTER session_id",
            $mysql
        );

        foreach ([new PostgreSQLPlatform(), new SqlitePlatform()] as $platform) {
            $this->assertSame(
                'ALTER TABLE plg_example ADD COLUMN client_ip VARCHAR(45) DEFAULT NULL',
                $this->ddl($platform)->addColumn(
                    'plg_example',
                    'client_ip',
                    'VARCHAR(45) DEFAULT NULL',
                    after: 'session_id',
                    comment: 'client IP'
                )
            );
        }
    }

    public function testCreateIndexUsesIfNotExistsOutsideMysql(): void
    {
        $this->assertSame(
            'CREATE INDEX idx_example ON plg_example (name)',
            $this->ddl(new MySQLPlatform())->createIndex('idx_example', 'plg_example', ['name'])
        );
        $this->assertSame(
            'CREATE INDEX IF NOT EXISTS idx_example ON plg_example (name)',
            $this->ddl(new PostgreSQLPlatform())->createIndex('idx_example', 'plg_example', ['name'])
        );
        $this->assertSame(
            'CREATE INDEX IF NOT EXISTS idx_example ON plg_example (name)',
            $this->ddl(new SqlitePlatform())->createIndex('idx_example', 'plg_example', ['name'])
        );
    }

    public function testDropIndexFollowsPlatformSyntax(): void
    {
        $this->assertSame(
            'DROP INDEX idx_example ON plg_example',
            $this->ddl(new MySQLPlatform())->dropIndex('idx_example', 'plg_example')
        );
        $this->assertSame(
            'DROP INDEX IF EXISTS idx_example',
            $this->ddl(new PostgreSQLPlatform())->dropIndex('idx_example', 'plg_example')
        );
        $this->assertSame(
            'DROP INDEX IF EXISTS idx_example',
            $this->ddl(new SqlitePlatform())->dropIndex('idx_example', 'plg_example')
        );
    }

    public function testDropTableAndColumnAreShared(): void
    {
        foreach ([new MySQLPlatform(), new PostgreSQLPlatform(), new SqlitePlatform()] as $platform) {
            $ddl = $this->ddl($platform);
            $this->assertSame('DROP TABLE IF EXISTS plg_example', $ddl->dropTable('plg_example'));
            $this->assertSame(
                'ALTER TABLE plg_example DROP COLUMN name',
                $ddl->dropColumn('plg_example', 'name')
            );
        }
    }

    public function testWidenNullableStringColumnPerPlatform(): void
    {
        $this->assertSame(
            ['ALTER TABLE plg_example MODIFY COLUMN name VARCHAR(512) DEFAULT NULL'],
            $this->ddl(new MySQLPlatform())->widenNullableStringColumn('plg_example', 'name', 512)
        );
        $this->assertSame(
            ['ALTER TABLE plg_example ALTER COLUMN name TYPE VARCHAR(512)'],
            $this->ddl(new PostgreSQLPlatform())->widenNullableStringColumn('plg_example', 'name', 512)
        );
        // SQLite は列型の長さを強制しないので DDL を出さない
        $this->assertSame(
            [],
            $this->ddl(new SqlitePlatform())->widenNullableStringColumn('plg_example', 'name', 512)
        );
    }

    public function testUnsupportedPlatformIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/unsupported database platform/');

        $this->ddl(new SQLServerPlatform());
    }

    /**
     * SQLite の DDL が実際に流せること（構文エラーが無いこと）を確かめる。
     */
    public function testSqliteDdlIsExecutable(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite が無いため SQLite の実行確認をスキップする');
        }

        $ddl = $this->ddl(new SqlitePlatform());
        $statements = $ddl->createTable(
            'plg_example',
            $this->columns($ddl),
            uniqueIndexes: ['uniq_name' => ['name']],
            indexes: ['idx_amount' => ['amount', 'name']]
        );
        $statements[] = $ddl->addColumn(
            'plg_example',
            'client_ip',
            'VARCHAR(45) DEFAULT NULL',
            after: 'name',
            comment: 'client IP'
        );

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }

        $columns = $pdo->query('PRAGMA table_info(plg_example)')->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($columns, 'name');
        $this->assertSame(['id', 'name', 'amount', 'payload', 'created_at', 'client_ip'], $names);

        $indexes = $pdo->query('PRAGMA index_list(plg_example)')->fetchAll(PDO::FETCH_ASSOC);
        $indexNames = array_column($indexes, 'name');
        $this->assertContains('idx_amount', $indexNames);

        // id は INTEGER PRIMARY KEY (rowid 別名) なので、省略しても採番される
        $pdo->exec("INSERT INTO plg_example (name, amount, created_at) VALUES ('a', 1, '2026-01-01 00:00:00')");
        $this->assertSame(1, (int) $pdo->query('SELECT id FROM plg_example')->fetchColumn());
    }
}
