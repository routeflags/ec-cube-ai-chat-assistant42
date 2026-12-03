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
 * 返信先メールのハッシュ化（I-30）: email_reply_address_hash + enc を追加し平文保存を廃止。
 *
 * - 既存平文は backfill せず NULL のまま（互換保持）。新規保存は hash+enc のみ。
 * - enc は 30日で Command により NULL 化、hash は保持（集計用）。
 */
final class Version20260902000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Add email_reply_address_hash and enc for hashed storage (I-30).';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('plg_ai_chat_assistant_log')) {
            return;
        }

        $ddl = $this->ddl();
        $table = $schema->getTable('plg_ai_chat_assistant_log');

        if (!$table->hasColumn('email_reply_address_hash')) {
            $this->apply($ddl->addColumn(
                'plg_ai_chat_assistant_log',
                'email_reply_address_hash',
                'VARCHAR(64) DEFAULT NULL',
                after: 'email_reply_address',
                comment: 'hmac_sha256 64hex'
            ));
        }
        if (!$table->hasColumn('email_reply_address_enc')) {
            $this->apply($ddl->addColumn(
                'plg_ai_chat_assistant_log',
                'email_reply_address_enc',
                'TEXT DEFAULT NULL',
                after: 'email_reply_address_hash',
                comment: 'AES-256-GCM encrypted email'
            ));
        }
        if (!$table->hasIndex('idx_log_email_hash')) {
            $this->apply($ddl->createIndex(
                'idx_log_email_hash',
                'plg_ai_chat_assistant_log',
                ['email_reply_address_hash']
            ));
        }
    }

    public function down(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->dropIndex('idx_log_email_hash', 'plg_ai_chat_assistant_log'));
        $this->apply($ddl->dropColumn('plg_ai_chat_assistant_log', 'email_reply_address_enc'));
        $this->apply($ddl->dropColumn('plg_ai_chat_assistant_log', 'email_reply_address_hash'));
    }
}
