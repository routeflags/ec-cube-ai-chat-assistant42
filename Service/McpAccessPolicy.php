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

/**
 * MCP エンドポイントの認証・CORS ポリシー。
 *
 * `/mcp` は常に認証必須（#23）。管理画面で設定した接続トークンが未設定でも
 * 公開モードには戻さず、資格情報が無ければ必ず不許可にする。
 * CORS は `mcp_allowed_origins` を設定したときだけ許可リストに一致する Origin に
 * ヘッダを返す（未設定ならヘッダを付けない）。ブラウザから直接呼ぶ用途だけ
 * 許可リストを設定する。
 *
 * トークンは `Authorization: Bearer <token>` または `X-MCP-Token: <token>` で受理する。
 * 比較は hash_equals で行い、先頭一致などのタイミング差を作らない。
 *
 * 静的トークンと一致しない Bearer は OAuth のアクセストークンとして検証する
 * （authenticate()）。どちらで認証されたかは McpAuthenticationResult が持ち、
 * scope 制限をかけるかはそこから決まる。
 *
 * 管理画面の接続トークンは DB に暗号文（AES-256-GCM）で保存される（#32）。
 * 復号できない値は「設定済みだが一致しない」として扱い（公開モードに戻さない）、
 * 暗号文のまま比較しない。既存の平文トークンも後方互換で認証できる。
 */
final class McpAccessPolicy
{
    public function __construct(
        private ?ConfigRepository $configRepository = null,
        private ?string $accessToken = null,
        private ?string $allowedOrigins = null,
        private ?McpOAuthService $oauthService = null,
        private ?ApiKeyEncryptor $apiKeyEncryptor = null,
    ) {
    }

    /**
     * 呼び出し元の識別。
     *
     * 受理する資格情報は 2 種類:
     * - 管理画面で設定した静的トークン（`Authorization: Bearer` または `X-MCP-Token`）
     * - OAuth のアクセストークン（`Authorization: Bearer` のみ。RFC 6750）
     *
     * 接続トークン未設定でも未認証の呼び出しは必ず不許可（`/mcp` は常に認証必須。#23）。
     * トークンが提示されて無効なら「提示あり・不許可」を返し、呼び出し側が
     * 401 に `error="invalid_token"` を付けられるようにする。
     *
     * 認証の判断はこの 1 箇所だけ。`/mcp` 以外の入口を追加する場合もこれを呼ぶ
     * （静的トークンしか見ない旧 isAuthorized() は、OAuth トークンを通せず
     * 使い分けるとどちらかが漏れるため廃止した）。
     *
     * @param string $expectedResource この店舗の `/mcp` の絶対 URL（OAuth トークンの resource 照合用）
     */
    public function authenticate(
        ?string $authorizationHeader,
        ?string $tokenHeader,
        string $expectedResource,
    ): McpAuthenticationResult {
        $bearer = $this->extractBearer($authorizationHeader);
        $presented = $bearer ?? $this->extractCustomHeaderToken($tokenHeader);
        $configuredRaw = $this->configuredToken();
        $expected = $configuredRaw === null ? null : $this->decryptToken($configuredRaw);

        if ($presented === null) {
            // 接続トークンが未設定でも、復号できない場合も、未提示は必ず不許可（公開に戻さない）
            return McpAuthenticationResult::denied(false);
        }

        if ($expected !== null && hash_equals($expected, $presented)) {
            return McpAuthenticationResult::staticToken();
        }

        // 静的トークンと一致しない → OAuth のアクセストークンとして検証する。
        // X-MCP-Token は OAuth の運搬形式ではないため対象外（不一致はそのまま拒否）。
        $oauth = $bearer === null ? null : $this->authenticateOAuthBearer($bearer, $expectedResource);

        return $oauth ?? McpAuthenticationResult::denied(true);
    }

    /**
     * レート制限に使うクライアントキー（認証済み呼び出し用）。
     *
     * ChatGPT は共有 IP から来るため、IP 単位の制限は全利用者で共有されてしまう。
     * OAuth トークンで会員が確定できる場合は会員単位、
     * それ以外にトークンがあればトークン単位（SHA-256 の先頭 16 文字）に切り替える。
     *
     * ここでは**検証済みのトークン**だけを渡すこと。認証前に受け取っただけの
     * ヘッダをキーにすると、値を毎回変えるだけでバケットを使い分けられる。
     * 未認証の入口（Discovery や認証失敗の試行制限）は ipRateLimitKey() を使う。
     */
    public function rateLimitKey(
        string $clientIp,
        ?string $authorizationHeader,
        ?string $tokenHeader,
        ?int $customerId = null,
    ): string {
        if ($customerId !== null) {
            return 'cust.' . $customerId;
        }

        $presented = $this->extractPresentedToken($authorizationHeader, $tokenHeader);
        if ($presented !== null) {
            return 'tok.' . substr(hash('sha256', $presented), 0, 16);
        }

        return 'ip.' . $clientIp;
    }

    /**
     * IP に固定したレート制限キー。
     *
     * 認証を行わない入口（`/.well-known/mcp.json` や認証失敗の試行制限）で使う。
     * 未検証のトークンをキーにすると、値を毎回変えるだけで同じ IP のバケットを
     * 回避できるため、IP 以外の要素を混ぜない（#35）。
     */
    public function ipRateLimitKey(string $clientIp): string
    {
        return 'ip.' . $clientIp;
    }

