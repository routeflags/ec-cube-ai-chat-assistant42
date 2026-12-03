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
 * ポジティブフィードバック機能用のフィードバックテーブルを作成する。
 */
final class Version20260821000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    public function getDescription(): string
    {
        return 'Create plg_ai_chat_assistant_feedback table for positive/negative feedback.';
    }

    public function up(Schema $schema): void
    {
        $ddl = $this->ddl();

        $this->apply($ddl->createTable(
            'plg_ai_chat_assistant_feedback',
            [
                'session_id' => 'VARCHAR(64) NOT NULL',
                'feedback' => 'VARCHAR(16) NOT NULL',
                'created_at' => $ddl->withComment(
                    $ddl->datetime() . ' NOT NULL',
                    '(DC2Type:datetimetz)'
                ),
            ],
            uniqueIndexes: [
                'uniq_session_feedback' => ['session_id'],
            ],
            indexes: [
                'idx_feedback' => ['feedback'],
                'idx_feedback_created_at' => ['created_at'],
            ]
        ));
    }

    public function down(Schema $schema): void
    {
        $this->apply($this->ddl()->dropTable('plg_ai_chat_assistant_feedback'));
    }
}
