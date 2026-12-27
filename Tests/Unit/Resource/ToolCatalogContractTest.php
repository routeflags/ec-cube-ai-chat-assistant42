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

namespace Plugin\AiChatAssistant42\Tests\Unit\Resource;

use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\McpHttpService;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;
use Plugin\AiChatAssistant42\Service\ToolCatalogExporter;

/**
 * ゲートウェイ向けツールカタログ JSON と ProductToolDefinition の契約（#41）。
 *
 * 生成物 `openai-plugin/tool-catalog.json` が定義とずれたら落ちる。
 * 更新は `php bin/export-tool-catalog.php`。
 */
class ToolCatalogContractTest extends TestCase
{
    private function catalogPath(): string
    {
        return dirname(__DIR__, 3) . '/openai-plugin/tool-catalog.json';
    }

    private function decodeCatalog(): array
    {
        $json = file_get_contents($this->catalogPath());
        $this->assertIsString($json, 'openai-plugin/tool-catalog.json を読めない');

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testGeneratedCatalogMatchesDefinition(): void
    {
        $exporter = new ToolCatalogExporter();
        $expected = json_decode($exporter->toJson(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(
            $expected,
            $this->decodeCatalog(),
            'openai-plugin/tool-catalog.json が古い。php bin/export-tool-catalog.php で再生成する'
        );
    }

    public function testCatalogContainsAllElevenToolsWithScopes(): void
    {
        $catalog = $this->decodeCatalog();
        $names = array_column($catalog['tools'], 'name');

        $this->assertCount(11, $names);
        $this->assertContains('search_products', $names);
        $this->assertContains('get_order_history', $names);
        $this->assertContains('prepare_order', $names);
        $this->assertContains('place_order', $names);
        $this->assertSame(array_values(array_unique($names)), $names);

        foreach ($catalog['tools'] as $tool) {
            $this->assertSame(['name', 'title', 'description', 'inputSchema', 'annotations', 'securitySchemes'], array_keys($tool));
            $this->assertSame('oauth2', $tool['securitySchemes'][0]['type']);
        }

        $scopesByTool = [
            'get_order_history' => McpOAuthScopes::ORDERS_READ,
            'get_order_detail' => McpOAuthScopes::ORDERS_READ,
            'prepare_order' => McpOAuthScopes::ORDERS_WRITE,
            'place_order' => McpOAuthScopes::ORDERS_WRITE,
        ];
        foreach ($catalog['tools'] as $tool) {
            $expectedScope = $scopesByTool[$tool['name']] ?? McpOAuthScopes::CATALOG_READ;
            $this->assertSame([$expectedScope], $tool['securitySchemes'][0]['scopes'], $tool['name']);

            // 読み取り 9 ツールは readOnlyHint、注文書き込み 2 ツールは状態を変える注釈。
            $isOrderWrite = in_array($tool['name'], ['prepare_order', 'place_order'], true);
            $this->assertSame(!$isOrderWrite, $tool['annotations']['readOnlyHint'], $tool['name']);
        }
    }

    public function testCatalogMatchesToolsListContract(): void
    {
        $catalog = $this->decodeCatalog();
        $catalogByName = [];
        foreach ($catalog['tools'] as $tool) {
            $catalogByName[$tool['name']] = $tool;
        }

        $repository = $this->createMock(ProductRepository::class);
        $repository->method('getToolDefinitions')->willReturn(ProductToolDefinition::all());
        $mcpCatalog = (new McpHttpService($repository))->buildToolCatalog();

        $this->assertCount(11, $mcpCatalog, 'プラグイン直接接続の tools/list は 11 ツールのまま');

        foreach ($mcpCatalog as $tool) {
            if (!isset($catalogByName[$tool['name']])) {
                continue;
            }
            $expected = $catalogByName[$tool['name']];
            $this->assertSame($expected['title'], $tool['title'], $tool['name']);
            $this->assertSame($expected['description'], $tool['description'], $tool['name']);
            $this->assertSame(
                $expected['inputSchema'],
                json_decode(json_encode($tool['inputSchema'], JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR),
                $tool['name']
            );
            $this->assertSame($expected['annotations'], $tool['annotations'], $tool['name']);
            $this->assertSame($expected['securitySchemes'], $tool['_meta']['securitySchemes'] ?? [], $tool['name']);
        }

        $this->assertSame(McpHttpService::SERVER_INSTRUCTIONS, $catalog['instructions']);
        $this->assertSame(McpHttpService::SERVER_VERSION, $catalog['version']);
    }
}
