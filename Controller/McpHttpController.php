<?php

declare(strict_types=1);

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

namespace Plugin\AiChatAssistant42\Controller;

use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Repository\McpAuditRepository;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\McpAccessPolicy;
use Plugin\AiChatAssistant42\Service\McpAuthenticationResult;
use Plugin\AiChatAssistant42\Service\McpAvailability;
use Plugin\AiChatAssistant42\Service\McpHttpService;
use Plugin\AiChatAssistant42\Service\McpToolScopeMap;
use Plugin\AiChatAssistant42\Service\RateLimitExceededException;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Plugin\AiChatAssistant42\Service\ShopContextService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Web MCP HTTP コントローラー。
 *
 * Streamable HTTP (POST /mcp) と Discovery (GET /.well-known/mcp.json) を提供する。
 * CORS は Controller 直付与方式で付与し、EventListener 新設はしない。
 * RateLimit は CacheInterface (cache.app) で mcp.ratelimit.{ip}.{tool}.{minute} キー管理（PSR-6 合法、IP は ":" "." "/" を "_" にサニタイズ）。
 *
 * `/mcp` は接続トークンが未設定でも常に認証必須（#23）。認証できない呼び出しは
 * 401 にし、監査（mcp.auth）と warning ログに理由コードと IP ハッシュだけを残す。
 * OPTIONS（CORS preflight）と Discovery は認証なしで応答する。
 */
class McpHttpController
{
    /**
     * OAuth のアクセストークンで認証した場合に、会員 ID を後続処理へ渡す属性名。
     *
     * 注文系ツールはこの属性を参照して「誰の注文か」を決める。静的トークン・
     * 無認証ではこの属性が入らないため、ツールは実行されずログイン要求のエラーになる。
     * 会員 ID をクライアント入力（ツール引数）からは受け取らない。
     */
    public const ATTR_OAUTH_CUSTOMER_ID = 'mcp_oauth_customer_id';

    /**
     * 呼び出し元ゲートウェイが付けるヘッダ（値 `gateway`）。
     *
     * ゲートウェイ（ChatGPT プラグイン）から店舗の `/mcp` を呼ぶときだけ
     * `X-Ec-Cube-Client: gateway` を付ける。注文の経路（`mcp_gateway` /
     * `mcp_direct`）の判定に使う分析用の値で、認可の条件ではない。
     * 既存の `/mcp` クライアントは何も付けなければ従来どおり直接接続として記録される。
     */
    public const CLIENT_HEADER = 'X-Ec-Cube-Client';

    /** ゲートウェイを表す `X-Ec-Cube-Client` の値。 */
    public const CLIENT_HEADER_GATEWAY = 'gateway';

    /** JSON-RPC の scope 不足エラーコード */
    private const ERROR_INSUFFICIENT_SCOPE = -32003;

    public function __construct(
        private ProductRepository $productRepository,
        private McpHttpService $mcpHttpService,
        private RateLimitService $rateLimitService,
        private ?ShopContextService $shopContextService = null,
        private ?McpAccessPolicy $accessPolicy = null,
        private ?McpAuditRepository $auditRepository = null,
        private ?LoggerInterface $logger = null,
        private ?McpAvailability $mcpAvailability = null,
    ) {
    }

