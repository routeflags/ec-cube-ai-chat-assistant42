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
 * 動的クライアント登録（DCR / RFC 7591）で登録されたクライアントの保存先。
 *
 * 公開クライアント（`token_endpoint_auth_method: none`）しか登録しないため、
 * 秘密情報は持たない。`redirect_uris` は JSON 配列で保存する
 * （MySQL の JSON 列・SQLite の TEXT のどちらでも同じコードで扱える）。
 *
 * 同じ Repository 名前空間の McpOAuthRepository（認可コード・トークン行の保存先）とは、
 * テーブルも用途も別。
 */
class McpOAuthClientRepository
{
    public const TABLE = 'plg_ai_chat_assistant_mcp_oauth_client';

    public function __construct(private Connection $connection)
    {
    }

    /**
     * @param array<int, string> $redirectUris
     * @param string|null        $registeredIpHash 登録元 IP の SHA-256（64 桁）。分からなければ null
     */
    public function insert(
        string $clientId,
        array $redirectUris,
        ?string $clientName,
        DateTimeImmutable $createdAt,
        ?string $registeredIpHash = null,
    ): void {
        $this->connection->insert(self::TABLE, [
            'client_id' => $clientId,
            'redirect_uris' => json_encode(
                array_values($redirectUris),
                JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
            ),
            'client_name' => $clientName,
            'registered_ip_hash' => $registeredIpHash,
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * client_id で 1 件取得する。未登録なら null。
     *
     * `registered_at` と `registered_ip_hash` は同意画面での登録元表示に使う
     * （#29）。既存の登録行は NULL になりうる。
     *
     * @return array{
     *     client_name: string|null,
     *     redirect_uris: array<int, string>,
     *     registered_at: string|null,
     *     registered_ip_hash: string|null
     * }|null
     */
    public function find(string $clientId): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT client_name, redirect_uris, created_at, registered_ip_hash FROM ' . self::TABLE . ' WHERE client_id = ?',
            [$clientId]
        );

        if ($row === false) {
            return null;
        }

        $decoded = json_decode((string) ($row['redirect_uris'] ?? ''), true);
        if (!is_array($decoded)) {
            return null;
        }

        $redirectUris = [];
        foreach ($decoded as $uri) {
            if (is_string($uri)) {
                $redirectUris[] = $uri;
            }
        }

        $clientName = $row['client_name'] ?? null;
        $registeredAt = $row['created_at'] ?? null;
        $registeredIpHash = $row['registered_ip_hash'] ?? null;

        return [
            'client_name' => is_string($clientName) && $clientName !== '' ? $clientName : null,
            'redirect_uris' => $redirectUris,
            'registered_at' => is_string($registeredAt) && $registeredAt !== '' ? $registeredAt : null,
            'registered_ip_hash' => is_string($registeredIpHash) && $registeredIpHash !== '' ? $registeredIpHash : null,
        ];
    }
}
