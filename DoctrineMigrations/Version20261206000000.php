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

namespace Plugin\AiChatAssistant42\DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Plugin\AiChatAssistant42\DoctrineMigrations\PlatformDdlTrait;

/**
 * 設定テーブルに `response_mode` を足す（エンティティとの差分の解消）。
 *
 * `Entity\Config::$responseMode` は以前から存在するが、これを作るマイグレーションが
 * 無かった。既存環境ではテーブルが別経路（スキーマ同期）で作られていたため表に出て
 * いなかったが、配布パッケージを新しい EC-CUBE に入れると、列が無いまま
 * `t0.response_mode` を SELECT して店頭が 500 になる（実測）。
 *
 * 既存の列はそのまま残す（hasColumn ガード）。down では追加した列だけを落とす。
 */
final class Version20261206000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    private const CONFIG_TABLE = 'plg_ai_chat_assistant_config';

    public function getDescription(): string
    {
        return 'Add response_mode to the plugin config table (entity/schema drift).';
    }

    public function up(Schema $schema): void
    {
        if (
            !$schema->hasTable(self::CONFIG_TABLE)
            || $schema->getTable(self::CONFIG_TABLE)->hasColumn('response_mode')
        ) {
            return;
        }

        $this->apply($this->ddl()->addColumn(
            self::CONFIG_TABLE,
            'response_mode',
            "VARCHAR(32) DEFAULT 'hybrid' NOT NULL"
        ));
    }

    public function down(Schema $schema): void
    {
        if (
            !$schema->hasTable(self::CONFIG_TABLE)
            || !$schema->getTable(self::CONFIG_TABLE)->hasColumn('response_mode')
        ) {
            return;
        }

        $this->apply($this->ddl()->dropColumn(self::CONFIG_TABLE, 'response_mode'));
    }
}
