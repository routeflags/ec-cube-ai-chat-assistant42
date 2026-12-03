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

/**
 * マイグレーションから {@see PlatformDdl} を使うための薄い入口。
 *
 * `$this->platform` は Doctrine Migrations が接続から設定するので、
 * ここから DB の方言を組み立てる。マイグレーション本文には MySQL 専用の DDL を
 * 書かないこと（PostgreSQL / SQLite で migrate が止まる）。
 *
 * このファイルは Version プレフィックスを持たないため、Doctrine Migrations の
 * 検出対象にはならない。
 */
trait PlatformDdlTrait
{
    private function ddl(): PlatformDdl
    {
        return new PlatformDdl($this->platform);
    }

    /**
     * 組み立てた SQL 文をまとめてマイグレーションに登録する。
     *
     * @param string|string[] $sql
     */
    private function apply(string|array $sql): void
    {
        foreach ((array) $sql as $statement) {
            $this->addSql($statement);
        }
    }
}
