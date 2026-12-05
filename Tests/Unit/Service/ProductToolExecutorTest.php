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

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\OrderPlacementService;
use Plugin\AiChatAssistant42\Service\OrderPreparationService;
use Plugin\AiChatAssistant42\Service\OrderToolMessages;
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;
use Plugin\AiChatAssistant42\Service\ProductToolExecutor;

/**
 * ProductToolExecutor のディスパッチと意味論を検証する。
 *
 * AI が返したツール名・引数が、リポジトリのどのメソッドにどの引数で
 * 渡るのか（既定値・型変換を含む）を固定する。あわせて、商品詳細・在庫・
 * タグ検索の結果を加工せず AI に渡すこと、欠損項目を捏造しないこと、
 * tag_id 欠落や未知ツールで例外を投げずに済む/投げる境界を確認する。
 * ツール定義（description）の税抜・規格の注記もここで担保する。
 */
class ProductToolExecutorTest extends TestCase
{
    /** @var ProductRepository&MockObject */
    private ProductRepository $repository;
    private ProductToolExecutor $executor;

    protected function setUp(): void
    {
        $this->repository = $this->createMock(ProductRepository::class);
        $this->executor = new ProductToolExecutor($this->repository);
    }

    // ================================================================
    //  S1 商品検索
    // ================================================================

    public function testSearchProductsDispatchesKeywordToRepository(): void
    {
        $candidates = [
            ['id' => 1, 'name' => '初心者向けスターターキット', 'price' => '1980'],
            ['id' => 2, 'name' => '初心者向けミント味', 'price' => '2200'],
            ['id' => 3, 'name' => '初心者向けセット', 'price' => '3300'],
        ];
        $this->repository->expects(self::once())
            ->method('search')
            ->with('初心者向け', null, 5, 10)
            ->willReturn($candidates);

        $result = $this->executor->execute('search_products', [
            'keyword' => '初心者向け',
            'limit' => 5,
            'offset' => 10,
        ]);

        self::assertSame($candidates, $result, '候補は加工せずそのまま返す');
    }

    public function testSearchProductsDefaultsLimitAndOffset(): void
    {
        $this->repository->expects(self::once())
            ->method('search')
            ->with('', null, 20, 0)
            ->willReturn([]);

        self::assertSame([], $this->executor->execute('search_products', []));
    }

    public function testSearchProductsCastsCategoryIdToInt(): void
    {
        $this->repository->expects(self::once())
            ->method('search')
            ->with('', 3, 20, 0)
            ->willReturn([]);

        $this->executor->execute('search_products', ['category_id' => '3']);
    }

    // ================================================================
    //  S2 カテゴリ
    // ================================================================

    public function testGetCategoriesDispatchesParentId(): void
    {
        $calls = [];
        $this->repository->expects(self::exactly(2))
            ->method('getCategories')
            ->willReturnCallback(function (?int $parentId) use (&$calls): array {
                $calls[] = $parentId;

                return [];
            });

        $this->executor->execute('get_categories', ['parent_id' => 2]);
        $this->executor->execute('get_categories', []);

        self::assertSame([2, null], $calls, 'parent_id 省略時は null（ルート）で呼ぶ');
    }

    public function testGetCategoryProductsDispatchesWithDefaultLimit(): void
    {
        $calls = [];
        $this->repository->expects(self::exactly(2))
            ->method('getCategoryProducts')
            ->willReturnCallback(function (int $categoryId, int $limit, int $offset) use (&$calls): array {
                $calls[] = [$categoryId, $limit, $offset];

                return [];
            });

        $this->executor->execute('get_category_products', ['category_id' => 7]);
        $this->executor->execute('get_category_products', ['category_id' => '7', 'limit' => 10]);

        self::assertSame(
            [[7, 50, 0], [7, 10, 0]],
            $calls,
            'category_id は int へ変換し、limit の既定は 50'
        );
    }

    // ================================================================
    //  S3 商品詳細
    // ================================================================

    public function testGetProductDetailPassesThroughClassesImagesTags(): void
    {
        $detail = [
            'id' => 12,
            'name' => 'テスト商品',
            'url' => 'https://example.test/products/detail/12',
            'classes' => [
                ['class_id' => 101, 'class_name1' => '味', 'class_name2' => 'レギュラー'],
            ],
            'stock' => [
                ['class_id' => 101, 'code' => 'SKU-12-1', 'stock' => '3', 'stock_unlimited' => false],
            ],
            'categories' => [['id' => 2, 'name' => 'テストカテゴリ']],
            'images' => ['sample1.jpg'],
            'tags' => [['id' => 3, 'name' => '人気']],
        ];
        $this->repository->expects(self::once())
            ->method('getDetail')
            ->with(12)
            ->willReturn($detail);

        $result = $this->executor->execute('get_product_detail', ['product_id' => '12']);

        self::assertSame($detail, $result, '規格・画像・タグを含む詳細を無加工で返す');
    }

