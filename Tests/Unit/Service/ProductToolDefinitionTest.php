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
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;

/**
 * ツール定義の JSON 表現を固定する。
 *
 * PHP の空配列は `[]` になるため、引数の無いツールの `properties` が
 * 配列で出力されていた。公式 MCP SDK のクライアントはこれを JSON Schema
 * 違反として `tools/list` 全体を拒否する（ChatGPT も同じ検証を行う可能性がある）。
 */
class ProductToolDefinitionTest extends TestCase
{
    public function testEveryToolEncodesPropertiesAsAnObject(): void
    {
        foreach (ProductToolDefinition::all() as $tool) {
            $json = json_encode($tool['input_schema'], JSON_THROW_ON_ERROR);
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

            $this->assertInstanceOf(\stdClass::class, $decoded->properties, $tool['name'] . ': properties が object ではない');
        }
    }

    public function testToolWithoutArgumentsHasEmptyPropertiesObject(): void
    {
        $tools = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $tools[$tool['name']] = $tool;
        }

        $this->assertSame(
            '{"type":"object","properties":{}}',
            json_encode($tools['get_tags']['input_schema'], JSON_THROW_ON_ERROR)
        );
    }

    public function testToolNamesAndSecuritySchemes(): void
    {
        $schemes = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $schemes[$tool['name']] = $tool['security_schemes'][0]['type'] ?? null;
        }

        // `/mcp` は常に認証必須なので、商品カタログも注文も OAuth（scope 付き）。
        foreach ($schemes as $name => $type) {
            $this->assertSame('oauth2', $type, $name . ' は oauth2 を宣言する');
        }
        $this->assertCount(11, $schemes);
    }

    public function testCatalogToolsDeclareCatalogRead(): void
    {
        $tools = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $tools[$tool['name']] = $tool;
        }

        $catalogTools = [
            'search_products',
            'get_product_detail',
            'get_stock',
            'get_categories',
            'get_category_products',
            'get_tags',
            'search_by_tag',
        ];
        foreach ($catalogTools as $name) {
            $this->assertSame(
                [['type' => 'oauth2', 'scopes' => [McpOAuthScopes::CATALOG_READ]]],
                $tools[$name]['security_schemes'],
                $name . ' は実挙動（/mcp の認証必須）に合わせて catalog.read を宣言する'
            );
        }
    }

    /**
     * write ツールの宣言。
     *
     * `prepare_order` は下見でまだ注文しない。`place_order` は取り消せないし、
     * 同じ token で 2 回目は失敗する（単発）。ここを取り違えると、AI のクライアントが
     * 「安全な議計」と「取り消せない確定」を同じに扱ってしまう。
     */
    public function testWriteToolsDeclareOrdersWriteAndAnnotations(): void
    {
        $tools = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $tools[$tool['name']] = $tool;
        }

        foreach (['prepare_order', 'place_order'] as $name) {
            $this->assertSame(
                [['type' => 'oauth2', 'scopes' => [McpOAuthScopes::ORDERS_WRITE]]],
                $tools[$name]['security_schemes'],
                $name . ' は orders.write を宣言する'
            );
            $this->assertFalse($tools[$name]['annotations']['readOnlyHint'], $name . ' は読み取り専用ではない');
            $this->assertFalse($tools[$name]['annotations']['openWorldHint'], $name . ' は外部を参照しない');
        }

        $this->assertFalse($tools['prepare_order']['annotations']['destructiveHint']);
        $this->assertTrue(
            $tools['place_order']['annotations']['destructiveHint'],
            'place_order は取り消せない'
        );
        $this->assertFalse(
            $tools['place_order']['annotations']['idempotentHint'],
            '同じ token で 2 回目は失敗するので idempotent ではない'
        );
    }

    /**
     * ツール説明が「誰の注文か」「まだ注文しない」「取り消せない」を伝える。
     *
     * 説明文は AI が読む契約のようなもの。ここが曖昧だと、確認前に発注したり、
     * 会員 ID を引数で渡そうとしたりする。
     */
    public function testWriteToolDescriptionsStateTheContract(): void
    {
        $tools = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $tools[$tool['name']] = $tool;
        }

        foreach (['prepare_order', 'place_order'] as $name) {
            $this->assertStringContainsString('OAuth', $tools[$name]['description'], $name . ' は会員はトークンで決まると伝える');
            $this->assertStringContainsString('引数では受け取りません', $tools[$name]['description'], $name . ' は会員 ID を引数で受けないと伝える');
        }

        $this->assertStringContainsString('まだ注文は成立しません', $tools['prepare_order']['description']);
        $this->assertStringContainsString('15 分', $tools['prepare_order']['description']);
        $this->assertStringContainsString('取り消せません', $tools['place_order']['description']);
        $this->assertStringContainsString('1 回だけ', $tools['place_order']['description']);
    }

    /**
     * 届け先は会員の既定の届け先だけを使う（設計書 §6）。
     *
     * `shipping` 引数を受け付けると、注文者住所と届け先が食い違い得る。
     * ツール定義からも外して、AI に組み立てさせない。
     */
    public function testPrepareOrderDoesNotAcceptShippingArgument(): void
    {
        $tools = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $tools[$tool['name']] = $tool;
        }

        $schema = $tools['prepare_order']['input_schema'];
        $this->assertSame(['items'], array_keys($schema['properties']));
        $this->assertArrayNotHasKey('shipping', $schema['properties']);
        $this->assertStringContainsString('既定の届け先', $tools['prepare_order']['description']);
    }
}
