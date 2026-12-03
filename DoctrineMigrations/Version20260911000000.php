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
 * 動的クライアント登録（DCR / RFC 7591）で登録されたクライアントの保存テーブル。
 *
 * 公開クライアントしか登録しない（client_secret を持たない）ため、秘密情報の列はない。
 * redirect_uris は承認済みの完全な URI を JSON 配列で持つ。
 * 既存のトークンテーブル（plg_ai_chat_assistant_mcp_oauth）とは用途が別。
 */
final class Version20260911000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Create plg_ai_chat_assistant_mcp_oauth_client table for dynamically registered MCP OAuth clients.';
    }

    public function up(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->createTable(
            'plg_ai_chat_assistant_mcp_oauth_client',
            [
                'client_id' => 'VARCHAR(255) NOT NULL',
                'redirect_uris' => $ddl->json() . ' NOT NULL',
                'client_name' => 'VARCHAR(255) DEFAULT NULL',
                'created_at' => $ddl->datetime() . ' NOT NULL',
            ],
            uniqueIndexes: [
                'uniq_mcp_oauth_client_id' => ['client_id'],
            ],
            bigintId: true,
            collation: 'utf8mb4_bin'
        ));
    }

    public function down(Schema $schema): void
    {
        $this->apply($this->ddl()->dropTable('plg_ai_chat_assistant_mcp_oauth_client'));
    }
}
