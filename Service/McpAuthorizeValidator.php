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
 * 認可リクエスト（GET/POST /authorize）の検証。
 *
 * HTTP から切り離してあるため、セッション・CSRF・ログイン状態に依存しない。
 * 検証順序は RFC 6749 4.1.2.1 に合わせ、次の 2 段階にする。
 *
 * 1. `client_id` と `redirect_uri` — 失敗時は遷移先を信頼できないのでリダイレクトしない
 * 2. それ以降（response_type / PKCE / scope / resource）— `error` と `state` を付けて返す
 *
 * PKCE は `S256` のみ、scope は既知のものだけ、`resource` はこの店舗の `/mcp` のみ。
 */
final class McpAuthorizeValidator
{
    /**
     * `state` の上限。クライアントが使うのは UUID や短い文字列で、URL への反射を無制限にしない。
     */
    private const MAX_STATE_LENGTH = 512;

    public function __construct(private McpOAuthClientRegistry $clients)
    {
    }

    /**
     * @param array<string, mixed> $params クエリまたはフォームボディ
     * @param string               $expectedResource この店舗の MCP エンドポイント URL
     * @param string               $issuer この店舗の認可サーバー識別子（RFC 9207。店舗のベース URL）
     *
     * @throws McpOAuthException
     */
    public function validate(array $params, string $expectedResource, string $issuer = ''): McpAuthorizeRequest
    {
        // ---- 1. 遷移先を確定させるまで（リダイレクト不可）----
        $clientId = $this->string($params, 'client_id');
        $client = $this->clients->find($clientId);
        if ($client === null) {
            throw new McpOAuthException('invalid_request', 'Unknown or missing client_id');
        }

        $redirectUri = $this->string($params, 'redirect_uri');
        if (!$this->clients->isRedirectUriRegistered($clientId, $redirectUri)) {
            throw new McpOAuthException('invalid_request', 'redirect_uri is not registered for this client');
        }

        $state = $this->string($params, 'state');
        if (strlen($state) > self::MAX_STATE_LENGTH) {
            // 長すぎる state はそのまま反射せず、state なしでエラーを返す
            throw new McpOAuthException('invalid_request', 'state is too long', $redirectUri, '', $issuer);
        }

        // ---- 2. redirect_uri が確定した後（`error` + `state` を付けて返す）----
        try {
            return $this->buildRequest($params, $clientId, $client, $redirectUri, $state, $expectedResource, $issuer);
        } catch (McpOAuthException $e) {
            throw new McpOAuthException($e->getError(), $e->getErrorDescription(), $redirectUri, $state, $issuer);
        }
    }

    /**
     * 遷移先が確定した後の検証。失敗時はリダイレクト用の文脈を呼び出し元が付ける。
     *
     * @param array<string, mixed>                                   $params
     * @param array{name: string, redirect_uris: array<int, string>, registered_at?: string|null, registered_ip_hash?: string|null} $client
     *
     * @throws McpOAuthException
     */
    private function buildRequest(
        array $params,
        string $clientId,
        array $client,
        string $redirectUri,
        string $state,
        string $expectedResource,
        string $issuer,
    ): McpAuthorizeRequest {
        $responseType = $this->string($params, 'response_type');
        if ($responseType !== 'code') {
            throw new McpOAuthException('unsupported_response_type', 'response_type=code is required');
        }

        $codeChallenge = $this->string($params, 'code_challenge');
        $method = $this->string($params, 'code_challenge_method');
        if (strtoupper($method) !== McpPkce::METHOD || !McpPkce::isValidChallenge($codeChallenge)) {
            throw new McpOAuthException('invalid_request', 'PKCE S256 is required');
        }

        $scopes = McpOAuthScopes::parse($this->string($params, 'scope'));

        $resource = $this->string($params, 'resource');
        if ($resource !== '' && rtrim($resource, '/') !== rtrim($expectedResource, '/')) {
            throw new McpOAuthException('invalid_target', 'resource is not this shop MCP endpoint');
        }

        return new McpAuthorizeRequest(
            $clientId,
            $client['name'],
            $redirectUri,
            $scopes,
            $codeChallenge,
            $state,
            $resource !== '' ? $resource : $expectedResource,
            $issuer,
            $this->clients->isBuiltIn($clientId),
            $client['registered_at'] ?? null,
            $client['registered_ip_hash'] ?? null,
        );
    }

    /**
     * クエリ値は重複や配列で送られうるため、文字列のみを採用する。
     *
     * @param array<string, mixed> $params
     */
    private function string(array $params, string $key): string
    {
        $value = $params[$key] ?? '';

        return is_string($value) ? $value : '';
    }
}
