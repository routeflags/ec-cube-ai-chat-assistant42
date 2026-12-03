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
 * チャットログにメール返信依頼機能のカラムを追加する。
 */
final class Version20260816000002 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Add email_reply_address and email_replied_at columns to chat log.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('plg_ai_chat_assistant_log')) {
            return;
        }

        $ddl = $this->ddl();
        $table = $schema->getTable('plg_ai_chat_assistant_log');

        if (!$table->hasColumn('email_reply_address')) {
            $this->apply($ddl->addColumn(
                'plg_ai_chat_assistant_log',
                'email_reply_address',
                'VARCHAR(255) DEFAULT NULL'
            ));
        }
        if (!$table->hasColumn('email_replied_at')) {
            $this->apply($ddl->addColumn(
                'plg_ai_chat_assistant_log',
                'email_replied_at',
                $ddl->datetime() . ' DEFAULT NULL'
            ));
        }
        if (!$table->hasIndex('idx_email_reply')) {
            $this->apply($ddl->createIndex(
                'idx_email_reply',
                'plg_ai_chat_assistant_log',
                ['email_reply_address']
            ));
        }
    }

    public function down(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->dropIndex('idx_email_reply', 'plg_ai_chat_assistant_log'));
        $this->apply($ddl->dropColumn('plg_ai_chat_assistant_log', 'email_reply_address'));
        $this->apply($ddl->dropColumn('plg_ai_chat_assistant_log', 'email_replied_at'));
    }
}
