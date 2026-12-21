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
 * 設定テーブルに `mcp_oauth_dcr_enabled` を足す（#29）。
 *
 * 動的クライアント登録（POST /oauth/register）を管理画面から無効にできるように
 * する。既定は 1（有効）で、既存環境の動作を変えない。
 */
final class Version20261222000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    private const CONFIG_TABLE = 'plg_ai_chat_assistant_config';
    private const COLUMN = 'mcp_oauth_dcr_enabled';

    public function getDescription(): string
    {
        return 'Add mcp_oauth_dcr_enabled flag (dynamic client registration can be disabled from the admin settings).';
    }

    public function up(Schema $schema): void
    {
        if (
            !$schema->hasTable(self::CONFIG_TABLE)
            || $schema->getTable(self::CONFIG_TABLE)->hasColumn(self::COLUMN)
        ) {
            return;
        }

        $this->apply($this->ddl()->addColumn(
            self::CONFIG_TABLE,
            self::COLUMN,
            'SMALLINT DEFAULT 1 NOT NULL'
        ));
    }

    public function down(Schema $schema): void
    {
        if (
            !$schema->hasTable(self::CONFIG_TABLE)
            || !$schema->getTable(self::CONFIG_TABLE)->hasColumn(self::COLUMN)
        ) {
            return;
        }

        $this->apply($this->ddl()->dropColumn(self::CONFIG_TABLE, self::COLUMN));
    }
}
