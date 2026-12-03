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
 * レート制限のIP分離と汎用化対応: plg_ai_chat_assistant_log に client_ip を追加し複合インデックスを作成。
 */
final class Version20260901000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Add client_ip to plg_ai_chat_assistant_log for per-IP rate limit and composite indexes.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable('plg_ai_chat_assistant_log')) {
            return;
        }

        $ddl = $this->ddl();
        $table = $schema->getTable('plg_ai_chat_assistant_log');

        // 冪等性: 既存カラム/インデックスがあればスキップ（手動リトライ対応）
        if (!$table->hasColumn('client_ip')) {
            $this->apply($ddl->addColumn(
                'plg_ai_chat_assistant_log',
                'client_ip',
                'VARCHAR(45) DEFAULT NULL',
                after: 'session_id',
                comment: 'client IP for rate limit'
            ));
        }
        if (!$table->hasIndex('idx_log_session_created')) {
            $this->apply($ddl->createIndex(
                'idx_log_session_created',
                'plg_ai_chat_assistant_log',
                ['session_id', 'created_at']
            ));
        }
        if (!$table->hasIndex('idx_log_ip_created')) {
            $this->apply($ddl->createIndex(
                'idx_log_ip_created',
                'plg_ai_chat_assistant_log',
                ['client_ip', 'created_at']
            ));
        }
    }

    public function down(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->dropIndex('idx_log_ip_created', 'plg_ai_chat_assistant_log'));
        $this->apply($ddl->dropIndex('idx_log_session_created', 'plg_ai_chat_assistant_log'));
        $this->apply($ddl->dropColumn('plg_ai_chat_assistant_log', 'client_ip'));
    }
}
