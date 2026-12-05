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
        $this->assertCount(13, $this->migrationSources());
    }

    public function testEveryMigrationBuildsDdlThroughPlatformDdl(): void
    {
        foreach ($this->migrationSources() as $file => $source) {
            $this->assertStringContainsString('use PlatformDdlTrait;', $source, $file);
            $this->assertStringContainsString('$this->ddl()', $source, $file);
        }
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
}
