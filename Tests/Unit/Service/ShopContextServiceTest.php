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
 * 店舗オリジンの解決。
 *
 * OAuth のメタデータとリダイレクトは https で広告する必要があるため、
 * TLS 終端プロキシ配下で http に落ちないことを固定する。
 */
class ShopContextServiceTest extends TestCase
{
    private function service(RequestStack $requestStack, ?RequestContext $context = null): ShopContextService
    {
        $baseInfo = new BaseInfo();
        $baseInfo->setShopName('テストストア');

        $baseInfoRepository = $this->createMock(BaseInfoRepository::class);
        $baseInfoRepository->method('get')->willReturn($baseInfo);

        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('getContext')->willReturn($context ?? new RequestContext());

        return new ShopContextService($baseInfoRepository, $requestStack, $urlGenerator);
    }

    private function requestStack(string $uri, array $server = []): RequestStack
    {
        $requestStack = new RequestStack();
        $requestStack->push(Request::create($uri, 'GET', [], [], [], $server));

        return $requestStack;
    }

    public function testBaseUrlCoercesHttpsBehindTlsProxy(): void
    {
        $service = $this->service($this->requestStack('http://shop.example.com/ai-chat-assistant', [
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]));

        $this->assertSame('https://shop.example.com', $service->getBaseUrl());
    }

    public function testBaseUrlKeepsHttpWithoutForwardedProto(): void
    {
        $service = $this->service($this->requestStack('http://shop.example.com/ai-chat-assistant'));

        $this->assertSame('http://shop.example.com', $service->getBaseUrl());
    }

    public function testBaseUrlKeepsHttpsRequest(): void
    {
        $service = $this->service($this->requestStack('https://shop.example.com/ai-chat-assistant'));

        $this->assertSame('https://shop.example.com', $service->getBaseUrl());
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
        $service = $this->service($this->requestStack('https://shop.example.com/ai-chat-assistant', []));

        $this->assertSame('https://shop.example.com/mcp', $service->buildAbsolutePath('/mcp'));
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
