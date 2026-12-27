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
 * 注文ドラフトに受注との紐付けと経路を足す。
 *
 * - `order_no`: 確定した受注の注文番号（`dtb_order.order_no`）。ChatGPT 経由の注文を
 *   受注と結びつけて集計するため。確定前は NULL。
 * - `channel`: 注文の経路（`mcp_direct` / `mcp_gateway`）。確定前は NULL。
 */
final class Version20261227000001 extends AbstractMigration
{
    use PlatformDdlTrait;

    private const DRAFT_TABLE = 'plg_ai_chat_assistant_order_draft';

    public function getDescription(): string
    {
        return 'Add order_no and channel to the order draft table for order attribution.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable(self::DRAFT_TABLE)) {
            return;
        }

        $ddl = $this->ddl();
        $table = $schema->getTable(self::DRAFT_TABLE);

        if (!$table->hasColumn('order_no')) {
            $this->apply($ddl->addColumn(
                self::DRAFT_TABLE,
                'order_no',
                'VARCHAR(255) DEFAULT NULL',
                after: 'status'
            ));
        }
        if (!$table->hasColumn('channel')) {
            $this->apply($ddl->addColumn(
                self::DRAFT_TABLE,
                'channel',
                'VARCHAR(16) DEFAULT NULL',
                after: 'order_no'
            ));
        }
        if (!$table->hasIndex('idx_order_draft_order_no')) {
            $this->apply($ddl->createIndex(
                'idx_order_draft_order_no',
                self::DRAFT_TABLE,
                ['order_no']
            ));
        }
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable(self::DRAFT_TABLE)) {
            return;
        }

        $ddl = $this->ddl();
        $this->apply($ddl->dropIndex('idx_order_draft_order_no', self::DRAFT_TABLE));
        $this->apply($ddl->dropColumn(self::DRAFT_TABLE, 'channel'));
        $this->apply($ddl->dropColumn(self::DRAFT_TABLE, 'order_no'));
    }
}
