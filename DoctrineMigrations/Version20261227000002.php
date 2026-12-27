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

/**
 * 設定テーブルに MCP の公開設定と規約確認を足す。
 *
 * - `mcp_enabled`: 外部 AI 接続（MCP）を公開するか（既定: 1 = 有効、従来動作）
 * - `mcp_terms_acknowledged`: ChatGPT プラグインのガイドラインを確認したか（既定: 0 = 未確認）
 */
final class Version20261227000002 extends AbstractMigration
{
    use PlatformDdlTrait;

    private const CONFIG_TABLE = 'plg_ai_chat_assistant_config';

    public function getDescription(): string
    {
        return 'Add MCP availability and terms acknowledgement settings.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable(self::CONFIG_TABLE)) {
            return;
        }

        $table = $schema->getTable(self::CONFIG_TABLE);
        if (!$table->hasColumn('mcp_enabled')) {
            $this->apply($this->ddl()->addColumn(
                self::CONFIG_TABLE,
                'mcp_enabled',
                'SMALLINT DEFAULT 1 NOT NULL',
                after: 'mcp_exclude_download_products'
            ));
        }
        if (!$table->hasColumn('mcp_terms_acknowledged')) {
            $this->apply($this->ddl()->addColumn(
                self::CONFIG_TABLE,
                'mcp_terms_acknowledged',
                'SMALLINT DEFAULT 0 NOT NULL',
                after: 'mcp_enabled'
            ));
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable(self::CONFIG_TABLE)) {
            return;
        }

        $table = $schema->getTable(self::CONFIG_TABLE);
        if ($table->hasColumn('mcp_terms_acknowledged')) {
            $this->apply($this->ddl()->dropColumn(self::CONFIG_TABLE, 'mcp_terms_acknowledged'));
        }
        if ($table->hasColumn('mcp_enabled')) {
            $this->apply($this->ddl()->dropColumn(self::CONFIG_TABLE, 'mcp_enabled'));
        }
    }
}
