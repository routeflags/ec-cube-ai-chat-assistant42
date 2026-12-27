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

namespace Plugin\AiChatAssistant42\Tests\Unit\Controller;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Eccube\Repository\OrderRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\FilterCollection;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Controller\McpHttpController;
use Plugin\AiChatAssistant42\Controller\McpOAuthMetadataController;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\McpAuditRepository;
use Plugin\AiChatAssistant42\Repository\McpOAuthRepository;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\McpAccessPolicy;
use Plugin\AiChatAssistant42\Service\McpAvailability;
use Plugin\AiChatAssistant42\Service\McpHttpService;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\McpOAuthService;
use Plugin\AiChatAssistant42\Service\McpPkce;
use Plugin\AiChatAssistant42\Service\OrderPlacementService;
use Plugin\AiChatAssistant42\Service\ProductToolExecutor;
use Plugin\AiChatAssistant42\Service\RateLimitExceededException;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Plugin\AiChatAssistant42\Service\ShopContextService;
use Psr\Log\Test\TestLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/mcp` の認証と scope 適用。
 *
 * MCP の認可仕様は「401 の WWW-Authenticate から保護リソースメタデータを
 * 見つけられること」を前提にしている。ここではクライアントが実際に辿る
 * `resource_metadata` の URL と、静的トークン / OAuth アクセストークンの
 * どちらでも通ることを固定する（OAuth フロー全体は
 * McpAuthorizeValidatorTest / McpOAuthAuthorizeControllerTest 側）。
 *
 * トークン行は McpOAuthServiceTest と同じく SQLite（DBAL）で作る。
 */
class McpHttpControllerTest extends TestCase
{
    private const BASE_URL = 'https://shop.example.com';
    private const MCP_URL = self::BASE_URL . '/mcp';
    private const ACCESS_TOKEN = 'test-access-token-0123456789';
    private const CLIENT_ID = 'https://chatgpt.com/oauth/client.json';
    private const REDIRECT_URI = 'https://chatgpt.com/connector_platform_oauth_redirect';

    /** McpOAuthServiceTest と同じ最小スキーマ（DoctrineMigrations の実定義に合わせる） */
    private const DDL = <<<'SQL'
CREATE TABLE plg_ai_chat_assistant_mcp_oauth (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code_hash VARCHAR(64) NULL,
  code_expires_at VARCHAR(19) NULL,
  code_used_at VARCHAR(19) NULL,
  access_hash VARCHAR(64) NULL,
  access_expires_at VARCHAR(19) NULL,
  refresh_hash VARCHAR(64) NULL,
  refresh_expires_at VARCHAR(19) NULL,
  client_id VARCHAR(255) NOT NULL,
  redirect_uri VARCHAR(255) NOT NULL,
  code_challenge VARCHAR(128) NULL,
  code_challenge_method VARCHAR(8) NULL,
  scopes VARCHAR(255) NOT NULL,
  customer_id INTEGER NULL,
  resource VARCHAR(255) NOT NULL,
  revoked_at VARCHAR(19) NULL,
  created_at VARCHAR(19) NOT NULL
)
SQL;

    private Connection $connection;
    private McpOAuthService $oauthService;
    private DateTimeImmutable $now;

    /** post() が組み立てた注文リポジトリ（注文ツールの実行有無を検証するため保持する） */
    private OrderRepository $orderRepository;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $this->connection->executeStatement(self::DDL);

        $this->now = new DateTimeImmutable('2026-09-10 10:00:00');
        $this->oauthService = new McpOAuthService(
            new McpOAuthRepository($this->connection),
            fn (): DateTimeImmutable => $this->now
        );

        // 注文ツールは会員 ID を受け取ってから OrderRepository を引く。
        // 実物の executor 経由で呼ばれるので、会員 ID が HTTP 層から
        // 実行層まで届いているかをクエリ条件で確かめられる。
        $this->orderRepository = $this->createMock(OrderRepository::class);
        $this->orderRepository->method('findBy')->willReturn([]);
        $this->orderRepository->method('findOneBy')->willReturn(null);
    }

    /**
     * 認可コードを発行・交換して、実際に使えるアクセストークンを得る。
     */
    private function issueAccessToken(
        string $scopes = McpOAuthScopes::CATALOG_READ,
        string $resource = self::MCP_URL,
        ?int $customerId = 42,
    ): string {
        $verifier = str_repeat('a', 43);
        $code = $this->oauthService->issueCode(
            self::CLIENT_ID,
            self::REDIRECT_URI,
            $scopes,
            McpPkce::challenge($verifier),
            McpPkce::METHOD,
            $resource,
            $customerId
        );

        return $this->oauthService->exchangeCode($code, $verifier, self::CLIENT_ID, self::REDIRECT_URI)['access_token'];
    }

    /**
     * 注文ツールが有効化する Doctrine フィルタを受け止める EntityManager。
     *
     * フィルタ名・条件の正本は EC-CUBE 側の設定なので、ここでは
     * 「isEnabled / enable / disable を呼べる」ことだけ用意する。
     */
    private function createEntityManagerWithFilters(): EntityManagerInterface
    {
        $filters = $this->createMock(FilterCollection::class);
        $filters->method('isEnabled')->willReturn(false);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getFilters')->willReturn($filters);

        return $entityManager;
    }

    /**
     * POST /mcp を実行し、応答と（属性を見るための）リクエストを返す。
     *
     * @param array<string, mixed> $payload
     * @param array<string, string> $server
     *
     * @return array{0: Response, 1: Request}
     */
    private function post(
        array $payload,
        array $server = [],
        ?string $staticToken = self::ACCESS_TOKEN,
        ?RateLimitService $rateLimit = null,
        ?\Plugin\AiChatAssistant42\Repository\McpAuditRepository $auditRepository = null,
        ?TestLogger $logger = null,
        ?string $allowedOrigins = '*',
        ?McpAvailability $mcpAvailability = null,
    ): array {
        $controller = $this->makeController(
            $staticToken,
            $rateLimit,
            $auditRepository,
            $allowedOrigins,
            $logger,
            null,
            $mcpAvailability
        );

        $request = Request::create(
            self::MCP_URL,
            'POST',
            [],
            [],
            [],
            $server + ['CONTENT_TYPE' => 'application/json'],
            (string) json_encode($payload)
        );

        return [$controller->handle($request), $request];
    }

    /**
     * テスト用のコントローラーを組み立てる。
     */
    private function makeController(
        ?string $staticToken = self::ACCESS_TOKEN,
        ?RateLimitService $rateLimit = null,
        ?McpAuditRepository $auditRepository = null,
        ?string $allowedOrigins = '*',
        ?TestLogger $logger = null,
        ?ProductToolExecutor $toolExecutor = null,
        ?McpAvailability $mcpAvailability = null,
    ): McpHttpController {
        // McpAccessPolicy は final なので、テスト用に本物を直接組み立てる。
        // 既定の $allowedOrigins='*' は「許可リストに * を明示した店舗」に相当する。
        $accessPolicy = new McpAccessPolicy(null, $staticToken, $allowedOrigins, $this->oauthService);

        $shopContext = $this->createMock(ShopContextService::class);
        $shopContext->method('getBaseUrl')->willReturn(self::BASE_URL);

        $productRepository = $this->createMock(ProductRepository::class);
        $productRepository->method('executeTool')->willReturn([['id' => 1]]);

        return new McpHttpController(
            $productRepository,
            new McpHttpService($productRepository, null, null, $toolExecutor ?? new ProductToolExecutor(
                $productRepository,
                $this->orderRepository,
                $this->createEntityManagerWithFilters()
            )),
            $rateLimit ?? $this->createMock(RateLimitService::class),
            $shopContext,
            $accessPolicy,
            $auditRepository,
            $logger,
            $mcpAvailability
        );
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function toolsCall(string $toolName, array $params = []): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/call',
            'params' => ['name' => $toolName, 'arguments' => $params],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(): array
    {
        return ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []];
    }

    private function expectedChallenge(): string
    {
        return sprintf(
            'Bearer realm="mcp", resource_metadata="%s%s"',
            self::BASE_URL,
            McpOAuthMetadataController::PROTECTED_RESOURCE_PATH_MCP
        );
    }

    private function invalidTokenChallenge(): string
    {
        return sprintf(
            'Bearer realm="mcp", error="invalid_token", resource_metadata="%s%s"',
            self::BASE_URL,
            McpOAuthMetadataController::PROTECTED_RESOURCE_PATH_MCP
        );
    }

    // ------------------------------------------------------------------
    //  Discovery (well-known)
    // ------------------------------------------------------------------

    /**
     * Discovery のレート制限は IP 固定。未検証の X-MCP-Token を毎回変えても
     * 同じバケットを共有する（#35）。
     */
    public function testWellKnownRateLimitKeyIsIpOnlyEvenWhenTokensChange(): void
    {
        $rateLimit = $this->createMock(RateLimitService::class);
        $calls = [];
        $rateLimit->expects(self::exactly(3))
            ->method('enforce')
            ->willReturnCallback(static function (string $key, string $bucket) use (&$calls): void {
                $calls[] = [$key, $bucket];
            });

        $controller = $this->makeController(self::ACCESS_TOKEN, $rateLimit);

        foreach (['token-a', 'token-b', 'token-c'] as $token) {
            $request = Request::create(
                self::BASE_URL . '/.well-known/mcp.json',
                'GET',
                [],
                [],
                [],
                [
                    'REMOTE_ADDR' => '203.0.113.7',
                    'HTTP_X_MCP_TOKEN' => $token,
                    'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
                ]
            );

            $response = $controller->wellKnown($request);
            self::assertSame(200, $response->getStatusCode());
        }

        self::assertSame([
            ['ip.203.0.113.7', 'well_known'],
            ['ip.203.0.113.7', 'well_known'],
            ['ip.203.0.113.7', 'well_known'],
        ], $calls, 'トークンを変えても同じ IP なら同じバケット');
    }

    /**
     * Discovery は IP が違えば別バケット。IP がキーに使われていることの対照。
     */
    public function testWellKnownRateLimitKeyUsesClientIp(): void
    {
        $rateLimit = $this->createMock(RateLimitService::class);
        $rateLimit->expects(self::once())->method('enforce')->with('ip.198.51.100.7', 'well_known');

        $controller = $this->makeController(null, $rateLimit);
        $request = Request::create(
            self::BASE_URL . '/.well-known/mcp.json',
            'GET',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '198.51.100.7']
        );

        $controller->wellKnown($request);
    }

    // ------------------------------------------------------------------
    //  Host ヘッダに依存しないベース URL（#33）
    // ------------------------------------------------------------------

    public function testUnauthorizedChallengeUsesBaseUrlNotForgedHost(): void
    {
        $controller = $this->makeController();
        $request = Request::create(
            'https://evil.example/mcp',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer nope'],
            (string) json_encode($this->initialize())
        );

        $response = $controller->handle($request);

        $this->assertSame(401, $response->getStatusCode());
        $challenge = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringContainsString(
            self::BASE_URL . McpOAuthMetadataController::PROTECTED_RESOURCE_PATH_MCP,
            $challenge
        );
        $this->assertStringNotContainsString('evil.example', $challenge);
    }

    public function testWellKnownUsesBaseUrlNotForgedHost(): void
    {
        $controller = $this->makeController();
        $request = Request::create(
            'https://evil.example/.well-known/mcp.json',
            'GET',
            [],
            [],
            [],
            ['REMOTE_ADDR' => '203.0.113.11']
        );

        $response = $controller->wellKnown($request);
        $body = json_decode((string) $response->getContent(), true);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(self::BASE_URL . '/mcp', $body['transport']['url']);
        $this->assertStringNotContainsString('evil.example', (string) $response->getContent());
    }

    // ------------------------------------------------------------------
    //  静的トークン（従来動作）
    // ------------------------------------------------------------------

    public function testUnauthorizedResponsePointsAtProtectedResourceMetadata(): void
    {
        [$response] = $this->post($this->initialize());

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame($this->expectedChallenge(), $response->headers->get('WWW-Authenticate'));
    }

    public function testAuthorizedResponseHasNoChallenge(): void
    {
        [$response] = $this->post($this->initialize(), ['HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($response->headers->get('WWW-Authenticate'));
    }

    public function testStaticTokenIsNotLimitedByScope(): void
    {
        // 静的トークンで認証された場合、OAuth の scope は課さない（管理用トークンの意味を変えない）
        [$response] = $this->post($this->toolsCall('search_products'), ['HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN]);

        $this->assertSame(200, $response->getStatusCode());
    }

    // --------------------------------------------------------------
    //  CORS preflight（OPTIONS）
    // --------------------------------------------------------------

    public function testOptionsPreflightIncludesCorsHeaders(): void
    {
        // ブラウザの preflight は Access-Control-Allow-Origin を要求する。
        // 受け取った origin を付け忘れると OPTIONS が失敗する（e2e の T-05/T-06/T-07 で検出）。
        $request = Request::create(
            self::MCP_URL,
            'OPTIONS',
            [],
            [],
            [],
            ['HTTP_ORIGIN' => 'https://evil.com']
        );

        $response = $this->makeController()->handle($request);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('Origin', $response->headers->get('Vary'));
        $this->assertStringContainsString('POST', (string) $response->headers->get('Access-Control-Allow-Methods'));
        $this->assertStringContainsString('Content-Type', (string) $response->headers->get('Access-Control-Allow-Headers'));
        $this->assertSame('86400', $response->headers->get('Access-Control-Max-Age'));
    }

    public function testRateLimitResponseKeepsCorsHeaders(): void
    {
        // 429 でも CORS ヘッダを外さない（ブラウザは ACAO が無いと中身を読めない）
        $rateLimit = $this->createMock(RateLimitService::class);
        $rateLimit->method('enforce')->willThrowException(new RateLimitExceededException(120, 60));

        [$response] = $this->post(
            $this->initialize(),
            ['HTTP_ORIGIN' => 'https://evil.com', 'HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN],
            self::ACCESS_TOKEN,
            $rateLimit
        );

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('Origin', $response->headers->get('Vary'));
        $this->assertSame('60', $response->headers->get('Retry-After'));
    }

    // --------------------------------------------------------------
    //  Content-Type（ChatGPT は application/octet-stream で送る）
    // --------------------------------------------------------------

    public function testAcceptsOctetStreamContentTypeFromChatGptClient(): void
    {
        // OpenAI（ChatGPT）の MCP クライアントは JSON-RPC を
        // `application/octet-stream` で送ってくる。ここで 415 にすると
        // ChatGPT のカスタム MCP コネクタが tools/list を取得できない。
        [$response] = $this->post(
            $this->initialize(),
            ['CONTENT_TYPE' => 'application/octet-stream', 'HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN]
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testAcceptsJsonContentTypeWithCharset(): void
    {
        [$response] = $this->post(
            $this->initialize(),
            ['CONTENT_TYPE' => 'application/json; charset=utf-8', 'HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN]
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testRejectsTextPlainContentTypeWith415(): void
    {
        [$response] = $this->post(
            $this->initialize(),
            ['CONTENT_TYPE' => 'text/plain', 'HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN]
        );

        $this->assertSame(415, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertSame(-32700, $body['error']['code']);
        $this->assertStringContainsString('Content-Type must be application/json', $body['error']['message']);
    }

    // ------------------------------------------------------------------
    //  OAuth アクセストークン
    // ------------------------------------------------------------------

    public function testOAuthAccessTokenIsAcceptedForInitialize(): void
    {
        [$response] = $this->post($this->initialize(), ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken()]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertNull($response->headers->get('WWW-Authenticate'));
    }

    public function testOAuthAccessTokenWithRequiredScopeCanCallTool(): void
    {
        [$response] = $this->post(
            $this->toolsCall('search_products', ['keyword' => 'シャツ']),
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken()]
        );

        $this->assertSame(200, $response->getStatusCode());
        $this->assertArrayNotHasKey('error', json_decode((string) $response->getContent(), true));
    }

    public function testOAuthAccessTokenWithoutRequiredScopeIsForbidden(): void
    {
        $token = $this->issueAccessToken(McpOAuthScopes::ORDERS_READ);

        [$response] = $this->post($this->toolsCall('search_products'), ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        $this->assertSame(403, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertStringContainsString(McpOAuthScopes::CATALOG_READ, $body['error']['message']);
        $challenge = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('error="insufficient_scope"', $challenge);
        $this->assertStringContainsString('scope="' . McpOAuthScopes::CATALOG_READ . '"', $challenge);
    }

    public function testOAuthAccessTokenIsAcceptedWithoutStaticTokenConfigured(): void
    {
        [$response] = $this->post(
            $this->initialize(),
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken()],
            null
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testOAuthCustomerIdIsExposedAsRequestAttribute(): void
    {
        [, $request] = $this->post(
            $this->initialize(),
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken()]
        );

        $this->assertSame(42, $request->attributes->get(McpHttpController::ATTR_OAUTH_CUSTOMER_ID));
    }

    public function testOAuthAccessTokenIsRateLimitedPerCustomer(): void
    {
        $rateLimit = $this->createMock(RateLimitService::class);
        $calls = [];
        $rateLimit->expects(self::exactly(2))
            ->method('enforce')
            ->willReturnCallback(static function (string $key, string $bucket) use (&$calls): void {
                $calls[] = [$key, $bucket];
            });

        [$response] = $this->post(
            $this->initialize(),
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken()],
            self::ACCESS_TOKEN,
            $rateLimit
        );

        $this->assertSame(200, $response->getStatusCode());
        // 1 回目は認証の成否に関係なく通る IP 単位の試行制限、2 回目は会員単位の本制限
        $this->assertSame(['mcp_request', 'default'], array_column($calls, 1));
        $this->assertStringStartsWith('ip.', $calls[0][0]);
        $this->assertSame(['cust.42', 'default'], $calls[1]);
    }

    // ------------------------------------------------------------------
    //  認証失敗の試行制限・監査（#31）
    // ------------------------------------------------------------------

    public function testIpAttemptLimitAppliesEvenWhenAuthenticated(): void
    {
        $rateLimit = $this->createMock(RateLimitService::class);
        $calls = [];
        $rateLimit->method('enforce')
            ->willReturnCallback(static function (string $key, string $bucket) use (&$calls): void {
                $calls[] = [$key, $bucket];
            });

        $controller = $this->makeController(self::ACCESS_TOKEN, $rateLimit);
        $request = Request::create(
            self::MCP_URL,
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'REMOTE_ADDR' => '203.0.113.7',
                'HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN,
            ],
            (string) json_encode($this->initialize())
        );

        self::assertSame(200, $controller->handle($request)->getStatusCode());
        self::assertSame(['ip.203.0.113.7', 'mcp_request'], $calls[0], '認証成功でも IP 単位の試行制限を通る');
    }

    public function testInvalidTokenIsLimitedPerIpAndBecome429(): void
    {
        $rateLimit = new RateLimitService(new \Symfony\Component\Cache\Adapter\ArrayAdapter());
        $controller = $this->makeController(self::ACCESS_TOKEN, $rateLimit);

        $send = static function () use ($controller): Response {
            $request = Request::create(
                self::MCP_URL,
                'POST',
                [],
                [],
                [],
                [
                    'CONTENT_TYPE' => 'application/json',
                    'REMOTE_ADDR' => '203.0.113.7',
                    'HTTP_AUTHORIZATION' => 'Bearer invalid-token-value',
                ],
                (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
            );

            return $controller->handle($request);
        };

        // mcp_auth_fail の上限は 30（15 分）。30 回までは 401
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(401, $send()->getStatusCode(), ($i + 1) . ' 回目は 401');
        }

        // 31 回目で 429（既存のレート制限応答と同じ形式）
        $limited = $send();
        self::assertSame(429, $limited->getStatusCode());
        self::assertSame((string) RateLimitService::LIMITS['mcp_auth_fail'], $limited->headers->get('X-RateLimit-Limit'));
        $body = json_decode((string) $limited->getContent(), true);
        self::assertSame(-32000, $body['error']['code']);
    }

    public function testAuthFailureIsAuditedWithoutTokenValue(): void
    {
        $audit = $this->createMock(\Plugin\AiChatAssistant42\Repository\McpAuditRepository::class);
        $recorded = [];
        $audit->expects(self::once())
            ->method('record')
            ->willReturnCallback(static function (...$args) use (&$recorded): bool {
                $recorded = $args;

                return true;
            });

        $secret = 'Bearer super-secret-invalid-token-0123456789';
        [$response] = $this->post(
            $this->initialize(),
            ['HTTP_AUTHORIZATION' => $secret, 'REMOTE_ADDR' => '203.0.113.9'],
            self::ACCESS_TOKEN,
            null,
            $audit
        );

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame('mcp.auth', $recorded[0]);
        $this->assertSame('error', $recorded[1]);
        $this->assertSame('invalid_token', $recorded[2]);
        $this->assertNull($recorded[3]);
        // IP はハッシュ、トークンの値（先頭・末尾も）は含めない
        $this->assertSame(hash('sha256', '203.0.113.9'), $recorded[4]);
        $flattened = implode('|', array_map(static fn ($v) => (string) json_encode($v), $recorded));
        $this->assertStringNotContainsString('super-secret-invalid-token', $flattened);
        $this->assertStringNotContainsString('Bearer', $flattened);
    }

    public function testMissingTokenIsAlsoAudited(): void
    {
        $audit = $this->createMock(\Plugin\AiChatAssistant42\Repository\McpAuditRepository::class);
        $audit->expects(self::once())
            ->method('record')
            ->with('mcp.auth', 'error', 'missing_token', null, $this->isType('string'))
            ->willReturn(true);

        [$response] = $this->post($this->initialize(), [], self::ACCESS_TOKEN, null, $audit);

        $this->assertSame(401, $response->getStatusCode());
    }

    public function testUnauthorizedMessageDoesNotRevealTokenLengthOrReason(): void
    {
        [$shortToken] = $this->post(
            $this->initialize(),
            ['HTTP_X_MCP_TOKEN' => 'abc']
        );
        [$longToken] = $this->post(
            $this->initialize(),
            ['HTTP_X_MCP_TOKEN' => str_repeat('z', 200)]
        );

        $shortBody = json_decode((string) $shortToken->getContent(), true);
        $longBody = json_decode((string) $longToken->getContent(), true);

        $this->assertSame(401, $shortToken->getStatusCode());
        $this->assertSame(401, $longToken->getStatusCode());
        $this->assertSame($shortBody['error']['message'], $longBody['error']['message']);
        $this->assertStringNotContainsString('abc', $shortBody['error']['message']);
        $this->assertStringNotContainsString('length', strtolower($shortBody['error']['message']));
    }

    public function testStaticTokenDoesNotSetCustomerAttribute(): void
    {
        [, $request] = $this->post($this->initialize(), ['HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN]);

        $this->assertFalse($request->attributes->has(McpHttpController::ATTR_OAUTH_CUSTOMER_ID));
    }

    // ------------------------------------------------------------------
    //  注文ツール（会員 ID が無ければ実行しない）
    // ------------------------------------------------------------------

    public function testStaticTokenCannotRunOrderTool(): void
    {
        // 静的トークンで認証した場合、会員を特定できないので注文は 1 件も読まない
        $this->orderRepository->expects(self::never())->method('findBy');
        $this->orderRepository->expects(self::never())->method('findOneBy');

        [$response] = $this->post(
            $this->toolsCall('get_order_history'),
            ['HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN]
        );

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertTrue($body['result']['isError'], '会員不明の注文ツールはエラー結果で返す');
        $payload = json_decode($body['result']['content'][0]['text'], true);
        $this->assertStringContainsString('OAuth', $payload['error'], 'OAuth でのログインを促す');
    }

    public function testOAuthTokenReachesOrderToolWithItsCustomerId(): void
    {
        $this->orderRepository->expects(self::once())
            ->method('findBy')
            ->with(['Customer' => 42], ['order_date' => 'DESC'], 5)
            ->willReturn([]);

        [$response] = $this->post(
            $this->toolsCall('get_order_history', ['limit' => 5]),
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken(McpOAuthScopes::ORDERS_READ)]
        );

        $this->assertSame(200, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertArrayNotHasKey('isError', $body['result']);
        $this->assertSame([], json_decode($body['result']['content'][0]['text'], true));
    }

    public function testOrderToolRequiresOrdersReadScope(): void
    {
        // catalog.read だけのトークンでは注文ツールに届かない（scope の割り当てを HTTP 層で固定）
        $this->orderRepository->expects(self::never())->method('findBy');

        [$response] = $this->post(
            $this->toolsCall('get_order_history'),
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken(McpOAuthScopes::CATALOG_READ)]
        );

        $this->assertSame(403, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertStringContainsString(McpOAuthScopes::ORDERS_READ, $body['error']['message']);
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public function provideOrderWriteToolCalls(): iterable
    {
        yield 'prepare_order' => ['prepare_order', ['items' => [['product_class_id' => 1, 'quantity' => 1]]]];
        yield 'place_order' => ['place_order', ['token' => 'token-value']];
    }

    /**
     * orders.read だけのトークンでは書き込み系 2 ツールに届かない。
     *
     * scope の割り当て（McpToolScopeMap）と HTTP 層の拒否を固定する。
     *
     * @dataProvider provideOrderWriteToolCalls
     *
     * @param array<string, mixed> $args
     */
    public function testOrderWriteToolsRequireOrdersWriteScope(string $tool, array $args): void
    {
        [$response] = $this->post(
            $this->toolsCall($tool, $args),
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken(McpOAuthScopes::ORDERS_READ)]
        );

        $this->assertSame(403, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true);
        $this->assertStringContainsString(McpOAuthScopes::ORDERS_WRITE, $body['error']['message']);
        $challenge = (string) $response->headers->get('WWW-Authenticate');
        $this->assertStringContainsString('error="insufficient_scope"', $challenge);
        $this->assertStringContainsString('scope="' . McpOAuthScopes::ORDERS_WRITE . '"', $challenge);
    }

    /**
     * ゲートウェイが付けるヘッダで注文の経路が `mcp_gateway` になる。
     */
    public function testGatewayClientHeaderMarksOrderChannelAsGateway(): void
    {
        $placement = $this->createMock(OrderPlacementService::class);
        $placement->expects(self::once())
            ->method('place')
            ->with(42, ['token' => 'token-value'], OrderDraft::CHANNEL_MCP_GATEWAY)
            ->willReturn(['placed' => true]);

        $controller = $this->makeController(
            self::ACCESS_TOKEN,
            null,
            null,
            '*',
            null,
            new ProductToolExecutor($this->createMock(ProductRepository::class), null, null, null, $placement)
        );

        $request = Request::create(
            self::MCP_URL,
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken(McpOAuthScopes::ORDERS_WRITE),
                'HTTP_X_EC_CUBE_CLIENT' => 'gateway',
            ],
            (string) json_encode($this->toolsCall('place_order', ['token' => 'token-value']))
        );

        $response = $controller->handle($request);

        self::assertSame(200, $response->getStatusCode());
    }

    /**
     * ヘッダが無い（または未知の値）なら直接接続として記録する。
     */
    public function testMissingClientHeaderMarksOrderChannelAsDirect(): void
    {
        $placement = $this->createMock(OrderPlacementService::class);
        $placement->expects(self::once())
            ->method('place')
            ->with(42, ['token' => 'token-value'], OrderDraft::CHANNEL_MCP_DIRECT)
            ->willReturn(['placed' => true]);

        $controller = $this->makeController(
            self::ACCESS_TOKEN,
            null,
            null,
            '*',
            null,
            new ProductToolExecutor($this->createMock(ProductRepository::class), null, null, null, $placement)
        );

        $request = Request::create(
            self::MCP_URL,
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer ' . $this->issueAccessToken(McpOAuthScopes::ORDERS_WRITE),
                'HTTP_X_EC_CUBE_CLIENT' => 'something-else',
            ],
            (string) json_encode($this->toolsCall('place_order', ['token' => 'token-value']))
        );

        $response = $controller->handle($request);

        self::assertSame(200, $response->getStatusCode());
    }

    // ------------------------------------------------------------------
    //  MCP の公開停止（mcp_enabled = 0）
    // ------------------------------------------------------------------

    /**
     * テスト用の MCP 公開設定。
     */
    private function mcpAvailability(bool $enabled, bool $termsAcknowledged = false): McpAvailability
    {
        $config = (new Config())
            ->setMcpEnabled($enabled ? 1 : 0)
            ->setMcpTermsAcknowledged($termsAcknowledged ? 1 : 0);
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return new McpAvailability($repository);
    }

    public function testDisabledMcpReturns404ForDiscoveryAndMcp(): void
    {
        $availability = $this->mcpAvailability(false);

        $controller = $this->makeController(
            self::ACCESS_TOKEN,
            null,
            null,
            '*',
            null,
            null,
            $availability
        );

        foreach (['initialize' => $this->initialize(), 'tools/list' => ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']] as $payload) {
            $request = Request::create(
                self::MCP_URL,
                'POST',
                [],
                [],
                [],
                ['CONTENT_TYPE' => 'application/json', 'HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN],
                (string) json_encode($payload)
            );
            $response = $controller->handle($request);
            self::assertSame(404, $response->getStatusCode());
            self::assertSame('mcp_disabled', json_decode((string) $response->getContent(), true)['error']);
        }

        $discovery = $controller->wellKnown(Request::create(self::BASE_URL . '/.well-known/mcp.json', 'GET'));
        self::assertSame(404, $discovery->getStatusCode());
        self::assertSame('mcp_disabled', json_decode((string) $discovery->getContent(), true)['error']);
    }

    public function testDisabledMcpRejectsOptionsAs404(): void
    {
        $availability = $this->mcpAvailability(false);
        $controller = $this->makeController(self::ACCESS_TOKEN, null, null, '*', null, null, $availability);

        $response = $controller->handle(Request::create(self::MCP_URL, 'OPTIONS'));

        self::assertSame(404, $response->getStatusCode());
    }

    // ------------------------------------------------------------------
    //  拒否（401）
    // ------------------------------------------------------------------

    public function testTokenBoundToAnotherShopIsRejected(): void
    {
        $token = $this->issueAccessToken(McpOAuthScopes::CATALOG_READ, 'https://other-shop.example/mcp');

        [$response] = $this->post($this->initialize(), ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame($this->invalidTokenChallenge(), $response->headers->get('WWW-Authenticate'));
    }

    public function testTokenBoundWithTrailingSlashIsAccepted(): void
    {
        $token = $this->issueAccessToken(McpOAuthScopes::CATALOG_READ, self::MCP_URL . '/');

        [$response] = $this->post($this->initialize(), ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        $this->assertSame(200, $response->getStatusCode(), '末尾スラッシュの差だけは許容する');
    }

    public function testExpiredAccessTokenIsRejected(): void
    {
        $token = $this->issueAccessToken();
        $this->now = $this->now->modify('+' . (McpOAuthService::ACCESS_TTL_SECONDS + 1) . ' seconds');

        [$response] = $this->post($this->initialize(), ['HTTP_AUTHORIZATION' => 'Bearer ' . $token]);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame($this->invalidTokenChallenge(), $response->headers->get('WWW-Authenticate'));
    }

    public function testUnknownBearerIsRejectedWithInvalidToken(): void
    {
        [$response] = $this->post($this->initialize(), ['HTTP_AUTHORIZATION' => 'Bearer not-a-real-token']);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame($this->invalidTokenChallenge(), $response->headers->get('WWW-Authenticate'));
    }

    // ------------------------------------------------------------------
    //  常に認証必須（#23）
    // ------------------------------------------------------------------

    /**
     * 接続トークンが未設定でも /mcp は公開されない（fail-closed）。
     */
    public function testEndpointRequiresAuthenticationWhenNoTokenIsConfigured(): void
    {
        [$response] = $this->post($this->initialize(), [], null);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame($this->expectedChallenge(), $response->headers->get('WWW-Authenticate'));
    }

    /**
     * すべての JSON-RPC メソッド（initialize / notifications/* を含む）で認証必須。
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public function provideJsonRpcMethods(): array
    {
        return [
            'initialize' => [['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]],
            'notifications/initialized' => [['jsonrpc' => '2.0', 'method' => 'notifications/initialized']],
            'tools/list' => [['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']],
            'tools/call' => [['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'search_products', 'arguments' => []]]],
            'unknown method' => [['jsonrpc' => '2.0', 'id' => 4, 'method' => 'no/such']],
            'ping' => [['jsonrpc' => '2.0', 'id' => 5, 'method' => 'ping']],
        ];
    }

    /**
     * @dataProvider provideJsonRpcMethods
     *
     * @param array<string, mixed> $payload
     */
    public function testEveryJsonRpcMethodRequiresAuthentication(array $payload): void
    {
        [$response] = $this->post($payload, [], null);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame($this->expectedChallenge(), $response->headers->get('WWW-Authenticate'));
    }

    /**
     * Discovery と OPTIONS（CORS preflight）は認証なしで応答する。
     */
    public function testDiscoveryAndPreflightRemainPublic(): void
    {
        $controller = $this->makeController(null, null, null, null);

        $discovery = $controller->wellKnown(Request::create(self::BASE_URL . '/.well-known/mcp.json', 'GET'));
        $this->assertSame(200, $discovery->getStatusCode());

        $preflight = $controller->handle(Request::create(self::MCP_URL, 'OPTIONS'));
        $this->assertSame(204, $preflight->getStatusCode());
        $this->assertNull($preflight->headers->get('WWW-Authenticate'));
    }

    // ------------------------------------------------------------------
    //  CORS 既定（#23）: 未設定なら Access-Control-Allow-Origin を返さない
    // ------------------------------------------------------------------

    public function testCorsHeaderIsOmittedWhenAllowedOriginsAreNotConfigured(): void
    {
        $controller = $this->makeController(self::ACCESS_TOKEN, null, null, null);

        $options = Request::create(
            self::MCP_URL,
            'OPTIONS',
            [],
            [],
            [],
            ['HTTP_ORIGIN' => 'https://shop.example.com']
        );
        $response = $controller->handle($options);

        $this->assertSame(204, $response->getStatusCode());
        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'), '未設定では ACAO を返さない');
        $this->assertSame('Origin', $response->headers->get('Vary'));

        $postRequest = Request::create(
            self::MCP_URL,
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_ORIGIN' => 'https://shop.example.com',
                'HTTP_X_MCP_TOKEN' => self::ACCESS_TOKEN,
            ],
            (string) json_encode($this->initialize())
        );
        $postResponse = $controller->handle($postRequest);
        $this->assertSame(200, $postResponse->getStatusCode());
        $this->assertNull($postResponse->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('Origin', $postResponse->headers->get('Vary'));
    }

    public function testCorsHeaderIsReturnedForConfiguredAllowedOriginOnly(): void
    {
        $controller = $this->makeController(self::ACCESS_TOKEN, null, null, 'https://shop.example.com');

        $allowed = $controller->handle(Request::create(
            self::MCP_URL,
            'OPTIONS',
            [],
            [],
            [],
            ['HTTP_ORIGIN' => 'https://shop.example.com']
        ));
        $this->assertSame('https://shop.example.com', $allowed->headers->get('Access-Control-Allow-Origin'));

        $denied = $controller->handle(Request::create(
            self::MCP_URL,
            'OPTIONS',
            [],
            [],
            [],
            ['HTTP_ORIGIN' => 'https://evil.example']
        ));
        $this->assertNull($denied->headers->get('Access-Control-Allow-Origin'));
    }

    // ------------------------------------------------------------------
    //  認証失敗の warning ログ（#23）
    // ------------------------------------------------------------------

    /**
     * 認証失敗は warning ログに理由コードと IP ハッシュだけを残す。
     * トークン値・Authorization ヘッダ・ボディは含めない。
     */
    public function testAuthFailureIsLoggedAsWarningWithoutTokenValue(): void
    {
        $logger = new TestLogger();
        $secret = 'super-secret-invalid-token-0123456789';
        [$response] = $this->post(
            $this->initialize(),
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $secret, 'REMOTE_ADDR' => '203.0.113.9'],
            self::ACCESS_TOKEN,
            null,
            null,
            $logger
        );

        $this->assertSame(401, $response->getStatusCode());
        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => $record['level'] === 'warning'
        ));
        $this->assertCount(1, $warnings);
        $this->assertSame('MCP authentication failed', $warnings[0]['message']);
        $this->assertSame('invalid_token', $warnings[0]['context']['reason']);
        $this->assertSame(hash('sha256', '203.0.113.9'), $warnings[0]['context']['ip_hash']);
        $flattened = (string) json_encode($warnings[0]['context']);
        $this->assertStringNotContainsString($secret, $flattened);
        $this->assertStringNotContainsString('Bearer', $flattened);
        $this->assertArrayNotHasKey('message', $warnings[0]['context'], 'リクエストボディは記録しない');
    }

    public function testMissingTokenIsLoggedWithReason(): void
    {
        $logger = new TestLogger();
        [$response] = $this->post($this->initialize(), ['REMOTE_ADDR' => '203.0.113.10'], null, null, null, $logger);

        $this->assertSame(401, $response->getStatusCode());
        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $record): bool => $record['level'] === 'warning'
        ));
        $this->assertCount(1, $warnings);
        $this->assertSame('missing_token', $warnings[0]['context']['reason']);
        $this->assertSame(hash('sha256', '203.0.113.10'), $warnings[0]['context']['ip_hash']);
    }
}
