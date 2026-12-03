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
 * AI チャットアシスタントのプラグイン設定テーブルを作成する。
 */
final class Version20260815000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Create plg_ai_chat_assistant_config table.';
    }

    public function up(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->createTable(
            'plg_ai_chat_assistant_config',
            [
                'provider' => "VARCHAR(32) NOT NULL DEFAULT 'openai'",
                'model' => "VARCHAR(128) NOT NULL DEFAULT 'gpt-4o'",
                'api_key_openai' => 'VARCHAR(255) DEFAULT NULL',
                'api_key_anthropic' => 'VARCHAR(255) DEFAULT NULL',
                'api_key_gemini' => 'VARCHAR(255) DEFAULT NULL',
                'system_prompt' => 'TEXT DEFAULT NULL',
                'max_tokens' => $ddl->unsignedInt() . ' NOT NULL DEFAULT 4096',
                'is_enabled' => 'SMALLINT NOT NULL DEFAULT 0',
                'rate_limit_per_minute' => $ddl->unsignedInt() . ' NOT NULL DEFAULT 30',
                'create_date' => $ddl->datetime() . ' NOT NULL',
                'update_date' => $ddl->datetime() . ' NOT NULL',
            ]
        ));
    }

    public function down(Schema $schema): void
    {
        $this->apply($this->ddl()->dropTable('plg_ai_chat_assistant_config'));
    }
}
