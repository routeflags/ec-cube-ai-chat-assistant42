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

use PHPUnit\Framework\TestCase;

/**
 * マイグレーション本体に MySQL 専用 DDL が戻ってこないためのガード。
 *
 * 1 本でも `ENGINE = InnoDB` や `AUTO_INCREMENT` を直接書くと、
 * PostgreSQL / SQLite で `doctrine:migrations:migrate` が止まる。
 * DDL の組み立ては PlatformDdl に集約する。
 */
class MigrationDialectTest extends TestCase
{
    /**
     * MySQL でしか通らない DDL の断片。
     */
    private const MYSQL_ONLY_FRAGMENTS = [
        'AUTO_INCREMENT',
        'UNSIGNED',
        'ENGINE =',
        'DEFAULT CHARACTER SET',
        'COLLATE `',
        'addSql(',
    ];

    /**
     * @return array<string, string>
     */
    private function migrationSources(): array
    {
        $directory = dirname(__DIR__, 3) . '/DoctrineMigrations';
        $sources = [];
        foreach (glob($directory . '/Version*.php') ?: [] as $path) {
            $sources[basename($path)] = (string) file_get_contents($path);
        }

        return $sources;
    }

    public function testAllMigrationsAreFound(): void
    {
        $this->assertCount(21, $this->migrationSources());
    }

    public function testEveryMigrationBuildsDdlThroughPlatformDdl(): void
    {
        foreach ($this->migrationSources() as $file => $source) {
            $this->assertStringContainsString('use PlatformDdlTrait;', $source, $file);
            $this->assertStringContainsString('$this->ddl()', $source, $file);
        }
    }

    /**
     * エンティティの列が、どのマイグレーションでも作られていない状態を防ぐ。
     *
     * 実際に `Entity\Config::$responseMode` がこの穴で、配布パッケージを新しい
     * EC-CUBE に入れると、列が無いのに SELECT して店頭が 500 になった。
     * ここでは Config の列名がマイグレーションのどこかに現れることだけを固定する
     * （型・既定値の一致は PlatformDdlTest と実機の schema:update で見る）。
     */
    public function testConfigColumnsAreCoveredByMigrations(): void
    {
        $entity = (string) file_get_contents(dirname(__DIR__, 3) . '/Entity/Config.php');
        $sources = implode("\n", $this->migrationSources());

        $columns = $this->configColumnNames($entity);
        $this->assertNotEmpty($columns, 'Config の列定義を読めなかった');

        foreach ($columns as $column) {
            $this->assertStringContainsString(
                $column,
                $sources,
                sprintf('Entity\\Config の列「%s」を作るマイグレーションが無い', $column)
            );
        }
    }

    /**
     * Config エンティティの列名を集める。
     *
     * 名前を明示した列はその値、明示が無い列はプロパティ名の snake_case。
     *
     * @return string[]
     */
    private function configColumnNames(string $entity): array
    {
        $lines = preg_split('/\R/', $entity) ?: [];
        $columns = [];

        foreach ($lines as $index => $line) {
            if (!str_contains($line, '@ORM\\Column')) {
                continue;
            }

            if (preg_match('/name="([a-z0-9_]+)"/i', $line, $match) === 1) {
                $columns[] = strtolower($match[1]);

                continue;
            }

            $limit = min($index + 8, count($lines));
            for ($next = $index + 1; $next < $limit; $next++) {
                if (preg_match('/private\s+[^$]*\$([A-Za-z0-9_]+)/', $lines[$next], $match) === 1) {
                    $columns[] = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $match[1]));

                    break;
                }
            }
        }

        return array_values(array_unique($columns));
    }

    public function testNoMigrationContainsMysqlOnlyDdl(): void
    {
        foreach ($this->migrationSources() as $file => $source) {
            foreach (self::MYSQL_ONLY_FRAGMENTS as $fragment) {
                $this->assertStringNotContainsString(
                    $fragment,
                    $source,
                    sprintf('%s に MySQL 専用の DDL 断片「%s」がある', $file, $fragment)
                );
            }
        }
    }

    /**
     * ドラフト Entity の索引宣言がマイグレーションと同じ名前を持つこと。
     *
     * Entity 側に索引が無いと、プラグイン更新時の schema 同期でマイグレーションが
     * 作った索引が落とされる。逆に名前が違うと DB に重複した索引ができる。
     */
    public function testOrderDraftEntitiesDeclareTheSameIndexesAsTheMigration(): void
    {
        $root = dirname(__DIR__, 3);
        $draft = (string) file_get_contents($root . '/Entity/OrderDraft.php');
        $item = (string) file_get_contents($root . '/Entity/OrderDraftItem.php');
        $migration = (string) file_get_contents($root . '/DoctrineMigrations/Version20261205000000.php');
        $attributionMigration = (string) file_get_contents($root . '/DoctrineMigrations/Version20261227000001.php');

        foreach (['uniq_order_draft_token', 'idx_order_draft_customer'] as $name) {
            $this->assertStringContainsString($name, $migration);
            $this->assertStringContainsString($name, $draft, "Entity/OrderDraft.php に {$name} が無い");
        }

        $this->assertStringContainsString('idx_order_draft_order_no', $attributionMigration);
        $this->assertStringContainsString(
            'idx_order_draft_order_no',
            $draft,
            'Entity/OrderDraft.php に idx_order_draft_order_no が無い'
        );

        $this->assertStringContainsString('idx_order_draft_item_draft', $migration);
        $this->assertStringContainsString(
            'idx_order_draft_item_draft',
            $item,
            'Entity/OrderDraftItem.php に idx_order_draft_item_draft が無い'
        );
    }
}
