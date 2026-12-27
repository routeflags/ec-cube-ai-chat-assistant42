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
use Doctrine\DBAL\DriverManager;
use Eccube\Entity\Customer;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Controller\McpOAuthAuthorizeController;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\McpAuditRepository;
use Plugin\AiChatAssistant42\Repository\McpOAuthClientRepository;
use Plugin\AiChatAssistant42\Repository\McpOAuthRepository;
use Plugin\AiChatAssistant42\Service\McpAuthorizeValidator;
use Plugin\AiChatAssistant42\Service\McpAvailability;
use Plugin\AiChatAssistant42\Service\McpOAuthClientRegistry;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\McpOAuthService;
use Plugin\AiChatAssistant42\Service\McpPkce;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Plugin\AiChatAssistant42\Service\ShopContextService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 認可エンドポイントの分岐（どの場合にどこへ返すか）を固定する。
 *
 * カーネルが要る部分（セッションへの flash 保存が login.twig に拾われるか、
 * Twig の描画結果、本物の CSRF トークン検証）は**検証していない**。
 * ここでは、コントローラが判断した結果のステータス・リダイレクト先・
 * 描画に渡した変数だけを見る。実カーネルでの確認は
 * Documents/MCP_OAUTH_DESIGN.md 11.3 のチェックリストで行う。
 */
class McpOAuthAuthorizeControllerTest extends TestCase
{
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

    private const CLIENT_ID = 'https://chatgpt.com/oauth/client.json';
    private const REDIRECT_URI = 'https://chatgpt.com/connector_platform_oauth_redirect';
    private const RESOURCE = 'https://shop.example.com/mcp';
    private const IP = '203.0.113.5';

    private McpOAuthService $oauthService;

    protected function setUp(): void
    {
        $connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $connection->executeStatement(self::DDL);

        $now = new DateTimeImmutable('2026-09-10 10:00:00');
        $this->oauthService = new McpOAuthService(
            new McpOAuthRepository($connection),
            fn (): DateTimeImmutable => $now
        );
    }

    private function controller(
        bool $loggedIn,
        ?RateLimitService $rateLimit = null,
        ?McpAuditRepository $audit = null,
        ?McpAuthorizeValidator $validator = null,
        ?McpAvailability $mcpAvailability = null,
    ): HarnessAuthorizeController {
        $shopContext = $this->createMock(ShopContextService::class);
        $shopContext->method('getShopName')->willReturn('テストストア');
        $shopContext->method('buildAbsolutePath')->willReturn(self::RESOURCE);
        $shopContext->method('getBaseUrl')->willReturn('https://shop.example.com');

        return new HarnessAuthorizeController(
            $this->oauthService,
            $validator ?? new McpAuthorizeValidator(new McpOAuthClientRegistry()),
            $shopContext,
            $rateLimit ?? new RateLimitService(new ArrayAdapter()),
            $loggedIn ? (new Customer()) : null,
            $audit,
            $mcpAvailability,
        );
    }

    /**
     * テスト用の MCP 公開設定（McpHttpControllerTest と同じ組み立て方）。
     */
    private function mcpAvailability(bool $enabled): McpAvailability
    {
        $config = (new Config())->setMcpEnabled($enabled ? 1 : 0);
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return new McpAvailability($repository);
    }