    /**
     * GET /.well-known/mcp.json — Discovery カタログ。
     *
     * ツール一覧の正本は ProductToolDefinition（11 ツール）。
     */
    public function wellKnown(Request $request): JsonResponse
    {
        if (!$this->isMcpEnabled()) {
            return $this->disabledResponse();
        }

        // trusted_proxies が正しく設定されている前提で getClientIp() は X-Forwarded-For を信頼する。
        // 未設定時は全ユーザが同一バケット (127.0.0.1) を共有し誤爆するため framework.yaml で設定すること。
        $ip = $request->getClientIp() ?? 'unknown';
        try {
            // Discovery は認証を行わない入口。未検証のトークンをキーにすると、値を
            // 毎回変えるだけでバケットを使い分けられるため、IP に固定する（#35）。
            $this->rateLimitService->enforce($this->ipRateLimitKey($ip), 'well_known');
        } catch (RateLimitExceededException $e) {
            return $this->wellKnownRateLimitResponse($e, $this->corsOrigin($request));
        }

        $baseUrl = $this->resolveBaseUrl();
        // DRY: ツールマッピングは McpHttpService::buildWellKnownPayload() に集約
        $data = $this->mcpHttpService->buildWellKnownPayload($baseUrl);

        $response = new JsonResponse($data, 200, [], false);
        $response->headers->set('Content-Type', 'application/json; charset=utf-8');
        $this->addCorsHeaders($response, $this->corsOrigin($request));
        // WebMCP discovery: RFC 8288 link to the MCP endpoint
        $response->headers->set('Link', '</mcp>; rel="mcp"');
        // Cache-Control は setPublic()/setMaxAge() で付与し private との不整合を避ける
        $response->setPublic();
        $response->setMaxAge(300);

        return $response;
    }

    /**
     * POST /mcp / GET /mcp / OPTIONS /mcp — JSON-RPC ハンドラ。
     *
     * 認証は静的トークン（管理画面の値）または OAuth のアクセストークンで常に必須（#23）。
     * 接続トークンが未設定でも未認証の呼び出しは 401 にする（公開モードは無い）。
     * OAuth トークンだけに scope を適用し、不足は 403 で返す。
     *
     * GET は Phase1 では 405 を明示（SSE は Phase3 延期）。
     * OPTIONS は 204 で Allow-Methods/Headers を返す。
     */
    public function handle(Request $request): Response
    {
        if (!$this->isMcpEnabled()) {
            return $this->disabledResponse();
        }

        // CORS preflight
        if ($request->getMethod() === 'OPTIONS') {
            return $this->optionsResponse($this->corsOrigin($request));
        }

        // Phase1: GET /mcp は 405 で明示（SSE は Phase3 延期）
        if ($request->getMethod() === 'GET') {
            $response = new JsonResponse(['error' => 'Method Not Allowed. Use POST /mcp'], 405);
            $response->headers->set('Allow', 'POST, OPTIONS');
            $this->addCorsHeaders($response, $this->corsOrigin($request));
            $response->headers->set('Content-Type', 'application/json; charset=utf-8');

            return $response;
        }

        // POST 以外は 405（念のため）
        if ($request->getMethod() !== 'POST') {
            $response = new JsonResponse(['error' => 'Method Not Allowed'], 405);
            $response->headers->set('Allow', 'POST, OPTIONS');
            $this->addCorsHeaders($response, $this->corsOrigin($request));

            return $response;
        }

        $origin = $this->corsOrigin($request);

        // Content-Type 415: JSON-RPC を載せられない型は拒否する。
        // 許可する型は acceptsJsonRpcContentType() を参照。
        $contentType = (string) $request->headers->get('Content-Type', '');
        if (!$this->acceptsJsonRpcContentType($contentType)) {
            $error = $this->mcpHttpService->writeErrorResponse(
                null,
                -32700,
                sprintf('Parse error: Content-Type must be application/json (got %s)', substr($contentType, 0, 60))
            );
            $resp = $this->jsonResponseWithCors($error, 415, $origin);
            $resp->headers->set('Content-Type', 'application/json; charset=utf-8');

            return $resp;
        }

        $content = $request->getContent();

        if ($content === '') {
            $error = $this->mcpHttpService->writeErrorResponse(null, -32700, 'Parse error: empty body');
            return $this->jsonResponseWithCors($error, 200, $origin);
        }

        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            $error = $this->mcpHttpService->writeErrorResponse(null, -32700, 'Parse error: ' . $e->getMessage());
            return $this->jsonResponseWithCors($error, 200, $origin);
        }

        // batch リクエスト（配列）は未対応 → -32600
        // json_decode('{}', true) は [] を返すため array_is_list だけでは空オブジェクトを batch と誤判定する。
        // 元の JSON テキストが "[" で始まる場合のみ batch とみなす。
        if (str_starts_with(ltrim($content), '[') && is_array($data) && array_is_list($data)) {
            $error = $this->mcpHttpService->writeErrorResponse(null, -32600, 'Invalid Request: batch not supported');
            return $this->jsonResponseWithCors($error, 200, $origin);
        }

