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

use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\McpToolScopeMap;
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;

/**
 * ツール / メソッドごとの必要 scope の対応表。
 *
 * ツールを追加したのに scope を割り当て忘れると、OAuth トークンで
 * そのツールを呼べるかが暗黙に決まってしまう。ここで定義との突き合わせを
 * 固定し、追加漏れをテストで落とす。
 */
class McpToolScopeMapTest extends TestCase
{
    /**
     * @return array<int, string>
     */
    private function definedToolNames(): array
    {
        return array_column(ProductToolDefinition::all(), 'name');
    }

    public function testEveryToolDefinitionHasScope(): void
    {
        foreach ($this->definedToolNames() as $name) {
            $scope = McpToolScopeMap::forTool($name);

            $this->assertNotNull($scope, $name . ' の scope が未定義');
            $this->assertContains($scope, McpOAuthScopes::ALL, $name . ' の scope が発行できない値');
        }
    }

    public function testMapHasNoEntryForUnknownTool(): void
    {
        $defined = $this->definedToolNames();

        foreach (array_keys(McpToolScopeMap::all()) as $name) {
            $this->assertContains($name, $defined, $name . ' は存在しないツール（定義削除時の消し忘れ）');
        }
    }

    public function testCatalogToolsRequireCatalogReadAndOrderToolsRequireOrdersScope(): void
    {
        $this->assertCount(11, McpToolScopeMap::all());

        $ordersRead = ['get_order_history', 'get_order_detail'];
        $ordersWrite = ['prepare_order', 'place_order'];

        foreach ($this->definedToolNames() as $name) {
            $expected = match (true) {
                in_array($name, $ordersWrite, true) => McpOAuthScopes::ORDERS_WRITE,
                in_array($name, $ordersRead, true) => McpOAuthScopes::ORDERS_READ,
                default => McpOAuthScopes::CATALOG_READ,
            };

            $this->assertSame($expected, McpToolScopeMap::forTool($name), $name);
        }
    }

    /**
     * ツール定義の `_meta.securitySchemes` と scope 対応表を突き合わせる。
     *
     * 「oauth2 と宣言しているが scope 判定は別物」「宣言は catalog.read だが
     * 実際は注文を返す」というずれを防ぐ。両方とも McpOAuthScopes の定数を指す。
     */
    public function testDeclaredOAuthScopesMatchScopeMap(): void
    {
        $oauthTools = [];

        foreach (ProductToolDefinition::all() as $definition) {
            $schemes = $definition['security_schemes'] ?? [];
            $types = array_column($schemes, 'type');

            $this->assertSame(
                ['oauth2'],
                $types,
                $definition['name'] . ' は oauth2 を宣言する（/mcp は認証必須）'
            );

            $oauthTools[] = $definition['name'];
            $this->assertSame(
                [McpToolScopeMap::forTool($definition['name'])],
                $schemes[0]['scopes'] ?? [],
                $definition['name'] . ' の宣言 scope が scope 対応表と一致しない'
            );
        }

        $this->assertCount(11, $oauthTools);
        $this->assertSame(
            ['get_order_history', 'get_order_detail', 'prepare_order', 'place_order'],
            array_values(array_intersect($oauthTools, ['get_order_history', 'get_order_detail', 'prepare_order', 'place_order'])),
            '注文系 4 ツールを含む'
        );
    }

    public function testOnlyToolsCallRequiresToolScope(): void
    {
        foreach (['initialize', 'tools/list', 'ping', 'notifications/initialized', 'resources/list'] as $method) {
            $this->assertNull(
                McpToolScopeMap::forMethod($method, 'search_products'),
                $method . ' は有効なトークンであれば scope 不要'
            );
        }

        $this->assertSame(McpOAuthScopes::CATALOG_READ, McpToolScopeMap::forMethod('tools/call', 'search_products'));
    }

    public function testUnknownToolsRequireNoScope(): void
    {
        // 存在しないツールは ProductToolExecutor が実行時にエラーにする。
        // scope 判定で先回りして存在しない権限を要求しない。
        $this->assertNull(McpToolScopeMap::forTool('delete_order'));
        $this->assertNull(McpToolScopeMap::forMethod('tools/call', 'unknown_tool'));
        $this->assertNull(McpToolScopeMap::forMethod('tools/call', null));
    }
}
