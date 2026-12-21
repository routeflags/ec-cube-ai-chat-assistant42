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

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SqlitePlatform;
use RuntimeException;

/**
 * マイグレーションの DDL を DB ごとの方言に変換する。
 *
 * 本プラグインの本番は MySQL だが、同じマイグレーションを PostgreSQL / SQLite でも
 * 流せるように、DB ごとに変わる部分だけをこのクラスに集約する。
 * 列型・索引・NOT NULL・既定値は、各 DB の自然な型で同じ意味になるようにする。
 *
 * - MySQL: INT UNSIGNED AUTO_INCREMENT / JSON / DATETIME / utf8mb4 + InnoDB
 * - PostgreSQL: SERIAL / JSON / TIMESTAMP(0) WITH TIME ZONE（通常索引は別文）
 * - SQLite: INTEGER PRIMARY KEY AUTOINCREMENT / TEXT / DATETIME（通常索引は別文）
 *
 * MySQL の出力は従来のマイグレーションと同じ DDL になるように保つ（適用済みの
 * 店舗のテーブル定義を変えないため）。
 *
 * このファイルはマイグレーション本体ではない（Version プレフィックスを持たない）
 * ため、Doctrine Migrations の検出対象にはならない。
 */
final class PlatformDdl
{
    private const MYSQL = 'mysql';
    private const POSTGRESQL = 'postgresql';
    private const SQLITE = 'sqlite';

    /** MySQL の既定照合順序。 */
    public const DEFAULT_COLLATION = 'utf8mb4_unicode_ci';

    private string $family;

    public function __construct(AbstractPlatform $platform)
    {
        $this->family = $this->detectFamily($platform);
    }

    /**
     * 符号なし整数の列型。MySQL 以外に UNSIGNED は無い。
     */
    public function unsignedInt(): string
    {
        return $this->family === self::MYSQL ? 'INT UNSIGNED' : 'INTEGER';
    }

    /**
     * JSON 列の型。SQLite に JSON 型は無いので TEXT に落とす。
     */
    public function json(): string
    {
        return $this->family === self::SQLITE ? 'TEXT' : 'JSON';
    }

    /**
     * 日時列の型。ORM 側のマッピングは datetimetz なので、PostgreSQL では
     * タイムゾーン付きにする（MySQL の DATETIME に相当する意味を保つ）。
     */
    public function datetime(): string
    {
        return $this->family === self::POSTGRESQL ? 'TIMESTAMP(0) WITH TIME ZONE' : 'DATETIME';
    }

    /**
     * 列コメントを付ける。COMMENT 句は MySQL だけなので他 DB では定義をそのまま返す。
     */
    public function withComment(string $definition, string $comment): string
    {
        if ($this->family !== self::MYSQL) {
            return $definition;
        }

        return $definition . ' COMMENT ' . $this->quote($comment);
    }

    /**
     * CREATE TABLE 文を組み立てる。主キーは常に自動採番の id 列。
     *
     * 索引の作り方が DB で異なるため戻り値は複数文になりうる。
     *
     * - MySQL: 索引を CREATE TABLE の中に埋め込む（従来の DDL と同じ）
     * - PostgreSQL / SQLite: 一意制約は CREATE TABLE の中、通常索引は別文
     *
     * いずれも IF NOT EXISTS を付け、適用済みの DB に再実行しても壊れないようにする。
     *
     * @param array<string, string>   $columns       列名 => 列定義（id は含めない）
     * @param array<string, string[]> $uniqueIndexes 制約名 => 列
     * @param array<string, string[]> $indexes       索引名 => 列
     * @param bool                    $bigintId      id を BIGINT にするか（既定は INT）
     * @param string                  $collation     MySQL の照合順序
     *
     * @return string[]
     */
    public function createTable(
        string $table,
        array $columns,
        array $uniqueIndexes = [],
        array $indexes = [],
        bool $bigintId = false,
        string $collation = self::DEFAULT_COLLATION
    ): array {
        $definitions = [$this->primaryKeyDefinition($bigintId)];
        foreach ($columns as $name => $definition) {
            $definitions[] = $name . ' ' . $definition;
        }
        if ($this->family !== self::SQLITE) {
            $definitions[] = 'PRIMARY KEY (id)';
        }
        foreach ($uniqueIndexes as $name => $uniqueColumns) {
            $definitions[] = $this->family === self::MYSQL
                ? sprintf('UNIQUE INDEX %s (%s)', $name, implode(', ', $uniqueColumns))
                : sprintf('CONSTRAINT %s UNIQUE (%s)', $name, implode(', ', $uniqueColumns));
        }

        $statements = [];
        if ($this->family === self::MYSQL) {
            foreach ($indexes as $name => $indexColumns) {
                $definitions[] = sprintf('INDEX %s (%s)', $name, implode(', ', $indexColumns));
            }

            $statements[] = sprintf(
                "CREATE TABLE IF NOT EXISTS %s (\n    %s\n) DEFAULT CHARACTER SET utf8mb4 COLLATE `%s` ENGINE = InnoDB",
                $table,
                implode(",\n    ", $definitions),
                $collation
            );

            return $statements;
        }

        $statements[] = sprintf(
            "CREATE TABLE IF NOT EXISTS %s (\n    %s\n)",
            $table,
            implode(",\n    ", $definitions)
        );
        foreach ($indexes as $name => $indexColumns) {
            $statements[] = $this->createIndex($name, $table, $indexColumns);
        }

        return $statements;
    }