    private function verifier(): string
    {
        return str_repeat('a', 43);
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function params(array $overrides = []): array
    {
        return array_merge([
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT_URI,
            'code_challenge' => McpPkce::challenge($this->verifier()),
            'code_challenge_method' => McpPkce::METHOD,
            'scope' => McpOAuthScopes::ORDERS_READ,
            'state' => 'state-abc',
            'resource' => self::RESOURCE,
        ], $overrides);
    }

    private function getRequest(array $params): Request
    {
        return Request::create('/ai-chat-assistant/oauth/authorize', 'GET', $params, [], [], [
            'REMOTE_ADDR' => self::IP,
        ]);
    }

    private function postRequest(array $params): Request
    {
        return Request::create('/ai-chat-assistant/oauth/authorize', 'POST', $params + ['_token' => 'token'], [], [], [
            'REMOTE_ADDR' => self::IP,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function queryOf(Response $response): array
    {
        $this->assertInstanceOf(RedirectResponse::class, $response);
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * 同意画面・エラー画面・429 にクリックジャッキング対策のヘッダが付く（#37）。
     */
    private function assertClickjackingHeaders(Response $response): void
    {
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame("frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
    }

    public function testConsentScreenSendsClickjackingHeaders(): void
    {
        $response = $this->controller(true)->authorize($this->getRequest($this->params()));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertClickjackingHeaders($response);
    }

    public function testErrorPageSendsClickjackingHeaders(): void
    {
        $response = $this->controller(true)->authorize($this->getRequest($this->params([
            'redirect_uri' => 'https://evil.example.com/callback',
        ])));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertClickjackingHeaders($response);
    }

    public function testRateLimitPageSendsClickjackingHeaders(): void
    {
        $rateLimit = new RateLimitService(new ArrayAdapter());
        for ($i = 0; $i < 60; $i++) {
            $rateLimit->enforce(self::IP, 'authorize');
        }

        $response = $this->controller(true, $rateLimit)->authorize($this->getRequest($this->params()));

        $this->assertSame(429, $response->getStatusCode());
        $this->assertClickjackingHeaders($response);
    }

    public function testConsentPostResponsesSendClickjackingHeaders(): void
    {
        $controller = $this->controller(true);
        $approve = $controller->consent($this->postRequest($this->params(['decision' => 'approve'])));
        $this->assertClickjackingHeaders($approve);

        $error = $this->controller(true)->consent($this->postRequest($this->params([
            'redirect_uri' => 'https://evil.example.com/callback',
            'decision' => 'approve',
        ])));
        $this->assertSame(400, $error->getStatusCode());
        $this->assertClickjackingHeaders($error);
    }

    public function testConsentPageShowsShopClientAndScopes(): void
    {
        $controller = $this->controller(true);

        $response = $controller->authorize($this->getRequest($this->params()));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('@AiChatAssistant42/default/oauth_authorize.twig', $controller->renderedView());

        $parameters = $controller->renderedParameters();
        $this->assertSame('テストストア', $parameters['shop_name']);
        $this->assertSame('ChatGPT', $parameters['authorize']->getClientName());
        $this->assertSame('注文履歴の参照', $parameters['scopes'][0]['label']);
        $this->assertSame(self::CLIENT_ID, $parameters['params']['client_id']);
        $this->assertSame('state-abc', $parameters['params']['state']);
    }

    /**
     * 同意画面に出す接続先 origin と確認済み判定（#29）。
     *
     * 組み込みの既定クライアント（ChatGPT）は確認済みで、「未確認のアプリ」の
     * 警告は出さない。要求 scope に orders.write が無ければ注文確定の注意も
     * 出さない。
     */
    public function testConsentScreenShowsOriginAndBuiltInClientIsVerified(): void
    {
        $controller = $this->controller(true);

        $response = $controller->authorize($this->getRequest($this->params()));
        $this->assertSame(200, $response->getStatusCode());

        $authorize = $controller->renderedParameters()['authorize'];
        $this->assertTrue($authorize->isClientVerified());
        $this->assertSame('https://chatgpt.com', $authorize->getRedirectOrigin());
        $this->assertSame(self::REDIRECT_URI, $authorize->getRedirectUri());
        $this->assertFalse($authorize->isOrderWriteRequested());
        $this->assertNull($authorize->getClientRegisteredAt());
        $this->assertNull($authorize->getClientRegisteredIpHash());
    }

    /**
     * DCR で登録されたクライアントは「未確認のアプリ」扱いで、登録元情報と
     * orders.write の注意を同意画面の変数に載せる（#29）。
     */
    public function testConsentScreenFlagsRegisteredClientAsUnverified(): void
    {
        $clientId = 'mcp_0123456789abcdef0123456789abcdef';
        $redirectUri = 'https://client.example.com/callback';
        $hash = str_repeat('c', 64);
        $repository = $this->createMock(McpOAuthClientRepository::class);
        $repository->method('find')->willReturn([
            'client_name' => 'ChatGPT',
            'redirect_uris' => [$redirectUri],
            'registered_at' => '2026-12-22 10:00:00',
            'registered_ip_hash' => $hash,
        ]);
        $validator = new McpAuthorizeValidator(new McpOAuthClientRegistry(null, $repository));
        $controller = $this->controller(true, null, null, $validator);

        $response = $controller->authorize($this->getRequest($this->params([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => McpOAuthScopes::ORDERS_READ . ' ' . McpOAuthScopes::ORDERS_WRITE,
        ])));
        $this->assertSame(200, $response->getStatusCode());

        $authorize = $controller->renderedParameters()['authorize'];
        $this->assertFalse($authorize->isClientVerified());
        $this->assertSame('https://client.example.com', $authorize->getRedirectOrigin());
        $this->assertSame('2026-12-22 10:00:00', $authorize->getClientRegisteredAt());
        $this->assertSame($hash, $authorize->getClientRegisteredIpHash());
        $this->assertTrue($authorize->isOrderWriteRequested());
    }

    public function testUnauthenticatedGetRedirectsToLoginWithReturnUrl(): void
    {
        $controller = $this->controller(false);

        $response = $controller->authorize($this->getRequest($this->params()));

        // 戻り先は EC-CUBE の flash 'eccube.login.target.path' に入る値
        $this->assertSame('mypage_login', $controller->redirectedRoute());
        $this->assertSame(302, $response->getStatusCode());

        $returnUrl = (string) $controller->loginTargetPath();
        $this->assertStringStartsWith('/mcp_oauth_authorize?', $returnUrl);
        parse_str((string) parse_url($returnUrl, PHP_URL_QUERY), $query);
        $this->assertSame(self::CLIENT_ID, $query['client_id']);
        $this->assertSame(self::REDIRECT_URI, $query['redirect_uri']);
        $this->assertSame('state-abc', $query['state']);
        $this->assertSame(self::RESOURCE, $query['resource']);
    }

    public function testInvalidRequestWithoutTrustedRedirectUriShowsErrorPage(): void
    {
        $controller = $this->controller(true);

        $response = $controller->authorize($this->getRequest($this->params([
            'redirect_uri' => 'https://evil.example.com/callback',
        ])));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('@AiChatAssistant42/default/oauth_error.twig', $controller->renderedView());
    }

    public function testRedirectableErrorGoesBackToClientWithState(): void
    {
        $controller = $this->controller(true);

        $response = $controller->authorize($this->getRequest($this->params(['response_type' => 'token'])));

        $query = $this->queryOf($response);
        $this->assertSame('unsupported_response_type', $query['error']);
        $this->assertSame('state-abc', $query['state']);
        $this->assertStringStartsWith(self::REDIRECT_URI, (string) $response->headers->get('Location'));
    }

    public function testApproveIssuesAnExchangeableCode(): void
    {
        $controller = $this->controller(true);

        $response = $controller->consent($this->postRequest($this->params(['decision' => 'approve'])));

        $query = $this->queryOf($response);
        $this->assertSame('state-abc', $query['state']);
        $this->assertArrayHasKey('code', $query);
        // RFC 9207: どの認可サーバーに返ってきたかをクライアントが検証できる
        $this->assertSame('https://shop.example.com', $query['iss']);

        // 発行されたコードが /token と噛み合っていること（サービス層まで通す）
        $tokens = $this->oauthService->exchangeCode(
            $query['code'],
            $this->verifier(),
            self::CLIENT_ID,
            self::REDIRECT_URI,
            self::RESOURCE
        );
        $this->assertSame(McpOAuthScopes::ORDERS_READ, $tokens['scope']);
    }

    public function testApproveBindsTheLoggedInCustomer(): void
    {
        $controller = $this->controller(true);

        $response = $controller->consent($this->postRequest($this->params(['decision' => 'approve'])));
        $query = $this->queryOf($response);

        $tokens = $this->oauthService->exchangeCode(
            $query['code'],
            $this->verifier(),
            self::CLIENT_ID,
            self::REDIRECT_URI,
            self::RESOURCE
        );

        $authenticated = $this->oauthService->authenticate($tokens['access_token']);
        $this->assertNotNull($authenticated);
        $this->assertSame((int) (new Customer())->getId(), $authenticated['customer_id']);
    }

    public function testDenyRedirectsWithAccessDeniedAndIssuesNoCode(): void
    {
        $controller = $this->controller(true);

        $response = $controller->consent($this->postRequest($this->params(['decision' => 'deny'])));

        $query = $this->queryOf($response);
        $this->assertSame('access_denied', $query['error']);
        $this->assertSame('state-abc', $query['state']);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame('https://shop.example.com', $query['iss']);
    }

    public function testConsentRevalidatesTamperedParameters(): void
    {
        $controller = $this->controller(true);

        // hidden の scope を書き換えて送られた場合（未知の scope）
        $response = $controller->consent($this->postRequest($this->params([
            'decision' => 'approve',
            'scope' => 'orders.admin',
        ])));

        $query = $this->queryOf($response);
        $this->assertSame('invalid_scope', $query['error']);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame('https://shop.example.com', $query['iss']);
    }

    public function testConsentAfterSessionLossRestartsLogin(): void
    {
        $controller = $this->controller(false);

        $response = $controller->consent($this->postRequest($this->params(['decision' => 'approve'])));

        $this->assertSame('mypage_login', $controller->redirectedRoute());
        $this->assertSame(302, $response->getStatusCode());
        $this->assertStringStartsWith('/mcp_oauth_authorize?', (string) $controller->loginTargetPath());
    }

    public function testRateLimitRejectsTheAuthorizeScreen(): void
    {
        $rateLimit = new RateLimitService(new ArrayAdapter());
        for ($i = 0; $i < 60; $i++) {
            $rateLimit->enforce(self::IP, 'authorize');
        }

        $controller = $this->controller(true, $rateLimit);

        $response = $controller->authorize($this->getRequest($this->params()));

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('temporarily_unavailable', $controller->renderedParameters()['error'] ?? null);
    }

    public function testApproveAndDenyAreAudited(): void
    {
        $approve = $this->createMock(McpAuditRepository::class);
        $approve->expects($this->once())
            ->method('record')
            ->with('oauth.authorize.approve', 'ok', null, null, $this->isType('string'))
            ->willReturn(true);
        $this->controller(true, null, $approve)
            ->consent($this->postRequest($this->params(['decision' => 'approve'])));

        $deny = $this->createMock(McpAuditRepository::class);
        $deny->expects($this->once())
            ->method('record')
            ->with('oauth.authorize.deny', 'ok', null, null, $this->isType('string'))
            ->willReturn(true);
        $this->controller(true, null, $deny)
            ->consent($this->postRequest($this->params(['decision' => 'deny'])));
    }

    public function testRejectedConsentIsAuditedWithTheErrorCode(): void
    {
        $audit = $this->createMock(McpAuditRepository::class);
        $audit->expects($this->once())
            ->method('record')
            ->with('oauth.authorize', 'error', 'invalid_scope')
            ->willReturn(true);

        $this->controller(true, null, $audit)->consent($this->postRequest($this->params([
            'decision' => 'approve',
            'scope' => 'orders.admin',
        ])));
    }

    /**
     * MCP を停止している店舗では認可画面も同意の送信も 404 のエラー画面。
     *
     * ログイン誘導や同意画面を出す前に止める（停止中の店舗を認可フローに
     * 入れない）。エラー画面であることと防御ヘッダを確かめる。
     */
    public function testDisabledMcpShows404ErrorPageOnAuthorize(): void
    {
        $controller = $this->controller(true, null, null, null, $this->mcpAvailability(false));

        $response = $controller->authorize($this->getRequest($this->params()));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('@AiChatAssistant42/default/oauth_error.twig', $controller->renderedView());
        $this->assertSame('mcp_disabled', $controller->renderedParameters()['error']);
        $this->assertClickjackingHeaders($response);
    }

    /**
     * ログインしていない場合でも、停止中はログイン誘導ではなく 404 を返す。
     */
    public function testDisabledMcpDoesNotRedirectGuestToLogin(): void
    {
        $controller = $this->controller(false, null, null, null, $this->mcpAvailability(false));

        $response = $controller->authorize($this->getRequest($this->params()));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertNull($controller->redirectedRoute());
        $this->assertSame('mcp_disabled', $controller->renderedParameters()['error']);
    }

    /**
     * 同意の送信（POST）も停止中は 404。コードは発行されない。
     */
    public function testDisabledMcpShows404ErrorPageOnConsent(): void
    {
        $controller = $this->controller(true, null, null, null, $this->mcpAvailability(false));

        $response = $controller->consent($this->postRequest($this->params(['decision' => 'approve'])));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('@AiChatAssistant42/default/oauth_error.twig', $controller->renderedView());
        $this->assertSame('mcp_disabled', $controller->renderedParameters()['error']);
        $this->assertNull($controller->redirectedRoute(), '認可コードを返すリダイレクトはしない');
        $this->assertClickjackingHeaders($response);
    }
}

/**
 * カーネル依存の部分（Twig 描画・セッション・ログイン判定）だけを差し替えるテストダブル。
 *
 * 本物の AbstractController の振る舞い（flash の描画、CSRF 検証、ログインセッション）は
 * ここでは再現していない。判断結果（遷移先・ステータス・描画変数）の確認に限る。
 */
class HarnessAuthorizeController extends McpOAuthAuthorizeController
{
    /** @var array<int, array{view: string, parameters: array<string, mixed>}> */
    private array $rendered = [];
    private ?string $loginTargetPath = null;
    private ?string $redirectedRoute = null;

    public function __construct(
        McpOAuthService $oauthService,
        McpAuthorizeValidator $validator,
        ShopContextService $shopContextService,
        RateLimitService $rateLimitService,
        private ?Customer $customer,
        ?McpAuditRepository $auditRepository = null,
        ?McpAvailability $mcpAvailability = null,
    ) {
        parent::__construct(
            $oauthService,
            $validator,
            $shopContextService,
            $rateLimitService,
            $auditRepository,
            $mcpAvailability
        );
    }

    protected function render($view, array $parameters = [], $response = null): Response
    {
        $this->rendered[] = ['view' => (string) $view, 'parameters' => $parameters];

        return $response ?? new Response('', 200);
    }

    protected function redirectToRoute($route, $parameters = [], $status = 302): RedirectResponse
    {
        $this->redirectedRoute = (string) $route;

        return new RedirectResponse('/' . ltrim((string) $route, '/'), (int) $status);
    }

    public function setLoginTargetPath($targetPath, $namespace = null)
    {
        $this->loginTargetPath = (string) $targetPath;
    }

    protected function getUser()
    {
        return $this->customer;
    }

    protected function isTokenValid(): bool
    {
        return true;
    }

    public function renderedView(): ?string
    {
        return $this->rendered[0]['view'] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function renderedParameters(): array
    {
        return $this->rendered[0]['parameters'] ?? [];
    }

    public function loginTargetPath(): ?string
    {
        return $this->loginTargetPath;
    }

    public function redirectedRoute(): ?string
    {
        return $this->redirectedRoute;
    }
}
