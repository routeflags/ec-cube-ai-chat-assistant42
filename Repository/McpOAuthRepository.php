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

namespace Plugin\AiChatAssistant42\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;

/**
 * MCP OAuth の認可コードとトークンの保存先。
 *
 * 平文は保存せず、SHA-256 ハッシュのみを持つ。
 * 行の特定はコードハッシュで行い、lastInsertId に依存しない
 * （PostgreSQL でのシーケンス名指定を避け、3 DB で同じコードが動くようにするため）。
 */
class McpOAuthRepository
{
    public const TABLE = 'plg_ai_chat_assistant_mcp_oauth';

    /** 入れ子トランザクションのセーブポイント名（外側のトランザクションを生かす）。 */
    private const SAVEPOINT = 'plg_ai_chat_oauth';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param array<int, string> $scopes
     */
    public function createCode(
        string $clientId,
        string $redirectUri,
        array $scopes,
        string $codeChallenge,
        string $codeChallengeMethod,
        string $resource,
        ?int $customerId,
        string $codeHash,
        DateTimeImmutable $expiresAt,
        DateTimeImmutable $createdAt,
    ): void {
        $this->connection->insert(self::TABLE, [
            'code_hash' => $codeHash,
            'code_expires_at' => $expiresAt->format('Y-m-d H:i:s'),
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => $codeChallengeMethod,
            'scopes' => implode(' ', $scopes),
            'customer_id' => $customerId,
            'resource' => $resource,
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findCode(string $codeHash): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ' . self::TABLE . ' WHERE code_hash = ?',
            [$codeHash]
        );

        return $row === false ? null : $row;
    }

    /**
     * 認可コードを使用済みにする（条件付き UPDATE）。
     *
     * `code_used_at IS NULL` の行だけを更新し、更新できた行数（1 = 自分が消費した、
     * 0 = すでに他のリクエストが消費していた）を返す。
     * 確認してから更新するまでの間に別リクエストが交換しても、成功するのは片方だけになる（#38）。
     *
     * @return int 更新行数
     */
    public function markCodeUsed(string $codeHash, DateTimeImmutable $at): int
    {
        return (int) $this->connection->executeStatement(
            'UPDATE ' . self::TABLE . ' SET code_used_at = ? WHERE code_hash = ? AND code_used_at IS NULL',
            [$at->format('Y-m-d H:i:s'), $codeHash]
        );
    }

    /**
     * リフレッシュトークンを回転させる（条件付き UPDATE）。
     *
     * 指定した旧 `refresh_hash` がまだ有効（失効していない・期限内）のときだけ、
     * アクセストークンとリフレッシュトークンを置き換える。更新行数 1 = 自分が回転した、
     * 0 = すでに他のリクエストが回転させた・失効していた（#38）。
     *
     * @return int 更新行数
     */
    public function rotateRefresh(
        string $oldRefreshHash,
        string $accessHash,
        DateTimeImmutable $accessExpiresAt,
        string $newRefreshHash,
        DateTimeImmutable $refreshExpiresAt,
        DateTimeImmutable $now,
    ): int {
        return (int) $this->connection->executeStatement(
            'UPDATE ' . self::TABLE
            . ' SET access_hash = ?, access_expires_at = ?, refresh_hash = ?, refresh_expires_at = ?'
            . ' WHERE refresh_hash = ? AND revoked_at IS NULL'
            . ' AND (refresh_expires_at IS NULL OR refresh_expires_at > ?)',
            [
                $accessHash,
                $accessExpiresAt->format('Y-m-d H:i:s'),
                $newRefreshHash,
                $refreshExpiresAt->format('Y-m-d H:i:s'),
                $oldRefreshHash,
                $now->format('Y-m-d H:i:s'),
            ]
        );
    }

    /**
     * トランザクション内で $callback を実行し、例外時はロールバックする。
     *
     * EC-CUBE はリクエストをトランザクションで括っている（TransactionListener）
     * ため、ここは入れ子になることが多い。DBAL 3.5 の入れ子 rollBack() は
     * savepoint を使わない設定では外側を rollback-only にしてしまうので、
     * 外側が生きているときは savepoint を切って自分の分だけを戻す
     * （OrderPlacementService と同じ作法）。
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function transactional(callable $callback): mixed
    {
        $connection = $this->connection;
        $started = false;
        $savepoint = null;

        if ($connection->getTransactionNestingLevel() === 0) {
            $connection->beginTransaction();
            $started = true;
        } else {
            $savepoint = self::SAVEPOINT;
            $connection->createSavepoint($savepoint);
        }

        try {
            $result = $callback();
        } catch (\Throwable $e) {
            if ($started) {
                if ($connection->isTransactionActive()) {
                    $connection->rollBack();
                }
            } elseif ($savepoint !== null) {
                $connection->rollbackSavepoint($savepoint);
            }

            throw $e;
        }

        if ($started) {
            $connection->commit();
        } elseif ($savepoint !== null) {
            $connection->releaseSavepoint($savepoint);
        }

        return $result;
    }

    public function storeTokens(
        string $codeHash,
        string $accessHash,
        DateTimeImmutable $accessExpiresAt,
        string $refreshHash,
        DateTimeImmutable $refreshExpiresAt,
    ): void {
        $this->connection->update(
            self::TABLE,
            [
                'access_hash' => $accessHash,
                'access_expires_at' => $accessExpiresAt->format('Y-m-d H:i:s'),
                'refresh_hash' => $refreshHash,
                'refresh_expires_at' => $refreshExpiresAt->format('Y-m-d H:i:s'),
            ],
            ['code_hash' => $codeHash]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByAccessHash(string $accessHash): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ' . self::TABLE . ' WHERE access_hash = ?',
            [$accessHash]
        );

        return $row === false ? null : $row;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByRefreshHash(string $refreshHash): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT * FROM ' . self::TABLE . ' WHERE refresh_hash = ?',
            [$refreshHash]
        );

        return $row === false ? null : $row;
    }

    public function revoke(string $codeHash, DateTimeImmutable $at): void
    {
        $this->connection->update(
            self::TABLE,
            ['revoked_at' => $at->format('Y-m-d H:i:s')],
            ['code_hash' => $codeHash]
        );
    }

    /**
     * 有効な（失効・期限切れていない）接続一覧。
     *
     * 管理画面の「接続中のアプリ」用。アクセストークンが発行済みで、
     * refresh トークンも切れていない行を新しい順に返す。
     *
     * @return array<int, array<string, mixed>>
     */
    public function listActive(DateTimeImmutable $now, int $limit = 100): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT id, client_id, scopes, customer_id, resource, created_at, access_expires_at, refresh_expires_at'
            . ' FROM ' . self::TABLE
            . ' WHERE access_hash IS NOT NULL AND revoked_at IS NULL'
            . ' AND (refresh_expires_at IS NULL OR refresh_expires_at > ?)'
            . ' ORDER BY created_at DESC, id DESC'
            . ' LIMIT ' . max(1, $limit),
            [$now->format('Y-m-d H:i:s')]
        );
    }

    /**
     * ID 指定での失効（管理画面の「接続を解除」）。
     *
     * 戻り値は更新行数。存在しない ID なら 0。失効済みの行を再実行しても
     * 同じ時刻で上書きされるだけで、結果は変わらない。
     */
    public function revokeById(int $id, DateTimeImmutable $at): int
    {
        return (int) $this->connection->update(
            self::TABLE,
            ['revoked_at' => $at->format('Y-m-d H:i:s')],
            ['id' => $id]
        );
    }
}
