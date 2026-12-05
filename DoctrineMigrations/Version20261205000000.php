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
 * 注文書き込みツール（prepare_order / place_order）のスキーマ。
 *
 * 1. 注文ドラフト 2 テーブル（`plg_ai_chat_assistant_order_draft` / `_item`）。
 *    金額は提示時点のスナップショットで、確定時に再計算した値と突き合わせる。
 * 2. 管理者が選ぶ支払方法（`mcp_order_payment_id`）。実行時に名前で推定しないため ID を保存する。
 *
 * 金額・数量は DECIMAL(12,2)（EC-CUBE 本体の受注・明細と同じ精度）。
 * id は `$ddl->unsignedInt()` に任せ、本文に DB 方言を書かない。
 * 索引名は PostgreSQL の 63 バイト制限に収める。
 */
final class Version20261205000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    private const DRAFT_TABLE = 'plg_ai_chat_assistant_order_draft';
    private const DRAFT_ITEM_TABLE = 'plg_ai_chat_assistant_order_draft_item';
    private const CONFIG_TABLE = 'plg_ai_chat_assistant_config';

    public function getDescription(): string
    {
        return 'Create order draft tables and add the MCP order payment setting.';
    }

    public function up(Schema $schema): void
    {
        $ddl = $this->ddl();
        // 金額・数量。MySQL / PostgreSQL は DECIMAL、SQLite は NUMERIC アフィニティになる。
        $decimal = 'DECIMAL(12,2) NOT NULL DEFAULT 0';

        $this->apply($ddl->createTable(
            self::DRAFT_TABLE,
            [
                'customer_id' => $ddl->unsignedInt() . ' NOT NULL',
                // 生 token は保存しない（SHA-256 hex のみ）。大文字小文字を区別して照合する。
                'token_hash' => 'VARCHAR(64) NOT NULL',
                'payment_id' => $ddl->unsignedInt() . ' NOT NULL',
                'pref_id' => $ddl->unsignedInt() . ' NOT NULL',
                'addr01' => 'VARCHAR(255) NOT NULL',
                'addr02' => 'VARCHAR(255) DEFAULT NULL',
                'subtotal' => $decimal,
                'delivery_fee_total' => $decimal,
                'charge' => $decimal,
                'tax' => $decimal,
                'total' => $decimal,
                'expires_at' => $ddl->datetime() . ' NOT NULL',
                'status' => 'SMALLINT NOT NULL DEFAULT 1',
                'create_date' => $ddl->datetime() . ' NOT NULL',
                'update_date' => $ddl->datetime() . ' NOT NULL',
            ],
            uniqueIndexes: [
                'uniq_order_draft_token' => ['token_hash'],
            ],
            indexes: [
                'idx_order_draft_customer' => ['customer_id'],
            ],
            collation: 'utf8mb4_bin'
        ));

        $this->apply($ddl->createTable(
            self::DRAFT_ITEM_TABLE,
            [
                'draft_id' => $ddl->unsignedInt() . ' NOT NULL',
                'product_class_id' => $ddl->unsignedInt() . ' NOT NULL',
                'quantity' => $decimal,
                'unit_price' => $decimal,
            ],
            indexes: [
                'idx_order_draft_item_draft' => ['draft_id'],
            ],
            collation: 'utf8mb4_bin'
        ));

        if (!$schema->hasTable(self::CONFIG_TABLE)) {
            return;
        }

        if (!$schema->getTable(self::CONFIG_TABLE)->hasColumn('mcp_order_payment_id')) {
            $this->apply($ddl->addColumn(
                self::CONFIG_TABLE,
                'mcp_order_payment_id',
                $ddl->unsignedInt() . ' DEFAULT NULL'
            ));
        }
    }

    public function down(Schema $schema): void
    {
        $ddl = $this->ddl();

        if (
            $schema->hasTable(self::CONFIG_TABLE)
            && $schema->getTable(self::CONFIG_TABLE)->hasColumn('mcp_order_payment_id')
        ) {
            $this->apply($ddl->dropColumn(self::CONFIG_TABLE, 'mcp_order_payment_id'));
        }

        $this->apply($ddl->dropTable(self::DRAFT_ITEM_TABLE));
        $this->apply($ddl->dropTable(self::DRAFT_TABLE));
    }
}
