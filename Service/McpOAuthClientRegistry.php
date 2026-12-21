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

use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\McpOAuthClientRepository;

/**
 * 登録済みの MCP クライアント。
 *
 * `/authorize` は「登録された redirect_uri にしかコードを返さない」ことが前提なので、
 * クライアントの正本が要る。優先順位はこのクラスの `resolve()` 1 箇所だけで決める。
 *
 * 1. コード内の既定クライアント（実機確認済みのもの。CIMD より優先する）
 * 2. 動的登録（DCR / POST /register）で DB に保存されたクライアント
 * 3. CIMD — `client_id` が https URL ならその文書を取得して redirect_uris を取り出す
 *
 * どれにも当たらない client_id は `invalid_request` として拒否し、redirect_uri も検証しない
 * （未登録クライアントの URI へは絶対に遷移しない）。CIMD の取得失敗も同じ扱いにする。
 *
 * 同じ client_id の解決結果はインスタンス内で 1 回だけ求め、保持する。
 * `/authorize` は `find()` と `isRedirectUriRegistered()` で同じ client_id を 2 回引くため。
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
     * DCR で登録されたクライアントの表示名。同意画面に出す。
     */
    private const FALLBACK_NAME = 'OAuth クライアント';

    /**
     * @var array<string, array{name: string, redirect_uris: array<int, string>}>
     */
    private array $clients;

    /**
     * 解決済みの client_id（未登録の null も含む）。
     *
     * @var array<string, array{name: string, redirect_uris: array<int, string>}|null>
     */
    private array $resolved = [];

    /**
     * @param array<string, array{name: string, redirect_uris: array<int, string>}>|null $clients
     *        テストや店舗側の差し替え用。null なら既定の登録済みクライアントを使う。
     */
    public function __construct(
        ?array $clients = null,
        private ?McpOAuthClientRepository $clientRepository = null,
        private ?McpClientMetadataFetcherInterface $cimdFetcher = null,
        private ?ConfigRepository $configRepository = null,
    ) {
        $this->clients = $clients ?? self::DEFAULT_CLIENTS;
    }

    /**
     * @return array{name: string, redirect_uris: array<int, string>}|null
     */
    public function find(string $clientId): ?array
    {
        if ($clientId === '') {
            return null;
        }

        if (array_key_exists($clientId, $this->resolved)) {
            return $this->resolved[$clientId];
        }

        return $this->resolved[$clientId] = $this->resolve($clientId);
    }

    /**
     * コード内の組み込み既定クライアントか（同意画面の「確認済み」判定、#29）。
     *
     * DCR で登録されたクライアントや CIMD のクライアントは、名前を自称できる
     * ため「未確認」として扱う。
     */
    public function isBuiltIn(string $clientId): bool
    {
        return isset($this->clients[$clientId]);
    }

    /**
     * 正本の優先順位（コード内既定 → DCR → CIMD）。判定はここだけ。
     *
     * DCR の登録済みクライアントには、同意画面での登録元表示に使う
     * `registered_at` と `registered_ip_hash` を付ける（#29）。
     *
     * @return array{name: string, redirect_uris: array<int, string>}|null
     */
    private function resolve(string $clientId): ?array
    {
        if (isset($this->clients[$clientId])) {
            return $this->clients[$clientId];
        }

        $registered = $this->clientRepository?->find($clientId);
        if ($registered !== null) {
            return [
                'name' => $registered['client_name'] ?? self::FALLBACK_NAME,
                'redirect_uris' => $registered['redirect_uris'],
                'registered_at' => $registered['registered_at'] ?? null,
                'registered_ip_hash' => $registered['registered_ip_hash'] ?? null,
            ];
        }

        // CIMD。管理画面の設定で無効にできる（#34）。https URL 以外や取得失敗は
        // null が返るため、未登録と同じ扱いになる。
        if (!$this->isCimdEnabled()) {
            return null;
        }

        return $this->cimdFetcher?->fetch($clientId);
    }

    /**
     * CIMD 取得が許可されているか。
     *
     * 設定が無い・読めない場合は既定（有効）として扱う（従来の動作を維持）。
     * 無効にしてもコード内既定クライアントと DCR の解決はそのまま使える。
     */
    private function isCimdEnabled(): bool
    {
        if ($this->configRepository === null) {
            return true;
        }

        try {
            $config = $this->configRepository->get();
        } catch (\Throwable) {
            return true;
        }

        return $config === null || $config->getMcpOAuthCimdEnabled() === 1;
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
