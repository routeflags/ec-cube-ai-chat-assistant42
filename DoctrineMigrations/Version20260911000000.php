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
    public function getDescription(): string
    {
        return 'Create plg_ai_chat_assistant_mcp_oauth_client table for dynamically registered MCP OAuth clients.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS plg_ai_chat_assistant_mcp_oauth_client ('
            . 'id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL, '
            . 'client_id VARCHAR(255) NOT NULL, '
            . 'redirect_uris JSON NOT NULL, '
            . 'client_name VARCHAR(255) DEFAULT NULL, '
            . 'created_at DATETIME NOT NULL, '
            . 'UNIQUE INDEX uniq_mcp_oauth_client_id (client_id), '
            . 'PRIMARY KEY(id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_bin` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        if ($schema->hasTable('plg_ai_chat_assistant_mcp_oauth_client')) {
            $this->addSql('DROP TABLE plg_ai_chat_assistant_mcp_oauth_client');
        }
    }
}