    public function testGetProductDetailReturnsErrorForUnknownProduct(): void
    {
        $this->repository->expects(self::once())
            ->method('getDetail')
            ->with(999)
            ->willReturn(null);

        $result = $this->executor->execute('get_product_detail', ['product_id' => 999]);

        self::assertSame(['error' => 'Product not found'], $result);
    }

    // ================================================================
    //  S3/S4 契約: 空の規格・タグを推測で埋めない（executor 層）
    // ================================================================

    /**
     * 実 `ProductRepository::getDetail()` の返却形（トップレベルに price は無く、
     * classes/stock/categories/images/tags は必ず配列）を前提とする。
     * executor は返却値を加工せず、“推測値”も足さないという**コンポーネント契約**を
     * 固定する。AI への伝搬（比較時の取り違えなし）は
     * `AiAgentToolLoopTest::testComparisonPreservesEmptyCollectionsInToolResult` が
     * 担う。
     */
    public function testGetProductDetailPreservesEmptyCollections(): void
    {
        $productB = [
            'id' => 12,
            'name' => 'ハードコアブレンド',
            'description_list' => '',
            'url' => 'https://example.test/products/detail/12',
            'classes' => [],
            'stock' => [],
            'categories' => [],
            'images' => [],
            'tags' => [],
        ];
        $this->repository->expects(self::once())
            ->method('getDetail')
            ->with(12)
            ->willReturn($productB);

        $result = $this->executor->execute('get_product_detail', ['product_id' => 12]);

        self::assertSame($productB, $result, '空のコレクションは空のまま返す');
        self::assertSame(array_keys($productB), array_keys($result), '返却キー集合は取得結果と一致する');
        self::assertSame([], $result['tags'], 'タグ無しは null でも推測文字列でもなく空配列');
        self::assertSame([], $result['classes']);
        self::assertArrayNotHasKey('price', $result, '商品詳細にトップレベルの price は存在しない');
    }

    // ================================================================
    //  S6 在庫（規格単位）
    // ================================================================

    public function testGetStockReturnsVariantRowsWithUnlimitedFlag(): void
    {
        $rows = [
            [
                'class_id' => 11,
                'code' => 'SKU-RED-M',
                'stock' => '5',
                'stock_unlimited' => false,
                'price' => '1980',
                'class_category1' => '赤',
                'class_category2' => 'M',
            ],
            [
                'class_id' => 12,
                'code' => 'SKU-BLUE-L',
                'stock' => null,
                'stock_unlimited' => true,
                'price' => '1980',
                'class_category1' => '青',
                'class_category2' => 'L',
            ],
        ];
        $this->repository->expects(self::once())
            ->method('getStock')
            ->with(12)
            ->willReturn($rows);

        $result = $this->executor->execute('get_stock', ['product_id' => 12]);

        self::assertSame($rows, $result, '規格行はそのまま返る');
        self::assertSame('SKU-RED-M', $result[0]['code']);
        self::assertNull($result[1]['stock'], '在庫無制限の行は stock が null');
        self::assertTrue($result[1]['stock_unlimited']);
    }

    // ================================================================
    //  S8 タグ
    // ================================================================

    public function testGetTagsReturnsIdNameRows(): void
    {
        $rows = [['id' => 3, 'name' => '人気'], ['id' => 5, 'name' => '新着']];
        $this->repository->expects(self::once())
            ->method('getTags')
            ->willReturn($rows);

        self::assertSame($rows, $this->executor->execute('get_tags', []));
    }

    public function testSearchByTagDispatchesTagIdAndLimit(): void
    {
        $calls = [];
        $this->repository->expects(self::exactly(2))
            ->method('searchByTag')
            ->willReturnCallback(function (int $tagId, int $limit, int $offset) use (&$calls): array {
                $calls[] = [$tagId, $limit, $offset];

                return [];
            });

        $this->executor->execute('search_by_tag', ['tag_id' => '5', 'limit' => 3]);
        $this->executor->execute('search_by_tag', ['tag_id' => 5]);

        self::assertSame([[5, 3, 0], [5, 20, 0]], $calls, 'tag_id は int へ変換し、limit の既定は 20');
    }

    public function testSearchByTagWithoutTagIdReturnsGuidanceInsteadOfThrowing(): void
    {
        $this->repository->expects(self::never())->method('searchByTag');

        $result = $this->executor->execute('search_by_tag', []);

        self::assertArrayHasKey('error', $result);
        self::assertStringContainsString('get_tags', $result['error'], 'タグ一覧取得へ誘導する');
    }

