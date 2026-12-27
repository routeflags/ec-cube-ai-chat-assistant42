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

namespace Plugin\AiChatAssistant42\Controller;

use Plugin\AiChatAssistant42\Service\McpAvailability;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\ShopContextService;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * MCP OAuth のメタデータ公開（RFC 9728 / RFC 8414）。
 *
 * - GET /.well-known/oauth-protected-resource — `/mcp` が要求する認可サーバーと scope
 * - GET /.well-known/oauth-authorization-server — 認可サーバーの各エンドポイント
 *
 * パスは設計書 3 章の固定値。店舗オリジンは ShopContextService から取るため、
 * 複数店舗・別ドメインでも同じコードで動く。
 */
class McpOAuthMetadataController
{
    /**
     * 保護リソースメタデータのパス（RFC 9728 3.1）。
     *
     * リソース識別子が `/mcp` のようにパスを持つ場合、仕様上の正規の場所は
     * パスを挿入した形（`PROTECTED_RESOURCE_PATH_MCP`）。ルート形しか置かない
     * サーバーもあるため、両方を同じ内容で応答する。
     */
    public const PROTECTED_RESOURCE_PATH = '/.well-known/oauth-protected-resource';
    public const PROTECTED_RESOURCE_PATH_MCP = '/.well-known/oauth-protected-resource/mcp';

    /**
     * 接続手順の説明先。店舗固有のページを持たないため、プラグインの README を指す。
     */
    private const DOCUMENTATION_URL = 'https://github.com/routeflags/ec-cube-ai-chat-assistant42';

    public function __construct(
        private ShopContextService $shopContextService,
        private ?McpAvailability $mcpAvailability = null,
    ) {
    }

    /**
     * GET /.well-known/oauth-protected-resource
     */
    public function protectedResource(): JsonResponse
    {
        if (!$this->isMcpEnabled()) {
            return $this->disabledResponse();
        }

        $baseUrl = $this->baseUrl();

        return $this->json([
            'resource' => $baseUrl . '/mcp',
            'authorization_servers' => [$baseUrl],
            'scopes_supported' => McpOAuthScopes::ALL,
            'resource_documentation' => self::DOCUMENTATION_URL,
        ]);
    }

    /**
     * GET /.well-known/oauth-authorization-server
     *
     * DCR（`registration_endpoint`）と CIMD（`client_id_metadata_document_supported`）は
     * 実装済みのため広告する。未実装の項目は広告しない方針は変えない。
     */
    public function authorizationServer(): JsonResponse
    {
        if (!$this->isMcpEnabled()) {
            return $this->disabledResponse();
        }

        $baseUrl = $this->baseUrl();
        $oauthBase = $baseUrl . '/ai-chat-assistant/oauth';

        return $this->json([
            'issuer' => $baseUrl,
            'authorization_endpoint' => $oauthBase . '/authorize',
            'token_endpoint' => $oauthBase . '/token',
            'revocation_endpoint' => $oauthBase . '/revoke',
            // /authorize は成功・エラーのどちらでも `iss` を返す（RFC 9207）。
            // ChatGPT はこれが true のときだけ安定した redirect URI を使う。
            'authorization_response_iss_parameter_supported' => true,
            // 動的クライアント登録（RFC 7591）。公開クライアントのみ受け付ける。
            'registration_endpoint' => $oauthBase . '/register',
            // client_id に HTTPS のメタデータ文書 URL を使える（CIMD）。
            'client_id_metadata_document_supported' => true,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            // クライアント認証は PKCE のみ（公開クライアント）。client_secret は発行しない。
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => McpOAuthScopes::ALL,
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function json(array $payload): JsonResponse
    {
        $response = new JsonResponse($payload, 200, [], false);
        $response->headers->set('Content-Type', 'application/json; charset=utf-8');
        // 公開メタデータ。ブラウザベースのクライアント（MCP Inspector 等）が取得できるようにする。
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->setPublic();
        $response->setMaxAge(300);

        return $response;
    }

    private function baseUrl(): string
    {
        return $this->shopContextService->getBaseUrl();
    }

    private function isMcpEnabled(): bool
    {
        return $this->mcpAvailability === null || $this->mcpAvailability->isEnabled();
    }

    /**
     * MCP の公開を停止しているときの応答（404）。メタデータも広告しない。
     */
    private function disabledResponse(): JsonResponse
    {
        $response = new JsonResponse(
            ['error' => 'mcp_disabled', 'message' => 'MCP is disabled for this store.'],
            404,
            [],
            false
        );
        $response->headers->set('Content-Type', 'application/json; charset=utf-8');
        $response->headers->addCacheControlDirective('no-store', true);

        return $response;
    }
}
