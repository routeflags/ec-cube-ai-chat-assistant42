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
 * AI チャットの会話ログテーブルを作成する。
 */
final class Version20260815000001 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Create plg_ai_chat_assistant_log table.';
    }

    public function up(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->createTable(
            'plg_ai_chat_assistant_log',
            [
                'session_id' => 'VARCHAR(64) NOT NULL',
                'provider' => 'VARCHAR(32) NOT NULL',
                'model' => 'VARCHAR(128) NOT NULL',
                'user_message' => 'TEXT NOT NULL',
                'assistant_reply' => 'TEXT NOT NULL',
                'tools_used' => $ddl->json() . ' DEFAULT NULL',
                'response_time_ms' => $ddl->unsignedInt() . ' DEFAULT NULL',
                'token_input' => $ddl->unsignedInt() . ' DEFAULT NULL',
                'token_output' => $ddl->unsignedInt() . ' DEFAULT NULL',
                'error_message' => 'TEXT DEFAULT NULL',
                'satisfaction_rating' => 'SMALLINT DEFAULT NULL',
                'is_resolved' => 'SMALLINT NOT NULL DEFAULT 0',
                'error_type' => 'VARCHAR(32) DEFAULT NULL',
                'product_id' => $ddl->unsignedInt() . ' DEFAULT NULL',
                'order_id' => $ddl->unsignedInt() . ' DEFAULT NULL',
                'created_at' => $ddl->datetime() . ' NOT NULL',
                'synced_at' => $ddl->datetime() . ' DEFAULT NULL',
            ],
            indexes: [
                'idx_plg_ai_chat_assistant_log_session' => ['session_id'],
                'idx_plg_ai_chat_assistant_log_created' => ['created_at'],
                'idx_plg_ai_chat_assistant_log_provider' => ['provider', 'model'],
            ],
            bigintId: true
        ));
    }

    public function down(Schema $schema): void
    {
        $this->apply($this->ddl()->dropTable('plg_ai_chat_assistant_log'));
    }
}
