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

namespace Plugin\AiChatAssistant42\Tests\Integration\Resource;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * routes.yaml と Controller の対応を静的に検証する。
 *
 * Docker なしで見つけられるのは「YAML が壊れている」「_controller のクラス名・
 * メソッド名が typo」の 2 種類。実際の HTTP 応答（ログイン誘導・Twig・CSRF）は
 * カーネルが必要で、ここでは扱わない。
 */
class RoutesTest extends TestCase
{
    private const ROUTES_YAML = __DIR__ . '/../../../Resource/config/routes.yaml';

    /**
     * @return array<string, mixed>
     */
    private function routes(): array
    {
        $routes = Yaml::parseFile(self::ROUTES_YAML);
        $this->assertIsArray($routes);

        return $routes;
    }

    public function testEveryRoutePointsToAnExistingControllerAction(): void
    {
        $routes = $this->routes();
        $this->assertNotEmpty($routes);

        foreach ($routes as $name => $definition) {
            $controller = $definition['defaults']['_controller'] ?? null;
            $this->assertIsString($controller, "route {$name} に _controller がありません");

            [$class, $method] = explode('::', $controller, 2) + [1 => ''];
            $this->assertTrue(class_exists($class), "route {$name}: {$class} が見つかりません");
            $this->assertTrue(
                $method !== '' && method_exists($class, $method),
                "route {$name}: {$class}::{$method}() が見つかりません"
            );
        }
    }

    public function testOAuthAuthorizeRoutes(): void
    {
        $routes = $this->routes();

        $this->assertSame('/ai-chat-assistant/oauth/authorize', $routes['mcp_oauth_authorize']['path']);
        $this->assertSame(['GET'], $routes['mcp_oauth_authorize']['methods']);
        $this->assertSame(
            'Plugin\AiChatAssistant42\Controller\McpOAuthAuthorizeController::authorize',
            $routes['mcp_oauth_authorize']['defaults']['_controller']
        );

        $this->assertSame('/ai-chat-assistant/oauth/authorize', $routes['mcp_oauth_authorize_consent']['path']);
        $this->assertSame(['POST'], $routes['mcp_oauth_authorize_consent']['methods']);
        $this->assertSame(
            'Plugin\AiChatAssistant42\Controller\McpOAuthAuthorizeController::consent',
            $routes['mcp_oauth_authorize_consent']['defaults']['_controller']
        );
    }

    public function testOAuthMetadataRoutes(): void
    {
        $routes = $this->routes();

        // パスは RFC 9728 / RFC 8414 で固定。変えると MCP クライアントが発見できなくなる。
        $this->assertSame('/.well-known/oauth-protected-resource', $routes['mcp_oauth_protected_resource_metadata']['path']);
        $this->assertSame('/.well-known/oauth-authorization-server', $routes['mcp_oauth_authorization_server_metadata']['path']);

        // リソース識別子が /mcp のため、RFC 9728 3.1 のパス挿入形も要る。
        // クライアントはこちらを先に試すため、無いと発見に失敗する。
        $this->assertSame(
            '/.well-known/oauth-protected-resource/mcp',
            $routes['mcp_oauth_protected_resource_metadata_mcp']['path']
        );
        $this->assertSame(
            $routes['mcp_oauth_protected_resource_metadata']['defaults']['_controller'],
            $routes['mcp_oauth_protected_resource_metadata_mcp']['defaults']['_controller']
        );
    }

    public function testTokenAndRevokeRoutesAreUnchanged(): void
    {
        $routes = $this->routes();

        $this->assertSame('/ai-chat-assistant/oauth/token', $routes['mcp_oauth_token']['path']);
        $this->assertSame('/ai-chat-assistant/oauth/revoke', $routes['mcp_oauth_revoke']['path']);
    }

    public function testOAuthRegisterRoute(): void
    {
        // RFC 7591 の動的クライアント登録。GET は受けない（POST のみ）。
        $routes = $this->routes();

        $this->assertSame('/ai-chat-assistant/oauth/register', $routes['mcp_oauth_register']['path']);
        $this->assertSame(['POST'], $routes['mcp_oauth_register']['methods']);
        $this->assertSame(
            'Plugin\AiChatAssistant42\Controller\McpOAuthRegisterController::register',
            $routes['mcp_oauth_register']['defaults']['_controller']
        );
    }
}
