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

    public function markCodeUsed(string $codeHash, DateTimeImmutable $at): void
    {
        $this->connection->update(
            self::TABLE,
            ['code_used_at' => $at->format('Y-m-d H:i:s')],
            ['code_hash' => $codeHash]
        );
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