    // ================================================================
    //  異常系
    // ================================================================

    // ================================================================
    //  書き込み系（prepare_order / place_order）
    // ================================================================

    /**
     * 会員はトークンで決まる。引数の `customer_id` は無視する。
     *
     * ここが揺れると、AI が他人の会員 ID を指定して他人の注文を作れてしまう。
     * 検証は「サービスが受け取る会員 ID が常にトークンの会員」であることと、
     * 引数に `customer_id` を足しても結果が変わらないことの 2 点で行う。
     */
    public function testPrepareOrderIgnoresCustomerIdArgument(): void
    {
        $preparation = $this->createMock(OrderPreparationService::class);
        $preparation->expects(self::exactly(2))
            ->method('prepare')
            // 第 1 引数は常にトークンの会員（7）。999 は決して渡らない。
            ->with(7, $this->anything())
            ->willReturn(['prepared' => true]);

        $executor = new ProductToolExecutor(
            $this->createMock(ProductRepository::class),
            null,
            null,
            $preparation
        );

        $items = ['items' => [['product_class_id' => 1, 'quantity' => 1]]];
        $withOtherMember = $executor->execute('prepare_order', $items + ['customer_id' => 999], 7);
        $without = $executor->execute('prepare_order', $items, 7);

        self::assertSame($without, $withOtherMember, 'customer_id 引数は結果に影響しない');
    }

