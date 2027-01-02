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
     * 検索ツールの説明が「関連性順」と「0 件のときの言い換え」を伝える。
     *
     * ツール定義は毎リクエスト送られるので、増やす文は検索の振る舞いを
     * 変えるものに限る。再試行の案内は、0 件で諦める呼ばれ方を減らすために入れている。
     * 説明は事実を書く（「〜してください」の命令形はツール説明に置かない。
     * McpHttpServiceTest::testToolDescriptionsCarryNoBehaviouralInstructions 参照）。
     */
    public function testSearchProductsDescriptionGuidesRetryOnEmpty(): void
    {
        $description = $this->tools()['search_products']['description'];

        $this->assertStringContainsString('関連性の高い順', $description);
        $this->assertStringContainsString('0 件のときは', $description);
        $this->assertStringContainsString('ブランド名', $description);
        $this->assertStringContainsString('型番', $description);
        $this->assertStringNotContainsString('してください', $description, '命令形はツール説明に置かない');
        // 既存の価格・URL の注記は残す
        $this->assertStringContainsString('税抜価格', $description);
        $this->assertStringContainsString('絶対 URL', $description);
    }

    /**
     * `keyword` には語の区切り方と、語ごとに検索されることを書く。
     *
     * 実装（ProductRepository::search）は複数の語を語ごとに探し、
     * すべてを含む商品を優先して返す。呼ぶ側も「複数の語は空白で区切って
     * 渡せばよい」と分かる必要がある。
     */
    public function testSearchProductsKeywordDescriptionExplainsMultiTermSearch(): void
    {
        $keyword = $this->tools()['search_products']['input_schema']['properties']['keyword']['description'];

        $this->assertStringContainsString('空白で区切って', $keyword);
        $this->assertStringContainsString('すべての語を含む', $keyword);
        $this->assertStringContainsString('一部の語でも検索', $keyword);
        $this->assertStringContainsString('大文字小文字', $keyword);
        $this->assertStringContainsString('全角半角', $keyword);
        $this->assertStringContainsString('短い語や商品名の一部', $keyword);
    }

    /**
     * 検索ツールの引数の型・必須・既定値を固定し、上限は説明で伝える。
     *
     * `limit` の上に `maximum` を置くと、宣言を超えた値を送ったクライアントが
     * エラーになる（実行側は丸める）。件数の上限は説明文で伝える。
     */
    public function testSearchProductsSchemaTypesAndDefaultsAreUnchanged(): void
    {
        $schema = $this->tools()['search_products']['input_schema'];
        $properties = $schema['properties'];

        $this->assertSame(['keyword', 'category_id', 'limit', 'offset'], array_keys($properties));
        $this->assertArrayNotHasKey('required', $schema, 'search_products は引数なしでも呼べる');

        $this->assertSame('string', $properties['keyword']['type']);
        $this->assertArrayNotHasKey('default', $properties['keyword']);
        $this->assertSame('integer', $properties['category_id']['type']);
        $this->assertSame('integer', $properties['limit']['type']);
        $this->assertSame(20, $properties['limit']['default']);
        $this->assertSame('integer', $properties['offset']['type']);
        $this->assertSame(0, $properties['offset']['default']);

        $this->assertStringContainsString('最大: 100', $properties['limit']['description']);
        $this->assertStringContainsString('デフォルト: 20', $properties['limit']['description']);
        $this->assertStringContainsString('関連性順', $properties['offset']['description']);
        $this->assertStringContainsString('デフォルト: 0', $properties['offset']['description']);
    }

    /**
     * 検索ツールの説明文が肥大化していないこと。
     *
     * ツール定義は会話のたびに送られる。再試行の案内を加えても 2 倍以内に留める
     * （追加前 156 文字、追加後 298 文字）。
     */
    public function testSearchProductsDescriptionStaysCompact(): void
    {
        $tool = $this->tools()['search_products'];
        $length = mb_strlen($tool['description']);
        foreach ($tool['input_schema']['properties'] as $property) {
            $length += mb_strlen($property['description']);
        }

        $this->assertLessThanOrEqual(310, $length, '検索ツールの説明文が長すぎる（目安: 追加前 156 文字の 2 倍以内）');
    }

    /**
     * ツール名 → 定義の連想配列。
     *
     * @return array<string, array<string, mixed>>
     */
    private function tools(): array
    {
        $tools = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $tools[$tool['name']] = $tool;
        }

        return $tools;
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
