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

use DateTimeImmutable;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\McpOAuthClientRepository;

/**
 * 動的クライアント登録（DCR / RFC 7591）の検証と保存。
 *
 * 受け付けるのは **公開クライアントだけ**（`token_endpoint_auth_method: none`）。
 * 店舗の会員データを扱う認可サーバーで、登録だけで client_secret を持つ
 * confidential client を増やせる状態にはしない。
 *
 * 入力制約:
 * - `redirect_uris` 必須。https、またはループバック（http://localhost / http://127.0.0.1 / http://[::1]）
 *   のみ。前後一致・ワイルドカード・`#` 付きは拒否（{@see McpRedirectUri} と同じ規則）。
 *   1 クライアントあたり 10 件、1 件あたり 512 文字まで
 * - `response_types` は `["code"]` 固定、`grant_types` は
 *   `["authorization_code", "refresh_token"]` 固定（未指定は既定値、異なる値は invalid_client_metadata）
 * - `scope` は省略時 `McpOAuthScopes::ALL`。指定する場合は既知の scope のみ
 * - `client_name` は任意（同意画面の表示用）。100 文字まで
 *
 * 失敗は RFC 7591 3.2.2 の `invalid_redirect_uri` / `invalid_client_metadata` で返す。
 *
 * 管理画面の設定 `mcp_oauth_dcr_enabled` が 0（無効）のときは、検証の前に
 * `invalid_client_metadata` で登録を拒否する（#29）。設定が無い・読めない
 * 場合は既定（有効）として扱い、従来の動作を維持する。
 */
final class McpOAuthClientRegistrationService
{
    public const TOKEN_ENDPOINT_AUTH_METHOD = 'none';
    public const RESPONSE_TYPES = ['code'];
    public const GRANT_TYPES = ['authorization_code', 'refresh_token'];

    public const MAX_REDIRECT_URIS = 10;
    public const MAX_REDIRECT_URI_LENGTH = 512;
    private const MAX_CLIENT_NAME_LENGTH = 100;

    /** @var callable(): DateTimeImmutable */
    private $clock;

    /**
     * @param callable(): DateTimeImmutable|null $clock テスト用の時刻源
     * @param ConfigRepository|null               $configRepository DCR の有効/無効設定の読み出し元
     */
    public function __construct(
        private McpOAuthClientRepository $repository,
        ?callable $clock = null,
        private ?ConfigRepository $configRepository = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable();
    }

    /**
     * 登録要求を検証し、DB に保存して RFC 7591 3.2.1 の応答を返す。
     *
     * `client_id` は推測不能なランダム値（128 bit）。`client_secret` は発行しない。
     * 登録元 IP は同意画面での表示用に SHA-256 ハッシュで残す（#29）。
     *
     * @param array<string, mixed> $metadata デコード済みの登録要求
     * @param string|null          $clientIp 登録要求元の IP（分からなければ null）
     *
     * @return array<string, mixed>
     *
     * @throws McpOAuthRegistrationException
     */
    public function register(array $metadata, ?string $clientIp = null): array
    {
        if (!$this->isDcrEnabled()) {
            throw new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
                'Dynamic client registration is disabled'
            );
        }

        $this->assertTokenEndpointAuthMethod($metadata);
        $redirectUris = $this->redirectUris($metadata);
        $this->assertFixedValues($metadata, 'response_types', self::RESPONSE_TYPES);
        $this->assertFixedValues($metadata, 'grant_types', self::GRANT_TYPES);
        $scopes = $this->scopes($metadata);
        $clientName = $this->clientName($metadata);

        $clientId = self::generateClientId();
        $issuedAt = ($this->clock)();

        $this->repository->insert($clientId, $redirectUris, $clientName, $issuedAt, $this->hashIp($clientIp));

        $response = [
            'client_id' => $clientId,
            'client_id_issued_at' => $issuedAt->getTimestamp(),
            'redirect_uris' => $redirectUris,
            'token_endpoint_auth_method' => self::TOKEN_ENDPOINT_AUTH_METHOD,
            'grant_types' => self::GRANT_TYPES,
            'response_types' => self::RESPONSE_TYPES,
            'scope' => implode(' ', $scopes),
        ];

        if ($clientName !== null) {
            $response['client_name'] = $clientName;
        }

