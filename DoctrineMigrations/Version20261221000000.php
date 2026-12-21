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
 * 設定テーブルの `mcp_access_token` を 512 文字に広げる（#32）。
 *
 * 接続トークンを AES-256-GCM で暗号化して保存するため、暗号文は base64 で
 * 4/3 倍 + 28 バイト（nonce + tag）に膨らむ。32 文字のトークンでも
 * 128 文字に収まらないことがあるので列を広げる。
 *
 * 既存の平文トークンはそのまま残る（読み出し側が後方互換で受け付ける）。
 * SQLite は列長を強制しないため DDL は空（PlatformDdl 側で空配列を返す）。
 */
final class Version20261221000000 extends AbstractMigration
{
    use PlatformDdlTrait;

    private const CONFIG_TABLE = 'plg_ai_chat_assistant_config';
    private const COLUMN = 'mcp_access_token';
    private const WIDENED_LENGTH = 512;
    private const LEGACY_LENGTH = 128;

    public function getDescription(): string
    {
        return 'Widen mcp_access_token to 512 chars so the encrypted token fits.';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->hasTable(self::CONFIG_TABLE)) {
            return;
        }

        $table = $schema->getTable(self::CONFIG_TABLE);
        if (!$table->hasColumn(self::COLUMN)) {
            return;
        }

        $length = $table->getColumn(self::COLUMN)->getLength();
        if ($length !== null && $length >= self::WIDENED_LENGTH) {
            return;
        }

        $this->apply($this->ddl()->widenNullableStringColumn(
            self::CONFIG_TABLE,
            self::COLUMN,
            self::WIDENED_LENGTH
        ));
    }

    public function down(Schema $schema): void
    {
        if (!$schema->hasTable(self::CONFIG_TABLE)) {
            return;
        }

        $table = $schema->getTable(self::CONFIG_TABLE);
        if (!$table->hasColumn(self::COLUMN)) {
            return;
        }

        // 暗号文（base64）が 128 文字に収まらない行があるうちは縮めない（切り捨て防止）。
        $maxLength = $this->safeMaxLength();
        if ($maxLength === null || $maxLength > self::LEGACY_LENGTH) {
            return;
        }

        $this->apply($this->ddl()->widenNullableStringColumn(
            self::CONFIG_TABLE,
            self::COLUMN,
            self::LEGACY_LENGTH
        ));
    }

    /**
     * 現在の値の最大長（バイト数）。取れない場合は null（縮めない）。
     */
    private function safeMaxLength(): ?int
    {
        try {
            $value = $this->connection->fetchOne(
                'SELECT MAX(LENGTH(' . self::COLUMN . ')) FROM ' . self::CONFIG_TABLE
            );
        } catch (\Throwable) {
            return null;
        }

        return $value === null || $value === false ? null : (int) $value;
    }
}