    /**
     * 索引作成。MySQL には CREATE INDEX IF NOT EXISTS が無いので付けない。
     *
     * @param string[] $columns
     */
    public function createIndex(string $name, string $table, array $columns): string
    {
        return sprintf(
            'CREATE INDEX %s%s ON %s (%s)',
            $this->family === self::MYSQL ? '' : 'IF NOT EXISTS ',
            $name,
            $table,
            implode(', ', $columns)
        );
    }

    /**
     * 索引削除。MySQL は表ごと、PostgreSQL / SQLite はスキーマ全体で索引名が一意。
     */
    public function dropIndex(string $name, string $table): string
    {
        if ($this->family === self::MYSQL) {
            return sprintf('DROP INDEX %s ON %s', $name, $table);
        }

        return sprintf('DROP INDEX IF EXISTS %s', $name);
    }

    /**
     * 列追加。AFTER 句は MySQL だけなので他 DB では無視する。
     */
    public function addColumn(
        string $table,
        string $column,
        string $definition,
        ?string $after = null,
        ?string $comment = null
    ): string {
        if ($comment !== null) {
            $definition = $this->withComment($definition, $comment);
        }

        $sql = sprintf('ALTER TABLE %s ADD COLUMN %s %s', $table, $column, $definition);
        if ($after !== null && $this->family === self::MYSQL) {
            $sql .= ' AFTER ' . $after;
        }

        return $sql;
    }

    /**
     * 列削除。MySQL / PostgreSQL はそのまま、SQLite は 3.35 以降で対応する。
     */
    public function dropColumn(string $table, string $column): string
    {
        return sprintf('ALTER TABLE %s DROP COLUMN %s', $table, $column);
    }

    /**
     * テーブル削除。
     */
    public function dropTable(string $table): string
    {
        return sprintf('DROP TABLE IF EXISTS %s', $table);
    }

    /**
     * NULL 可能な文字列列の長さを変える。
     *
     * SQLite は列型の長さを強制しない（型アフィニティ）ため変更不要で、
     * 空配列を返す。PostgreSQL は型だけを変え、NULL 制約は既存のまま残す。
     * MySQL の MODIFY COLUMN は列定義を丸ごと書き換えるので DEFAULT NULL を明示する。
     *
     * @return string[]
     */
    public function widenNullableStringColumn(string $table, string $column, int $length): array
    {
        if ($this->family === self::SQLITE) {
            return [];
        }

        if ($this->family === self::POSTGRESQL) {
            return [sprintf('ALTER TABLE %s ALTER COLUMN %s TYPE VARCHAR(%d)', $table, $column, $length)];
        }

        return [sprintf('ALTER TABLE %s MODIFY COLUMN %s VARCHAR(%d) DEFAULT NULL', $table, $column, $length)];
    }

    private function detectFamily(AbstractPlatform $platform): string
    {
        if ($platform instanceof MySQLPlatform) {
            return self::MYSQL;
        }
        if ($platform instanceof PostgreSQLPlatform) {
            return self::POSTGRESQL;
        }
        if ($platform instanceof SqlitePlatform) {
            return self::SQLITE;
        }

        throw new RuntimeException(sprintf(
            'AiChatAssistant42: unsupported database platform "%s". Supported: MySQL, PostgreSQL, SQLite.',
            get_class($platform)
        ));
    }

    private function primaryKeyDefinition(bool $bigint): string
    {
        if ($this->family === self::SQLITE) {
            // SQLite で自動採番にするには INTEGER PRIMARY KEY AUTOINCREMENT を
            // 列定義に直接書く必要がある（表制約の PRIMARY KEY (id) 形式では
            // 採番されない）。
            return 'id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL';
        }

        if ($this->family === self::POSTGRESQL) {
            return $bigint ? 'id BIGSERIAL NOT NULL' : 'id SERIAL NOT NULL';
        }

        return $bigint
            ? 'id BIGINT UNSIGNED AUTO_INCREMENT NOT NULL'
            : 'id INT UNSIGNED AUTO_INCREMENT NOT NULL';
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
