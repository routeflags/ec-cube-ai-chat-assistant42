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
 * MCP 監査テーブル追加（WebMCP設計書 機能2b）。
 *
 * 引数・応答内容・個人情報は記録しない。
 * tool名・結果区分・所要時間・エラーコード・IPハッシュのみ。
 */
final class Version20260908000001 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Create plg_ai_chat_assistant_mcp_audit table for MCP audit logging.';
    }

    public function up(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->createTable(
            'plg_ai_chat_assistant_mcp_audit',
            [
                'tool_name' => 'VARCHAR(64) NOT NULL',
                'result' => 'VARCHAR(16) NOT NULL',
                'error_code' => 'VARCHAR(32) DEFAULT NULL',
                'duration_ms' => $ddl->unsignedInt() . ' DEFAULT NULL',
                'client_ip_hash' => 'VARCHAR(64) DEFAULT NULL',
                'created_at' => $ddl->withComment(
                    $ddl->datetime() . ' NOT NULL',
                    '(DC2Type:datetimetz)'
                ),
            ],
            indexes: [
                'idx_mcp_audit_tool_created' => ['tool_name', 'created_at'],
                'idx_mcp_audit_created' => ['created_at'],
            ],
            bigintId: true,
            collation: 'utf8mb4_bin'
        ));
    }

    public function down(Schema $schema): void
    {
        $this->apply($this->ddl()->dropTable('plg_ai_chat_assistant_mcp_audit'));
    }
}
