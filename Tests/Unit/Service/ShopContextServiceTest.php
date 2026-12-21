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

namespace Plugin\AiChatAssistant42\Tests\Unit\Service;

use Eccube\Entity\BaseInfo;
use Eccube\Repository\BaseInfoRepository;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Service\ShopContextService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;

/**
 * 店舗オリジンの解決（#33）。
 *
 * OAuth のメタデータとリダイレクトは https で広告する必要がある一方、
 * リクエストの Host ヘッダを信じて URL を作ると、偽ホストが issuer / resource・
 * WWW-Authenticate・通知メールのリンクに載る。
 * 優先順位（明示設定 AI_CHAT_BASE_URL → router context → 空）と、
 * Host ヘッダを読まないことを固定する。
 */
class ShopContextServiceTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        $this->savedEnv = [
            '_ENV' => $_ENV[ShopContextService::BASE_URL_ENV] ?? null,
            '_SERVER' => $_SERVER[ShopContextService::BASE_URL_ENV] ?? null,
            'getenv' => getenv(ShopContextService::BASE_URL_ENV),
        ];
        unset($_ENV[ShopContextService::BASE_URL_ENV], $_SERVER[ShopContextService::BASE_URL_ENV]);
        putenv(ShopContextService::BASE_URL_ENV);
    }

    protected function tearDown(): void
    {
        unset($_ENV[ShopContextService::BASE_URL_ENV], $_SERVER[ShopContextService::BASE_URL_ENV]);
        if ($this->savedEnv['_ENV'] !== null) {
            $_ENV[ShopContextService::BASE_URL_ENV] = $this->savedEnv['_ENV'];
        }
        if ($this->savedEnv['_SERVER'] !== null) {
            $_SERVER[ShopContextService::BASE_URL_ENV] = $this->savedEnv['_SERVER'];
        }
        if ($this->savedEnv['getenv'] === false) {
            putenv(ShopContextService::BASE_URL_ENV);
        } else {
            putenv(ShopContextService::BASE_URL_ENV . '=' . $this->savedEnv['getenv']);
        }
        Request::setTrustedProxies([], -1);
        parent::tearDown();
    }

    private function service(
        RequestStack $requestStack,
        ?RequestContext $context = null,
        string $canonical = '',
        ?callable $generate = null,
    ): ShopContextService {
        $baseInfo = new BaseInfo();
        $baseInfo->setShopName('テストストア');

        $baseInfoRepository = $this->createMock(BaseInfoRepository::class);
        $baseInfoRepository->method('get')->willReturn($baseInfo);

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('getContext')->willReturn($context ?? new RequestContext());
        if ($generate !== null) {
            $urlGenerator->method('generate')->willReturnCallback($generate);
        }

        return new ShopContextService($baseInfoRepository, $requestStack, $urlGenerator, $canonical);
    }

    private function requestStack(string $uri, array $server = []): RequestStack
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create($uri, 'GET', [], [], [], $server));

        return $requestStack;
    }

    private function context(string $scheme, string $host, string $baseUrl = ''): RequestContext
    {
        return new RequestContext($baseUrl, 'GET', $host, $scheme);
    }

    // ------------------------------------------------------------------
    //  優先順位: 明示設定 → router context → 空
    // ------------------------------------------------------------------

    public function testCanonicalSettingWinsOverRequestHostAndRouterContext(): void
    {
        // 攻撃者が Host を差し替えたリクエスト（context も同じく偽ホストになった想定）
        $service = $this->service(
            $this->requestStack('https://evil.example/ai-chat-assistant'),
            $this->context('https', 'evil.example'),
            'https://shop.example.com'
        );

        $this->assertSame('https://shop.example.com', $service->getBaseUrl());
    }

    public function testCanonicalSettingFromEnvironmentIsUsed(): void
    {
        $_ENV[ShopContextService::BASE_URL_ENV] = 'https://canonical.example.com/';

        $service = $this->service(
            $this->requestStack('https://evil.example/'),
            $this->context('https', 'evil.example')
        );

        $this->assertSame('https://canonical.example.com', $service->getBaseUrl());
    }

    public function testInvalidCanonicalSettingIsIgnored(): void
    {
        // ftp や host なしの値は使わず、router context にフォールバックする
        $service = $this->service(
            new RequestStack(),
            $this->context('https', 'shop.example.com'),
            'ftp://shop.example.com'
        );

        $this->assertSame('https://shop.example.com', $service->getBaseUrl());
    }

    public function testForgedHostHeaderDoesNotBecomeBaseUrl(): void
    {
        // 偽の Host ヘッダを付けても、正規の router context のホストになる
        $service = $this->service(
            $this->requestStack('https://evil.example/ai-chat-assistant'),
            $this->context('https', 'shop.example.com')
        );

        $this->assertSame('https://shop.example.com', $service->getBaseUrl());
    }

    public function testRequestHostIsNeverUsedWhenContextHasNoHost(): void
    {
        // router context が空なら空を返す（リクエストの Host を echo しない）
        $service = $this->service(
            $this->requestStack('https://evil.example/ai-chat-assistant'),
            $this->context('https', '')
        );

        $this->assertSame('', $service->getBaseUrl());
    }

    public function testBaseUrlKeepsHttpsFromRouterContext(): void
    {
        $service = $this->service(new RequestStack(), $this->context('https', 'shop.example.com'));

        $this->assertSame('https://shop.example.com', $service->getBaseUrl());
    }

    public function testBaseUrlKeepsHttpFromRouterContext(): void
    {
        $service = $this->service(new RequestStack(), $this->context('http', 'shop.example.com'));

        $this->assertSame('http://shop.example.com', $service->getBaseUrl());
    }

    public function testBaseUrlIncludesSubdirectoryAndNonDefaultPort(): void
    {
        $service = $this->service(
            new RequestStack(),
            new RequestContext('/eccube', 'GET', 'shop.example.com', 'https', 8080, 8443)
        );

        $this->assertSame('https://shop.example.com:8443/eccube', $service->getBaseUrl());
    }

    /**
     * TLS 終端プロキシ配下の https は Symfony の trusted_proxies / trusted_headers に任せる。
     * RouterListener と同じく RequestContext::fromRequest() で context を作る。
     */
    public function testTrustedProxyHttpsIsReflectedThroughRouterContext(): void
    {
        Request::setTrustedProxies(['127.0.0.1'], Request::HEADER_X_FORWARDED_PROTO);
        $request = Request::create('http://shop.example.com/ai-chat-assistant', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
        $context = new RequestContext();
        $context->fromRequest($request);

        $service = $this->service(new RequestStack(), $context);

        $this->assertSame('https://shop.example.com', $service->getBaseUrl());
    }

    public function testUntrustedForwardedProtoDoesNotMakeHttps(): void
    {
        // trusted_proxies が未設定なら X-Forwarded-Proto は信頼しない（ヘッダを直接見る補正はしない）
        $request = Request::create('http://shop.example.com/ai-chat-assistant', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);
        $context = new RequestContext();
        $context->fromRequest($request);

        $service = $this->service(new RequestStack(), $context);

        $this->assertSame('http://shop.example.com', $service->getBaseUrl());
    }

    public function testBaseUrlFallsBackToRouterContextWithoutRequest(): void
    {
        $service = $this->service(
            new RequestStack(),
            new RequestContext('', 'GET', 'shop.example.com', 'https')
        );

        $this->assertSame('https://shop.example.com', $service->getBaseUrl());
    }

    public function testBaseUrlIsEmptyWhenRouterContextHasNoHost(): void
    {
        $service = $this->service(new RequestStack(), new RequestContext('', 'GET', ''));

        $this->assertSame('', $service->getBaseUrl());
    }

    public function testBuildAbsolutePathUsesBaseUrl(): void
    {
        $service = $this->service(
            new RequestStack(),
            new RequestContext('', 'GET', 'shop.example.com', 'https')
        );

        $this->assertSame('https://shop.example.com/mcp', $service->buildAbsolutePath('/mcp'));
    }

    // ------------------------------------------------------------------
    //  通知メールのリンク（#33）
    // ------------------------------------------------------------------

    public function testAdminHistoryUrlUsesCanonicalBaseUrlNotRequestHost(): void
    {
        $service = $this->service(
            $this->requestStack('https://evil.example/admin'),
            $this->context('https', 'evil.example'),
            'https://shop.example.com',
            static fn (string $route, array $params = [], int $ref = 0): string => $ref === UrlGeneratorInterface::ABSOLUTE_PATH
                ? '/admin-dev/ai-chat-assistant/history'
                : 'https://evil.example/admin-dev/ai-chat-assistant/history'
        );

        $this->assertSame(
            'https://shop.example.com/admin-dev/ai-chat-assistant/history',
            $service->getAdminHistoryUrl()
        );
    }

    public function testProductDetailUrlUsesCanonicalBaseUrlNotRequestHost(): void
    {
        $service = $this->service(
            $this->requestStack('https://evil.example/products'),
            $this->context('https', 'evil.example'),
            'https://shop.example.com',
            static fn (string $route, array $params = [], int $ref = 0): string => $ref === UrlGeneratorInterface::ABSOLUTE_PATH
                ? '/products/detail/' . $params['id']
                : 'https://evil.example/products/detail/' . $params['id']
        );

        $this->assertSame('https://shop.example.com/products/detail/12', $service->getProductDetailUrl(12));
    }

    /**
     * サブディレクトリ設置では ABSOLUTE_PATH の base path を二重に付けない。
     */
    public function testGeneratedPathsDoNotDuplicateSubdirectoryBasePath(): void
    {
        $context = new RequestContext('/eccube', 'GET', 'shop.example.com', 'https');
        $generate = static function (string $route, array $params = [], int $ref = 0): string {
            if ($route === 'product_detail') {
                return '/eccube/products/detail/' . $params['id'];
            }

            return '/eccube/admin-dev/ai-chat-assistant/history';
        };

        $service = $this->service(new RequestStack(), $context, '', $generate);

        $this->assertSame(
            'https://shop.example.com/eccube/products/detail/12',
            $service->getProductDetailUrl(12)
        );
        $this->assertSame(
            'https://shop.example.com/eccube/admin-dev/ai-chat-assistant/history',
            $service->getAdminHistoryUrl()
        );
    }

    /**
     * ルートが見つからない・generate が空を返す環境ではフォールバックパスを使う。
     */
    public function testUrlGenerationFallbackUsesBaseUrl(): void
    {
        $service = $this->service(
            new RequestStack(),
            $this->context('https', 'shop.example.com'),
            '',
            static fn (string $route, array $params = [], int $ref = 0): string => ''
        );

        $this->assertSame('https://shop.example.com/products/detail/7', $service->getProductDetailUrl(7));
        $this->assertSame('https://shop.example.com/ai-chat-assistant/history', $service->getAdminHistoryUrl());
    }

    public function testShopNameFallsBackWhenUnset(): void
    {
        $baseInfoRepository = $this->createMock(BaseInfoRepository::class);
        $baseInfoRepository->method('get')->willReturn(new BaseInfo());
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $service = new ShopContextService($baseInfoRepository, new RequestStack(), $urlGenerator);

        $this->assertSame('このショップ', $service->getShopName());
        $this->assertNull($service->getConfiguredShopName());
    }
}
