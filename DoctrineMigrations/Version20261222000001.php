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
use Plugin\AiChatAssistant42\DoctrineMigrations\PlatformDdlTrait;

/**
 * DCR クライアントテーブルに `registered_ip_hash` を足す（#29）。
 *
 * 同意画面で「いつ・どこから登録されたアプリか」を表示して、身に覚えのない
 * 登録に気づけるようにする。IP そのものは保存せず SHA-256 ハッシュだけを持つ。
 * 既存の登録クライアントは NULL（表示なし）で従来どおり使える。
 */
final class Version20261222000001 extends AbstractMigration
{
    use PlatformDdlTrait;

    private const CLIENT_TABLE = 'plg_ai_chat_assistant_mcp_oauth_client';
    private const COLUMN = 'registered_ip_hash';

    public function getDescription(): string
    {
        return 'Add registered_ip_hash to the DCR client table so the consent screen can show where the client was registered.';
    }

    public function up(Schema $schema): void
    {
        if (
            !$schema->hasTable(self::CLIENT_TABLE)
            || $schema->getTable(self::CLIENT_TABLE)->hasColumn(self::COLUMN)
        ) {
            return;
        }

        $this->apply($this->ddl()->addColumn(
            self::CLIENT_TABLE,
            self::COLUMN,
            'VARCHAR(64) DEFAULT NULL',
            after: 'client_name'
        ));
    }

    public function down(Schema $schema): void
    {
        if (
            !$schema->hasTable(self::CLIENT_TABLE)
            || !$schema->getTable(self::CLIENT_TABLE)->hasColumn(self::COLUMN)
        ) {
            return;
        }

        $this->apply($this->ddl()->dropColumn(self::CLIENT_TABLE, self::COLUMN));
    }
}