        return $response;
    }

    /**
     * 推測不能な client_id。CIMD の URL や既定クライアントと衝突しない形にする。
     */
    public static function generateClientId(): string
    {
        return 'mcp_' . bin2hex(random_bytes(16));
    }

    /**
     * DCR が許可されているか（#29）。
     *
     * 設定が無い・読めない場合は既定（有効）として扱う（従来の動作を維持）。
     * 無効にしても、登録済みのクライアントの解決には影響しない（こちらは
     * McpOAuthClientRegistry が担う）。
     */
    private function isDcrEnabled(): bool
    {
        if ($this->configRepository === null) {
            return true;
        }

        try {
            $config = $this->configRepository->get();
        } catch (\Throwable) {
            return true;
        }

        return $config === null || $config->getMcpOAuthDcrEnabled() === 1;
    }

    /**
     * 登録元 IP を表示用のハッシュにする（IP そのものは保存しない）。
     */
    private function hashIp(?string $clientIp): ?string
    {
        if ($clientIp === null || trim($clientIp) === '') {
            return null;
        }

        return hash('sha256', trim($clientIp));
    }

    /**
     * 公開クライアントだけを受け付ける。未指定は `none` とみなす。
     *
     * @param array<string, mixed> $metadata
     */
    private function assertTokenEndpointAuthMethod(array $metadata): void
    {
        if (!array_key_exists('token_endpoint_auth_method', $metadata)) {
            return;
        }

        if ($metadata['token_endpoint_auth_method'] !== self::TOKEN_ENDPOINT_AUTH_METHOD) {
            throw new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
                'token_endpoint_auth_method must be "none" (public clients only)'
            );
        }
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<int, string>
     */
    private function redirectUris(array $metadata): array
    {
        $uris = $metadata['redirect_uris'] ?? null;
        if (!is_array($uris) || $uris === [] || !array_is_list($uris)) {
            throw new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_REDIRECT_URI,
                'redirect_uris is required and must be a non-empty array of strings'
            );
        }

        if (count($uris) > self::MAX_REDIRECT_URIS) {
            throw new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_REDIRECT_URI,
                'redirect_uris must contain at most ' . self::MAX_REDIRECT_URIS . ' entries'
            );
        }

        $validated = [];
        foreach ($uris as $uri) {
            if (
                !is_string($uri)
                || strlen($uri) > self::MAX_REDIRECT_URI_LENGTH
                || !McpRedirectUri::isValidRedirectUri($uri)
            ) {
                throw new McpOAuthRegistrationException(
                    McpOAuthRegistrationException::INVALID_REDIRECT_URI,
                    'redirect_uris must be https URLs or http loopback URLs, without a fragment'
                );
            }
            $validated[] = $uri;
        }

        return array_values(array_unique($validated));
    }

    /**
     * 固定値のフィールド。未指定なら既定値（応答には常に既定値を返す）。
     *
     * 順序は問わない（同じ集合なら受け入れ、応答はこちら側の正規順で返す）。
     *
     * @param array<string, mixed> $metadata
     * @param array<int, string>   $fixed
     */
    private function assertFixedValues(array $metadata, string $key, array $fixed): void
    {
        if (!array_key_exists($key, $metadata)) {
            return;
        }

        $value = $metadata[$key];
        if (!is_array($value)) {
            throw new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
                $key . ' must be an array'
            );
        }

        $given = array_values($value);
        sort($given);
        $expected = $fixed;
        sort($expected);

        if ($given !== $expected) {
            throw new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
                $key . ' is fixed to [' . implode(', ', $fixed) . ']'
            );
        }
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<int, string>
     */
    private function scopes(array $metadata): array
    {
        $raw = $metadata['scope'] ?? null;
        if ($raw === null || $raw === '') {
            return McpOAuthScopes::ALL;
        }

        if (!is_string($raw)) {
            throw new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
                'scope must be a space-separated string'
            );
        }

        try {
            return McpOAuthScopes::parse($raw);
        } catch (McpOAuthException) {
            throw new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
                'scope contains unsupported values'
            );
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function clientName(array $metadata): ?string
    {
        $name = $metadata['client_name'] ?? null;
        if ($name === null) {
            return null;
        }

        if (!is_string($name) || mb_strlen($name) > self::MAX_CLIENT_NAME_LENGTH) {
            throw new McpOAuthRegistrationException(
                McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
                'client_name must be a string of at most ' . self::MAX_CLIENT_NAME_LENGTH . ' characters'
            );
        }

        $trimmed = trim($name);

        return $trimmed !== '' ? $trimmed : null;
    }
}
