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
 * 通知ルールテーブルとアクセスルールテーブルを作成する。
 */
final class Version20260816000001 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Create notification and access_rule tables.';
    }

    public function up(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->createTable(
            'plg_ai_chat_assistant_notification',
            [
                'notification_type' => 'VARCHAR(32) NOT NULL',
                'trigger_event' => 'VARCHAR(64) NOT NULL',
                'config_json' => $ddl->json() . ' DEFAULT NULL',
                'is_active' => 'SMALLINT NOT NULL DEFAULT 1',
                'create_date' => $ddl->datetime() . ' NOT NULL',
                'update_date' => $ddl->datetime() . ' NOT NULL',
            ],
            indexes: [
                'idx_plg_ai_chat_assistant_notification_event' => ['trigger_event'],
                'idx_plg_ai_chat_assistant_notification_active' => ['is_active'],
            ]
        ));

        $this->apply($ddl->createTable(
            'plg_ai_chat_assistant_access_rule',
            [
                'rule_type' => 'VARCHAR(32) NOT NULL',
                'rule_value' => 'VARCHAR(255) NOT NULL',
                'action' => "VARCHAR(32) NOT NULL DEFAULT 'deny'",
                'is_active' => 'SMALLINT NOT NULL DEFAULT 1',
                'create_date' => $ddl->datetime() . ' NOT NULL',
                'update_date' => $ddl->datetime() . ' NOT NULL',
            ],
            indexes: [
                'idx_plg_ai_chat_assistant_access_rule_type' => ['rule_type'],
                'idx_plg_ai_chat_assistant_access_rule_active' => ['is_active'],
            ]
        ));
    }

    public function down(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->dropTable('plg_ai_chat_assistant_access_rule'));
        $this->apply($ddl->dropTable('plg_ai_chat_assistant_notification'));
    }
}