    /**
     * CORS の `Access-Control-Allow-Origin` に返す値。
     *
     * 未設定なら null（ヘッダを付けない）。ブラウザから直接 `/mcp` を呼ぶには
     * `mcp_allowed_origins` に許可する Origin を設定する（#23）。
     * 設定済みなら一致した Origin のみ、不一致は null。許可リストに `*` が
     * 明示されている場合だけ `*` を返す。
     */
    public function allowedOrigin(?string $requestOrigin): ?string
    {
        $raw = $this->resolveAllowedOrigins();
        if ($raw === null) {
            return null;
        }

        if ($requestOrigin === null || trim($requestOrigin) === '') {
            return null;
        }

        $origin = strtolower(rtrim(trim($requestOrigin), '/'));
        foreach ($this->parseOrigins($raw) as $allowed) {
            if ($allowed === '*') {
                return '*';
            }
            if (strtolower(rtrim($allowed, '/')) === $origin) {
                return $requestOrigin;
            }
        }

        return null;
    }

    /**
     * 設定済みトークンの生値（管理画面の値、暗号文のまま）。未設定なら null。
     */
    private function configuredToken(): ?string
    {
        $token = $this->accessToken ?? $this->readConfig()?->getMcpAccessToken();
        $token = $token === null ? '' : trim($token);

        return $token === '' ? null : $token;
    }

    /**
     * 設定済みトークンを平文に直す。復号できない・空なら null（＝不一致扱い）。
     *
     * テスト用に注入された $accessToken は平文として扱い、DB 由来の値だけ
     * 復号を試す。既存の平文保存トークンは isEncrypted() が false のため
     * そのまま使う（後方互換）。
     */
    private function decryptToken(string $raw): ?string
    {
        if ($this->accessToken !== null || $this->apiKeyEncryptor === null) {
            return $raw;
        }

        if (!$this->apiKeyEncryptor->isEncrypted($raw)) {
            return $raw;
        }

        $plain = $this->apiKeyEncryptor->decrypt($raw);
        if ($plain === '' || $plain === $raw) {
            // 復号失敗（APP_SECRET 変更等）。暗号文をトークンとして比較しない。
            return null;
        }

        return $plain;
    }

    /**
     * OAuth のアクセストークンとして検証し、resource 束縛まで満たした場合だけ返す。
     */
    private function authenticateOAuthBearer(
        string $bearer,
        string $expectedResource,
    ): ?McpAuthenticationResult {
        if ($this->oauthService === null) {
            return null;
        }

        $auth = $this->oauthService->authenticate($bearer);
        if ($auth === null) {
            return null;
        }

        if (!$this->isBoundToResource($auth['resource'], $expectedResource)) {
            return null;
        }

        return McpAuthenticationResult::oauth($auth['scopes'], $auth['customer_id']);
    }

    /**
     * トークンがこの店舗の `/mcp` に束縛されているか。
     *
     * 末尾の `/` の差だけを許容し、それ以外は完全一致とする。
     * 自店舗の URL を特定できない（空）場合は照合できないため拒否する。
     */
    private function isBoundToResource(string $tokenResource, string $expectedResource): bool
    {
        $expected = rtrim(trim($expectedResource), '/');
        if ($expected === '') {
            return false;
        }

        return hash_equals($expected, rtrim(trim($tokenResource), '/'));
    }

    /**
     * 設定済み許可オリジン（管理画面の値）。
     */
    private function resolveAllowedOrigins(): ?string
    {
        $raw = $this->allowedOrigins ?? $this->readConfig()?->getMcpAllowedOrigins();
        $raw = $raw === null ? '' : trim($raw);

        return $raw === '' ? null : $raw;
    }

    /**
     * DB から設定を読む。未注入・DB 不可時は null。
     *
     * DB 障害時は接続トークンを読めないため静的トークンでの認証は不成立になる
     * （fail-closed）。OAuth トークンは McpOAuthService 側で別途検証する。
     * CORS 許可オリジンも読めないためヘッダを付けない。
     */
    private function readConfig(): ?\Plugin\AiChatAssistant42\Entity\Config
    {
        if ($this->configRepository === null) {
            return null;
        }

        try {
            return $this->configRepository->get();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Authorization ヘッダと X-MCP-Token ヘッダのどちらかから提示値を取り出す。
     */
    private function extractPresentedToken(?string $authorizationHeader, ?string $tokenHeader): ?string
    {
        return $this->extractBearer($authorizationHeader) ?? $this->extractCustomHeaderToken($tokenHeader);
    }

    /**
     * `Authorization: Bearer <token>` の値を取り出す。
     */
    private function extractBearer(?string $authorizationHeader): ?string
    {
        if ($authorizationHeader !== null && preg_match('/^Bearer\s+(.+)$/i', trim($authorizationHeader), $m) === 1) {
            $bearer = trim($m[1]);

            return $bearer === '' ? null : $bearer;
        }

        return null;
    }

    /**
     * `X-MCP-Token: <token>` の値を取り出す。
     */
    private function extractCustomHeaderToken(?string $tokenHeader): ?string
    {
        if ($tokenHeader !== null && trim($tokenHeader) !== '') {
            return trim($tokenHeader);
        }

        return null;
    }

    /**
     * "a.com, b.com" / 改行 / 空白区切りの許可オリジンを配列に分解する。
     *
     * @return array<int, string>
     */
    private function parseOrigins(string $raw): array
    {
        $parts = preg_split('/[\s,]+/', $raw) ?: [];

        return array_values(array_filter(array_map('trim', $parts), static fn (string $v): bool => $v !== ''));
    }
}