        if (!is_array($data)) {
            $error = $this->mcpHttpService->writeErrorResponse(null, -32700, 'Parse error: invalid JSON');
            return $this->jsonResponseWithCors($error, 200, $origin);
        }

        $method = $data['method'] ?? null;
        $id = $data['id'] ?? null;

        // 軽量 jsonrpc:"2.0" 検証 — 存在し 2.0 以外なら -32600
        if (array_key_exists('jsonrpc', $data) && $data['jsonrpc'] !== '2.0') {
            $error = $this->mcpHttpService->writeErrorResponse($id, -32600, 'Invalid Request: jsonrpc must be "2.0"');
            return $this->jsonResponseWithCors($error, 200, $origin);
        }

        $ip = $request->getClientIp() ?? 'unknown';

        // IP 単位の試行制限（認証の成否に関係なく数える）。
        // 未検証のトークンをキーにすると、値を毎回変えるだけで回避できるため IP に固定する。
        try {
            $this->rateLimitService->enforce($this->ipRateLimitKey($ip), 'mcp_request');
        } catch (RateLimitExceededException $e) {
            return $this->rateLimitResponse($id, $e, $origin);
        }

        // 認証: 管理画面の静的トークン、または OAuth のアクセストークン。
        // 接続トークンが未設定でも常に必須（公開モードは無い。#23）。
        $authentication = $this->authenticate($request);
        if (!$authentication->isAllowed()) {
            return $this->unauthorizedResponseFor($id, $origin, $authentication, $ip);
        }

        // OAuth トークンに紐づいた会員 ID は、注文系ツールが後段で参照する。
        // 静的トークン・無認証では null（＝ 誰の注文かを決められない）。
        $customerId = $authentication->customerId();
        if ($customerId !== null) {
            $request->attributes->set(self::ATTR_OAUTH_CUSTOMER_ID, $customerId);
        }

        // tools/call のツール名は scope 判定とレート制限の双方で使う
        $calledTool = $method === 'tools/call' && isset($data['params']['name']) && is_string($data['params']['name'])
            ? $data['params']['name']
            : null;

        // scope は JSON-RPC メソッド単位で決まる（McpToolScopeMap が唯一の正本）。
        // 静的トークンと公開モードは管理用途なので制限しない。
        $requiredScope = McpToolScopeMap::forMethod(is_string($method) ? $method : '', $calledTool);
        if (!$authentication->satisfies($requiredScope)) {
            return $this->forbiddenResponse($id, $origin, (string) $requiredScope);
        }

        // notifications/initialized は通知（id 無し）→ 204 で応答不要
        if ($method === 'notifications/initialized') {
            $response = new Response('', 204);
            $this->addCorsHeaders($response, $origin);

            return $response;
        }

        // レート制限 — toolName で分岐（get_stock は 60、他は 120）
        $toolName = $calledTool ?? 'default';

        try {
            $this->rateLimitService->enforce($this->rateLimitKey($request, $ip, $customerId), $toolName);
        } catch (RateLimitExceededException $e) {
            return $this->rateLimitResponse($id, $e, $origin);
        }

        try {
            $result = match ($method) {
                'initialize' => $this->mcpHttpService->handleInitialize(
                    $id,
                    isset($data['params']['protocolVersion']) && is_string($data['params']['protocolVersion'])
                        ? $data['params']['protocolVersion']
                        : null
                ),
                'tools/list' => $this->mcpHttpService->handleToolsList($id),
                'tools/call' => $this->mcpHttpService->handleToolsCall(
                    $data,
                    $id,
                    $ip,
                    $customerId,
                    $this->orderChannel($request)
                ),
                null => $this->mcpHttpService->writeErrorResponse($id, -32600, 'Invalid Request: method is required'),
                default => $this->mcpHttpService->writeErrorResponse($id, -32601, "Method not found: {$method}"),
            };
        } catch (\Throwable $e) {
            $result = $this->mcpHttpService->writeErrorResponse($id, -32603, 'Internal error: ' . $e->getMessage());
        }

