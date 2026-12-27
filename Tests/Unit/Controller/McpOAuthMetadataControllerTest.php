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

use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Controller\McpOAuthMetadataController;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Service\McpAvailability;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\ShopContextService;

/**
 * OAuth メタデータ（RFC 9728 / RFC 8414）の文書を固定する。
 *
 * 店舗オリジンは ShopContextService に委譲しているため、ここではその戻り値に対する
 * 各エンドポイント URL の組み立てと、クライアントが必須とする項目の有無を確かめる。
 */
class McpOAuthMetadataControllerTest extends TestCase
{
    private function controller(
        string $baseUrl = 'https://shop.example.com',
        ?McpAvailability $mcpAvailability = null,
    ): McpOAuthMetadataController {
        $shopContext = $this->createMock(ShopContextService::class);
        $shopContext->method('getBaseUrl')->willReturn($baseUrl);

        return new McpOAuthMetadataController($shopContext, $mcpAvailability);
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

    /**
     * @return array<string, mixed>
     */
    private function payload(McpOAuthMetadataController $controller, string $method): array
    {
        return json_decode((string) $controller->{$method}()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testProtectedResourceDocument(): void
    {
        $response = $this->controller()->protectedResource();
        $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('https://shop.example.com/mcp', $body['resource']);
        $this->assertSame(['https://shop.example.com'], $body['authorization_servers']);
        $this->assertSame(McpOAuthScopes::ALL, $body['scopes_supported']);
        $this->assertNotSame('', $body['resource_documentation']);
    }

    public function testAuthorizationServerDocument(): void
    {
        $body = $this->payload($this->controller(), 'authorizationServer');

        $this->assertSame('https://shop.example.com', $body['issuer']);
        $this->assertSame('https://shop.example.com/ai-chat-assistant/oauth/authorize', $body['authorization_endpoint']);
        $this->assertSame('https://shop.example.com/ai-chat-assistant/oauth/token', $body['token_endpoint']);
        $this->assertSame('https://shop.example.com/ai-chat-assistant/oauth/revoke', $body['revocation_endpoint']);
        $this->assertSame(['S256'], $body['code_challenge_methods_supported']);
        $this->assertSame(['none'], $body['token_endpoint_auth_methods_supported']);
        $this->assertSame(McpOAuthScopes::ALL, $body['scopes_supported']);
        // RFC 9207。これを広告した上で、応答の `iss` が issuer と完全一致する必要がある
        // （ChatGPT は一致しないと認可応答を拒否する）。
        $this->assertTrue($body['authorization_response_iss_parameter_supported']);
    }

    public function testAuthorizationServerAdvertisesRegistrationEndpointAndCimd(): void
    {
        // DCR（/register）と CIMD は実装済み。実装していない機能は広告しない方針は変えない。
        $body = $this->payload($this->controller(), 'authorizationServer');

        $this->assertSame(
            'https://shop.example.com/ai-chat-assistant/oauth/register',
            $body['registration_endpoint']
        );
        $this->assertTrue($body['client_id_metadata_document_supported']);
        $this->assertSame(['none'], $body['token_endpoint_auth_methods_supported']);
    }

    public function testMetadataIsPublicAndCacheable(): void
    {
        $response = $this->controller()->protectedResource();

        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * 偽の Host ヘッダを付けたリクエストでも、issuer / resource は正規のベース URL になる（#33）。
     */
    public function testMetadataIgnoresForgedHostHeader(): void
    {
        $baseInfo = new \Eccube\Entity\BaseInfo();
        $baseInfo->setShopName('テストストア');
        $baseInfoRepository = $this->createMock(\Eccube\Repository\BaseInfoRepository::class);
        $baseInfoRepository->method('get')->willReturn($baseInfo);

        $urlGenerator = $this->createMock(\Symfony\Component\Routing\Generator\UrlGeneratorInterface::class);
        $urlGenerator->method('getContext')->willReturn(
            new \Symfony\Component\Routing\RequestContext('', 'GET', 'evil.example', 'https')
        );

        $requestStack = new \Symfony\Component\HttpFoundation\RequestStack();
        $requestStack->push(\Symfony\Component\HttpFoundation\Request::create('https://evil.example/.well-known/oauth-authorization-server', 'GET'));

        // 正規 URL を明示設定しておく（本番で推奨する設定）
        $shopContext = new ShopContextService($baseInfoRepository, $requestStack, $urlGenerator, 'https://shop.example.com');
        $controller = new McpOAuthMetadataController($shopContext);

        $server = json_decode((string) $controller->authorizationServer()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $resource = json_decode((string) $controller->protectedResource()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('https://shop.example.com', $server['issuer']);
        $this->assertStringStartsWith('https://shop.example.com/ai-chat-assistant/oauth/', $server['token_endpoint']);
        $this->assertSame('https://shop.example.com/mcp', $resource['resource']);
        $this->assertSame(['https://shop.example.com'], $resource['authorization_servers']);
        $this->assertStringNotContainsString('evil.example', (string) $controller->authorizationServer()->getContent());
    }

    public function testMetadataUsesShopOriginForSubdirectoryDeployments(): void
    {
        $body = $this->payload($this->controller('https://shop.example.com/eccube'), 'authorizationServer');

        $this->assertSame('https://shop.example.com/eccube', $body['issuer']);
        $this->assertSame(
            'https://shop.example.com/eccube/ai-chat-assistant/oauth/token',
            $body['token_endpoint']
        );
    }

    /**
     * MCP を停止している店舗では、両方のメタデータを広告しない（404）。
     *
     * 停止中にメタデータだけ返すと、クライアントは認可サーバーを見つけて
     * 認可フローに入ってしまう。入口ごと 404 にして店舗の意思を伝える。
     */
    public function testDisabledMcpHidesBothMetadataDocuments(): void
    {
        $controller = $this->controller('https://shop.example.com', $this->mcpAvailability(false));

        foreach (['protectedResource', 'authorizationServer'] as $method) {
            $response = $controller->{$method}();
            $body = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(404, $response->getStatusCode(), $method);
            $this->assertSame('mcp_disabled', $body['error'], $method);
            $this->assertSame('MCP is disabled for this store.', $body['message'], $method);
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        }
    }

    /**
     * 停止中でも「有効」に戻せば同じコントローラがメタデータを返す（判定だけの違い）。
     */
    public function testEnabledMcpAdvertisesMetadata(): void
    {
        $controller = $this->controller('https://shop.example.com', $this->mcpAvailability(true));

        $this->assertSame(200, $controller->protectedResource()->getStatusCode());
        $this->assertSame(200, $controller->authorizationServer()->getStatusCode());
    }
}
