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
 * MCP OAuth の認可コード・トークン保存テーブル。
 *
 * 平文は保存せず SHA-256 ハッシュのみを持つ。
 * 実装設計は Documents/MCP_OAUTH_DESIGN.md を参照。
 */
final class Version20260910000001 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Create plg_ai_chat_assistant_mcp_oauth table for MCP OAuth codes and tokens.';
    }

    public function up(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->createTable(
            'plg_ai_chat_assistant_mcp_oauth',
            [
                'code_hash' => 'CHAR(64) DEFAULT NULL',
                'code_expires_at' => $ddl->datetime() . ' DEFAULT NULL',
                'code_used_at' => $ddl->datetime() . ' DEFAULT NULL',
                'access_hash' => 'CHAR(64) DEFAULT NULL',
                'access_expires_at' => $ddl->datetime() . ' DEFAULT NULL',
                'refresh_hash' => 'CHAR(64) DEFAULT NULL',
                'refresh_expires_at' => $ddl->datetime() . ' DEFAULT NULL',
                'client_id' => 'VARCHAR(255) NOT NULL',
                'redirect_uri' => 'VARCHAR(255) NOT NULL',
                'code_challenge' => 'VARCHAR(128) DEFAULT NULL',
                'code_challenge_method' => 'VARCHAR(8) DEFAULT NULL',
                'scopes' => 'VARCHAR(255) NOT NULL',
                'customer_id' => 'INT DEFAULT NULL',
                'resource' => 'VARCHAR(255) NOT NULL',
                'revoked_at' => $ddl->datetime() . ' DEFAULT NULL',
                'created_at' => $ddl->datetime() . ' NOT NULL',
            ],
            indexes: [
                'idx_mcp_oauth_code' => ['code_hash'],
                'idx_mcp_oauth_access' => ['access_hash'],
                'idx_mcp_oauth_refresh' => ['refresh_hash'],
            ],
            bigintId: true,
            collation: 'utf8mb4_bin'
        ));
    }

    public function down(Schema $schema): void
    {
        $this->apply($this->ddl()->dropTable('plg_ai_chat_assistant_mcp_oauth'));
    }
}