    public function testPlaceOrderIgnoresCustomerIdArgument(): void
    {
        $placement = $this->createMock(OrderPlacementService::class);
        $placement->expects(self::exactly(2))
            ->method('place')
            ->with(7, $this->anything())
            ->willReturn(['placed' => true]);

        $executor = new ProductToolExecutor(
            $this->createMock(ProductRepository::class),
            null,
            null,
            null,
            $placement
        );

        $args = ['token' => 'token-value'];
        $withOtherMember = $executor->execute('place_order', $args + ['customer_id' => 999], 7);
        $without = $executor->execute('place_order', $args, 7);

        self::assertSame($without, $withOtherMember, 'customer_id 引数は結果に影響しない');
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public function provideWriteToolCalls(): iterable
    {
        yield 'prepare_order' => ['prepare_order', ['items' => [['product_class_id' => 1, 'quantity' => 1]]]];
        yield 'place_order' => ['place_order', ['token' => 'token-value']];
    }

    /**
     * 未ログイン（静的トークン・無認証）では 1 件も実行しない。
     *
     * @dataProvider provideWriteToolCalls
     *
     * @param array<string, mixed> $args
     */
    public function testWriteToolsAreNotExecutedWithoutMember(string $name, array $args): void
    {
        $preparation = $this->createMock(OrderPreparationService::class);
        $preparation->expects(self::never())->method('prepare');
        $placement = $this->createMock(OrderPlacementService::class);
        $placement->expects(self::never())->method('place');

        $executor = new ProductToolExecutor(
            $this->createMock(ProductRepository::class),
            null,
            null,
            $preparation,
            $placement
        );

        $result = $executor->execute($name, $args);

        self::assertArrayHasKey('error', $result);
        self::assertSame(OrderToolMessages::MEMBER_LOGIN_REQUIRED, $result['error']);
    }

    /**
     * @dataProvider provideWriteToolCalls
     *
     * @param array<string, mixed> $args
     */
    public function testWriteToolsReportUnconfiguredWhenServicesAreMissing(string $name, array $args): void
    {
        $executor = new ProductToolExecutor($this->createMock(ProductRepository::class));

        $result = $executor->execute($name, $args, 7);

        self::assertSame(
            ['error' => OrderToolMessages::ORDER_FEATURE_UNAVAILABLE],
            $result,
            'カタログだけの構成でも例外にしない'
        );
    }

    /**
     * 必須引数の検証は会員の検証より先（全ツール共通の規則）。
     */
    public function testPlaceOrderReportsMissingTokenWithoutMember(): void
    {
        self::assertSame(
            ['error' => 'token is required.'],
            $this->executor->execute('place_order', [])
        );
    }

    public function testPrepareOrderReportsMissingItemsWithoutMember(): void
    {
        self::assertSame(
            ['error' => 'items is required.'],
            $this->executor->execute('prepare_order', [])
        );
    }

    public function testUnknownToolThrowsInvalidArgumentException(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown tool: delete_order');

        $this->executor->execute('delete_order', []);
    }

    // ================================================================
    //  B: 必須引数の欠落（input_schema.required を正本とする一元検証）
    // ================================================================

    public function testGetProductDetailWithoutProductIdReturnsError(): void
    {
        $this->repository->expects(self::never())->method('getDetail');

        $result = $this->executor->execute('get_product_detail', []);

        self::assertSame(['error' => 'product_id is required.'], $result);
    }

    public function testGetProductDetailWithNullProductIdReturnsError(): void
    {
        $this->repository->expects(self::never())->method('getDetail');

        $result = $this->executor->execute('get_product_detail', ['product_id' => null]);

        self::assertSame(['error' => 'product_id is required.'], $result, 'null は「未指定」として扱い、0 番商品に落とさない');
    }

    public function testGetStockWithoutProductIdReturnsError(): void
    {
        $this->repository->expects(self::never())->method('getStock');

        self::assertSame(['error' => 'product_id is required.'], $this->executor->execute('get_stock', []));
    }

    public function testGetCategoryProductsWithoutCategoryIdReturnsError(): void
    {
        $this->repository->expects(self::never())->method('getCategoryProducts');

        self::assertSame(['error' => 'category_id is required.'], $this->executor->execute('get_category_products', []));
    }

    /**
     * 必須引数の正本はツール定義側にあることを固定する。
     *
     * ツールを追加して `input_schema.required` を書けば、executor 側に
     * 個別ガードを足さなくても検証される（実装の非対称を再発させない）。
     *
     * @return iterable<string, array{0: string, 1: string[]}>
     */
    public function provideToolsWithRequiredArguments(): iterable
    {
        foreach (ProductToolDefinition::all() as $definition) {
            $required = $definition['input_schema']['required'] ?? [];
            if ($required !== []) {
                yield $definition['name'] => [$definition['name'], $required];
            }
        }
    }

    /**
     * @dataProvider provideToolsWithRequiredArguments
     * @param string[] $required
     */
    public function testRequiredArgumentsComeFromToolDefinition(string $name, array $required): void
    {
        $executor = new ProductToolExecutor($this->createMock(ProductRepository::class));

        $result = $executor->execute($name, []);

        self::assertArrayHasKey('error', $result, $name . ' は必須引数無しで実行しない');
        foreach ($required as $key) {
            self::assertStringContainsString($key . ' is required', $result['error'], $name . ' の必須引数 ' . $key);
        }
    }

    /**
     * 必須引数不足で PHP の警告（Undefined array key）を出さない。
     *
     * PHPUnit の警告変換に頼らず、set_error_handler で収集して検証する。
     */
    public function testMissingRequiredArgumentEmitsNoPhpWarning(): void
    {
        $warnings = $this->collectWarnings(function (): void {
            $this->executor->execute('get_product_detail', []);
            $this->executor->execute('get_stock', []);
            $this->executor->execute('get_category_products', []);
            $this->executor->execute('search_by_tag', []);
        });

        self::assertSame([], $warnings, '未定義キーの参照で E_WARNING を出さない');
    }

    // ================================================================
    //  S5 価格は税抜であることの明記
    // ================================================================

    public function testPriceToolsDeclareTaxExcludedPrices(): void
    {
        $descriptions = [];
        foreach (ProductToolDefinition::all() as $definition) {
            $descriptions[$definition['name']] = $definition['description'];
        }

        $priceTools = [
            'search_products',
            'get_product_detail',
            'get_stock',
            'get_category_products',
            'search_by_tag',
        ];
        foreach ($priceTools as $name) {
            self::assertArrayHasKey($name, $descriptions);
            self::assertStringContainsString('税抜', $descriptions[$name], $name . ' は税抜価格であることを明記する');
        }

        foreach (['get_categories', 'get_tags'] as $name) {
            self::assertStringNotContainsString('税抜', $descriptions[$name], $name . ' は価格を返さない');
        }
    }

    public function testStockToolDescriptionMentionsVariantGranularity(): void
    {
        $descriptions = [];
        foreach (ProductToolDefinition::all() as $definition) {
            $descriptions[$definition['name']] = $definition['description'];
        }

        self::assertStringContainsString('規格', $descriptions['get_stock'], '在庫は規格（product_class）単位であることに言及する');
    }

    // ================================================================
    //  Helper
    // ================================================================

    /**
     * コールバック実行中の E_WARNING を集める（@ による抑制分は対象外）。
     *
     * @return string[]
     */
    private function collectWarnings(callable $callback): array
    {
        $warnings = [];
        set_error_handler(
            static function (int $severity, string $message) use (&$warnings): bool {
                if ((error_reporting() & $severity) === 0) {
                    // @ で抑止されているものは「警告を出していない」扱い
                    return true;
                }
                $warnings[] = $message;

                return true;
            },
            E_WARNING | E_NOTICE | E_DEPRECATED
        );

        try {
            $callback();
        } finally {
            restore_error_handler();
        }

        return $warnings;
    }
}
