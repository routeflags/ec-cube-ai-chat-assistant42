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

namespace Plugin\AiChatAssistant42\Service;

/**
 * 登録済みの MCP クライアント。
 *
 * `/authorize` は「登録された redirect_uri にしかコードを返さない」ことが前提なので、
 * クライアントの正本が要る。設計書 PR4 の CIMD（client_id の HTTPS 文書を取得）/ DCR を
 * 実装するまでの暫定として、コード内の定義を正本にする。
 *
 * ここに無い client_id は `invalid_request` として拒否し、redirect_uri も検証しない
 * （未登録クライアントの URI へは絶対に遷移しない）。
 */
final class McpOAuthClientRegistry
{
    /**
     * @var array<string, array{name: string, redirect_uris: array<int, string>}>
     */
    private const DEFAULT_CLIENTS = [
        // OpenAI の CIMD。redirect_uri は完全一致でのみ受け付ける。
        'https://chatgpt.com/oauth/client.json' => [
            'name' => 'ChatGPT',
            'redirect_uris' => [
                'https://chatgpt.com/connector_platform_oauth_redirect',
            ],
        ],
    ];

    /**
     * @var array<string, array{name: string, redirect_uris: array<int, string>}>
     */
    private array $clients;

    /**
     * @param array<string, array{name: string, redirect_uris: array<int, string>}>|null $clients
     *        テストや店舗側の差し替え用。null なら既定の登録済みクライアントを使う。
     */
    public function __construct(?array $clients = null)
    {
        $this->clients = $clients ?? self::DEFAULT_CLIENTS;
    }

    /**
     * @return array{name: string, redirect_uris: array<int, string>}|null
     */
    public function find(string $clientId): ?array
    {
        return $this->clients[$clientId] ?? null;
    }

    /**
     * 登録済み redirect_uri との完全一致のみを許可する（前方一致・ワイルドカードなし）。
     */
    public function isRedirectUriRegistered(string $clientId, string $redirectUri): bool
    {
        $client = $this->find($clientId);
        if ($client === null) {
            return false;
        }

        foreach ($client['redirect_uris'] as $registered) {
            if (McpRedirectUri::matches($redirectUri, $registered)) {
                return true;
            }
        }

        return false;
    }
}
