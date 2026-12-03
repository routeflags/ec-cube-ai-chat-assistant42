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
use Plugin\AiChatAssistant42\Controller\McpHttpController;
use Plugin\AiChatAssistant42\Controller\McpOAuthMetadataController;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\McpAccessPolicy;
use Plugin\AiChatAssistant42\Service\McpHttpService;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Plugin\AiChatAssistant42\Service\ShopContextService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/mcp` の 401 応答。
 *
 * MCP の認可仕様は「401 の WWW-Authenticate から保護リソースメタデータを
 * 見つけられること」を前提にしている。ここではクライアントが実際に辿る
 * `resource_metadata` の URL だけを固定する（OAuth フロー全体は
 * McpAuthorizeValidatorTest / McpOAuthAuthorizeControllerTest 側）。
 */
class McpHttpControllerTest extends TestCase
{
    private const BASE_URL = 'https://shop.example.com';
    private const ACCESS_TOKEN = 'test-access-token-0123456789';

    /**
     * @param bool $sendToken 正しい X-MCP-Token を送るか
     */
    private function handle(bool $sendToken): Response
    {
        // McpAccessPolicy は final なので、テスト用に本物を直接組み立てる。
        // トークン設定済み（未提示なら 401）の振る舞いがそのまま確かめられる。
        $accessPolicy = new McpAccessPolicy(null, self::ACCESS_TOKEN, '*');

        $shopContext = $this->createMock(ShopContextService::class);
        $shopContext->method('getBaseUrl')->willReturn(self::BASE_URL);

        $controller = new McpHttpController(
            $this->createMock(ProductRepository::class),
            new McpHttpService($this->createMock(ProductRepository::class)),
            $this->createMock(RateLimitService::class),
            $shopContext,
            $accessPolicy
        );

        return $controller->handle($this->initializeRequest($sendToken));
    }

    private function initializeRequest(bool $sendToken): Request
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($sendToken) {
            $server['HTTP_X_MCP_TOKEN'] = self::ACCESS_TOKEN;
        }

        return Request::create(
            self::BASE_URL . '/mcp',
            'POST',
            [],
            [],
            [],
            $server,
            '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}'
        );
    }

    public function testUnauthorizedResponsePointsAtProtectedResourceMetadata(): void
    {
        $response = $this->handle(false);

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(
            sprintf(
                'Bearer realm="mcp", resource_metadata="%s%s"',
                self::BASE_URL,
                McpOAuthMetadataController::PROTECTED_RESOURCE_PATH_MCP
            ),
            $response->headers->get('WWW-Authenticate')
        );
    }

    public function testAuthorizedResponseHasNoChallenge(): void
    {
        $response = $this->handle(true);

        $this->assertNotSame(401, $response->getStatusCode());
        $this->assertNull($response->headers->get('WWW-Authenticate'));
    }
}