        return $this->jsonResponseWithCors($result, 200, $origin);
    }

    /**
     * MCP を公開しているか（設定未注入時は有効として扱う）。
     */
    private function isMcpEnabled(): bool
    {
        return $this->mcpAvailability === null || $this->mcpAvailability->isEnabled();
    }

    /**
     * MCP の公開を停止しているときの応答（404）。
     *
     * Discovery でも停止中を明示できるよう、機械向けのコードと文言を返す。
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

    /**
     * 注文の経路を `X-Ec-Cube-Client` ヘッダから決める。
     *
     * `gateway` のときだけ `mcp_gateway`、それ以外（未指定・未知の値）は
     * `mcp_direct`。認可の判定ではないため、ヘッダの有無で拒否はしない。
     */
    private function orderChannel(Request $request): string
    {
        $client = strtolower(trim((string) $request->headers->get(self::CLIENT_HEADER, '')));

        return $client === self::CLIENT_HEADER_GATEWAY
            ? OrderDraft::CHANNEL_MCP_GATEWAY
            : OrderDraft::CHANNEL_MCP_DIRECT;
    }

    private function jsonResponseWithCors(array $data, int $status, ?string $origin = null): JsonResponse
    {
        $response = new JsonResponse($data, $status, [], false);
        $this->addCorsHeaders($response, $origin);
        $response->headers->set('Content-Type', 'application/json; charset=utf-8');
        // POST /mcp の tools/call は no-store
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);
        $response->headers->addCacheControlDirective('must-revalidate', true);

        return $response;
    }

    private function rateLimitResponse(mixed $id, RateLimitExceededException $e, ?string $origin = null): JsonResponse
    {
        $body = [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => -32000,
                'message' => 'Rate limit exceeded. Retry after 60 seconds.',
            ],
        ];
        $response = new JsonResponse($body, 429, [], false);
        $response->headers->set('Retry-After', (string) $e->getRetryAfterSeconds());
        $response->headers->set('X-RateLimit-Limit', (string) $e->getLimit());
        $response->headers->set('X-RateLimit-Remaining', '0');
        $this->addCorsHeaders($response, $origin);
        $response->headers->set('Content-Type', 'application/json; charset=utf-8');
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);

        return $response;
    }

    private function wellKnownRateLimitResponse(RateLimitExceededException $e, ?string $origin = null): JsonResponse
    {
        // Discovery (GET /.well-known/mcp.json) は REST なので JSON-RPC ラップせず REST 形式で返す
        $response = new JsonResponse(['error' => 'Too Many Requests'], 429, [], false);
        $response->headers->set('Retry-After', (string) $e->getRetryAfterSeconds());
        $response->headers->set('X-RateLimit-Limit', (string) $e->getLimit());
        $response->headers->set('X-RateLimit-Remaining', '0');
        $this->addCorsHeaders($response, $origin);
        $response->headers->set('Content-Type', 'application/json; charset=utf-8');
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store', true);

        return $response;
    }

    private function optionsResponse(?string $origin = null): Response
    {
        $response = new Response('', 204);
        $this->addCorsHeaders($response, $origin);
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization, X-MCP-Token, Accept');
        $response->headers->set('Access-Control-Max-Age', '86400');

        return $response;
    }

    private function addCorsHeaders(Response $response, ?string $origin = null): void
    {
        if ($origin !== null) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
        }
        $response->headers->set('Vary', 'Origin');
        // Do not set Allow-Credentials with wildcard
        // WebMCP tools permission: top-level documents may register tools; cross-origin iframes need allow="tools"
        $response->headers->set('Permissions-Policy', 'tools=self');
    }

    /**
     * POST /mcp の本文を JSON-RPC として受け取れる Content-Type か。
     *
     * MCP の仕様は `application/json` だが、OpenAI（ChatGPT）の MCP クライアントは
     * `application/octet-stream` で JSON-RPC を送ってくる（ChatGPT の
     * カスタム MCP コネクタで POST /mcp が 415 になり、tools/list を取れない実測がある）。
     * `text/plain` など JSON-RPC を載せる意図のない型は 415 のままにする。
     */
    private function acceptsJsonRpcContentType(string $contentType): bool
    {
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        // ヘッダが無い場合は従来どおり本文の JSON 検証に任せる
        if ($mediaType === '') {
            return true;
        }

        if (str_starts_with($mediaType, 'application/json') || str_ends_with($mediaType, '+json')) {
            return true;
        }

        // ChatGPT / OpenAI の MCP クライアント
        return $mediaType === 'application/octet-stream' || $mediaType === 'text/octet-stream';
    }

    /**
     * リクエストの呼び出し元を識別する。
     *
     * ポリシー未接続時も公開にせず不許可にする（fail-closed。#23）。
     */
    private function authenticate(Request $request): McpAuthenticationResult
    {
        if ($this->accessPolicy === null) {
            return McpAuthenticationResult::denied(false);
        }

        return $this->accessPolicy->authenticate(
            $request->headers->get('Authorization'),
            $request->headers->get('X-MCP-Token'),
            // 正本は ShopContextService::getBaseUrl()（401 の resource_metadata と同じ値）
            $this->resolveBaseUrl() . '/mcp'
        );
    }

    /**
     * IP に固定したレート制限キー（認証を行わない入口用）。
     */
    private function ipRateLimitKey(string $clientIp): string
    {
        return $this->accessPolicy === null ? $clientIp : $this->accessPolicy->ipRateLimitKey($clientIp);
    }

    /**
     * レート制限のキー。OAuth で会員が確定できれば会員単位、
     * トークン提示時はトークン単位、未提示時は IP 単位。
     */
    private function rateLimitKey(Request $request, string $clientIp, ?int $customerId = null): string
    {
        if ($this->accessPolicy === null) {
            return $clientIp;
        }

        return $this->accessPolicy->rateLimitKey(
            $clientIp,
            $request->headers->get('Authorization'),
            $request->headers->get('X-MCP-Token'),
            $customerId
        );
    }

    /**
     * CORS の応答値を決める。
     *
     * 許可オリジンが未設定の場合は null（`Access-Control-Allow-Origin` を付けない。#23）。
     * ポリシー未接続時も付けない。
     */
    private function corsOrigin(Request $request): ?string
    {
        if ($this->accessPolicy === null) {
            return null;
        }

        return $this->accessPolicy->allowedOrigin($request->headers->get('Origin'));
    }

    /**
     * 認証失敗の応答。
     *
     * 認証失敗だけを数える IP 単位の制限（`mcp_auth_fail`）を通し、warning ログと
     * 監査ログに残す。
     * 上限超過は既存のレート制限応答（429）と同じ形式で返す。
     * 401 のメッセージはトークン長や誤り種別を含めない現行のものを維持する。
     */
    private function unauthorizedResponseFor(
        mixed $id,
        ?string $origin,
        McpAuthenticationResult $authentication,
        string $clientIp,
    ): JsonResponse {
        $invalidToken = $authentication->isTokenPresented();
        $reason = $invalidToken ? 'invalid_token' : 'missing_token';

        try {
            $this->rateLimitService->enforce($this->ipRateLimitKey($clientIp), 'mcp_auth_fail');
        } catch (RateLimitExceededException $e) {
            $this->reportAuthFailure('rate_limited', $clientIp);

            return $this->rateLimitResponse($id, $e, $origin);
        }

        $this->reportAuthFailure($reason, $clientIp);

        return $this->unauthorizedResponse($id, $origin, $invalidToken);
    }

    /**
     * 認証失敗を warning ログと監査の両方に残す。
     *
     * 記録するのは理由コード（missing_token / invalid_token / rate_limited）と
     * IP のハッシュだけ。トークン値・Authorization ヘッダ・リクエストボディは
     * 記録しない（#23）。
     */
    private function reportAuthFailure(string $reason, string $clientIp): void
    {
        $this->logAuthFailure($reason, $clientIp);
        $this->auditAuthFailure($reason, $clientIp);
    }

    /**
     * 認証失敗を warning ログに残す。ログの失敗は応答に影響させない。
     */
    private function logAuthFailure(string $reason, string $clientIp): void
    {
        if ($this->logger === null) {
            return;
        }

        try {
            $this->logger->warning('MCP authentication failed', [
                'reason' => $reason,
                'ip_hash' => hash('sha256', $clientIp),
            ]);
        } catch (\Throwable) {
            // ログの失敗で 401 / 429 の応答を変えない
        }
    }

    /**
     * 認証失敗を監査ログに残す。
     *
     * 記録するのはイベント名（mcp.auth）・結果・理由コード・IP のハッシュだけ。
     * トークンの値は先頭・末尾も含めて記録しない。記録失敗は応答に影響させない。
     */
    private function auditAuthFailure(string $reason, string $clientIp): void
    {
        if ($this->auditRepository === null) {
            return;
        }

        try {
            $this->auditRepository->record(
                'mcp.auth',
                'error',
                $reason,
                null,
                hash('sha256', $clientIp)
            );
        } catch (\Throwable) {
            // 監査の失敗で 401 / 429 の応答を変えない
        }
    }

    /**
     * アクセストークン未提示・不一致時の 401。
     *
     * WWW-Authenticate は MCP の認可仕様が期待する入口。
     * `resource_metadata`（RFC 9728 5.1）で保護リソースメタデータを指し、
     * クライアントが認可サーバーを見つけられるようにする。
     *
     * トークンが提示された上で無効（期限切れ・失効・未知・resource 不一致）なら
     * RFC 6750 3.1 の `error="invalid_token"` を付ける。未提示時は従来のチャレンジのまま。
     */
    private function unauthorizedResponse(
        mixed $id,
        ?string $origin,
        bool $invalidToken,
    ): JsonResponse {
        $message = $invalidToken
            ? 'Unauthorized: invalid or expired access token'
            : 'Unauthorized: MCP access token required';
        $error = $this->mcpHttpService->writeErrorResponse($id, -32001, $message);
        $response = $this->jsonResponseWithCors($error, 401, $origin);

        $resourceMetadata = $this->resolveBaseUrl() . McpOAuthMetadataController::PROTECTED_RESOURCE_PATH_MCP;
        $challenge = $invalidToken
            ? sprintf('Bearer realm="mcp", error="invalid_token", resource_metadata="%s"', $resourceMetadata)
            : sprintf('Bearer realm="mcp", resource_metadata="%s"', $resourceMetadata);
        $response->headers->set('WWW-Authenticate', $challenge);

        return $response;
    }

    /**
     * scope 不足の 403。
     *
     * 必要な scope は JSON-RPC のメッセージと WWW-Authenticate（RFC 6750 3.1 の
     * `insufficient_scope`）の両方に載せる。クライアントはこれを手がかりに
     * 追加の同意を取り直せる。
     */
    private function forbiddenResponse(
        mixed $id,
        ?string $origin,
        string $requiredScope,
    ): JsonResponse {
        $error = $this->mcpHttpService->writeErrorResponse(
            $id,
            self::ERROR_INSUFFICIENT_SCOPE,
            sprintf('Forbidden: %s scope is required for this tool', $requiredScope)
        );
        $response = $this->jsonResponseWithCors($error, 403, $origin);

        $resourceMetadata = $this->resolveBaseUrl() . McpOAuthMetadataController::PROTECTED_RESOURCE_PATH_MCP;
        $response->headers->set('WWW-Authenticate', sprintf(
            'Bearer realm="mcp", error="insufficient_scope", scope="%s", resource_metadata="%s"',
            $requiredScope,
            $resourceMetadata
        ));

        return $response;
    }

    /**
     * この店舗の絶対 URL のベース。
     *
     * 正本は ShopContextService::getBaseUrl()（明示設定 AI_CHAT_BASE_URL、または
     * Symfony の router context）。リクエストの Host ヘッダや X-Forwarded-Proto は
     * 直接読まない（偽の Host を OAuth メタデータや WWW-Authenticate に載せない。#33）。
     * TLS 終端プロキシの https 補正は framework.trusted_proxies / trusted_headers に委ねる。
     */
    private function resolveBaseUrl(): string
    {
        return $this->shopContextService?->getBaseUrl() ?? '';
    }
}
