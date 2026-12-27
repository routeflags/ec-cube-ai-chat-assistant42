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
 * 設定テーブルに MCP の商品除外設定を足す（#41・G11）。
 *
 * - `mcp_excluded_category_ids`: カタログ・注文ツールから除外するカテゴリ ID（カンマ区切り）
 * - `mcp_exclude_download_products`: ダウンロード商品を注文対象外にするか（既定: 1 = 有効）
 */
final class Version20261227000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    private const CONFIG_TABLE = 'plg_ai_chat_assistant_config';

    public function getDescription(): string
    {
        return 'Add MCP product exclusion settings (excluded categories and download products).';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable(self::CONFIG_TABLE)) {
            return;
        }

        $table = $schema->getTable(self::CONFIG_TABLE);
        if (!$table->hasColumn('mcp_excluded_category_ids')) {
            $this->apply($this->ddl()->addColumn(
                self::CONFIG_TABLE,
                'mcp_excluded_category_ids',
                'TEXT DEFAULT NULL',
                after: 'mcp_order_payment_id'
            ));
        }
        if (!$table->hasColumn('mcp_exclude_download_products')) {
            $this->apply($this->ddl()->addColumn(
                self::CONFIG_TABLE,
                'mcp_exclude_download_products',
                'SMALLINT DEFAULT 1 NOT NULL',
                after: 'mcp_excluded_category_ids'
            ));
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable(self::CONFIG_TABLE)) {
            return;
        }

        $table = $schema->getTable(self::CONFIG_TABLE);
        if ($table->hasColumn('mcp_exclude_download_products')) {
            $this->apply($this->ddl()->dropColumn(self::CONFIG_TABLE, 'mcp_exclude_download_products'));
        }
        if ($table->hasColumn('mcp_excluded_category_ids')) {
            $this->apply($this->ddl()->dropColumn(self::CONFIG_TABLE, 'mcp_excluded_category_ids'));
        }
    }
}
