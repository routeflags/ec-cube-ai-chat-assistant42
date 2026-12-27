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

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Eccube\Entity\Master\SaleType;
use Eccube\Entity\Product;
use Eccube\Entity\ProductClass;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Service\ProductExclusionPolicy;

/**
 * 商品・カテゴリの除外判定（#41・G11）。
 *
 * - 除外カテゴリは子孫カテゴリも含めて展開する
 * - カタログは除外カテゴリだけを除外し、ダウンロード商品は除外しない
 * - 注文は除外カテゴリに加えて、販売種別名がダウンロードを表す商品を除外する（既定: 有効）
 */
class ProductExclusionPolicyTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE dtb_category (id INTEGER PRIMARY KEY, category_name VARCHAR(255) NOT NULL, parent_category_id INTEGER NULL, sort_no INTEGER NOT NULL DEFAULT 0)');
        $this->connection->executeStatement('CREATE TABLE dtb_product_category (product_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE dtb_product_class (id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL, sale_type_id INTEGER NULL)');
        $this->connection->executeStatement('CREATE TABLE mtb_sale_type (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL)');

        $this->connection->insert('dtb_category', ['id' => 1, 'category_name' => '食品', 'parent_category_id' => null, 'sort_no' => 1]);
        $this->connection->insert('dtb_category', ['id' => 2, 'category_name' => '菓子', 'parent_category_id' => 1, 'sort_no' => 2]);
        $this->connection->insert('dtb_category', ['id' => 3, 'category_name' => '飲料', 'parent_category_id' => null, 'sort_no' => 3]);
        $this->connection->insert('dtb_category', ['id' => 4, 'category_name' => 'ゼロ件', 'parent_category_id' => 3, 'sort_no' => 4]);

        $this->connection->insert('mtb_sale_type', ['id' => 1, 'name' => '通常商品']);
        $this->connection->insert('mtb_sale_type', ['id' => 2, 'name' => 'ダウンロード商品']);

        // 100: 菓子（子カテゴリ）・通常商品 / 200: 飲料・ダウンロード商品 / 300: カテゴリなし・通常商品
        $this->connection->insert('dtb_product_class', ['id' => 1, 'product_id' => 100, 'sale_type_id' => 1]);
        $this->connection->insert('dtb_product_class', ['id' => 2, 'product_id' => 200, 'sale_type_id' => 2]);
        $this->connection->insert('dtb_product_class', ['id' => 3, 'product_id' => 300, 'sale_type_id' => 1]);
        $this->connection->insert('dtb_product_category', ['product_id' => 100, 'category_id' => 2]);
        $this->connection->insert('dtb_product_category', ['product_id' => 200, 'category_id' => 3]);
    }

    private function policy(?array $excludedIds = null, ?int $excludeDownload = null): ProductExclusionPolicy
    {
        $config = new Config();
        if ($excludedIds !== null) {
            $config->setMcpExcludedCategoryIds($excludedIds);
        }
        if ($excludeDownload !== null) {
            $config->setMcpExcludeDownloadProducts($excludeDownload);
        }
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return new ProductExclusionPolicy($repository);
    }

    public function testDefaultsWithoutConfigAreNoCategoriesAndDownloadExcluded(): void
    {
        $policy = new ProductExclusionPolicy();

        $this->assertSame([], $policy->excludedCategoryIds());
        $this->assertTrue($policy->isDownloadExclusionEnabled());
    }

    public function testConfigNormalizesExcludedCategoryIds(): void
    {
        $config = (new Config())->setMcpExcludedCategoryIds(['2', '5', 5, 0, 'x', -1]);

        $this->assertSame([2, 5], $config->getMcpExcludedCategoryIds());

        $config->setMcpExcludedCategoryIds('4, 3 3');
        $this->assertSame([3, 4], $config->getMcpExcludedCategoryIds());

        $config->setMcpExcludedCategoryIds([]);
        $this->assertSame([], $config->getMcpExcludedCategoryIds());
    }

    public function testExcludedCategoryIdsIncludeDescendants(): void
    {
        $policy = $this->policy([1]);

        $this->assertSame([1, 2], $policy->excludedCategoryIdsWithDescendants($this->connection));
        $this->assertSame([100], $policy->excludedCatalogProductIds($this->connection));
        $this->assertTrue($policy->isCatalogProductExcluded($this->connection, 100));
        $this->assertFalse($policy->isCatalogProductExcluded($this->connection, 200));
        $this->assertFalse($policy->isCatalogProductExcluded($this->connection, 300));
    }

    public function testCatalogDoesNotExcludeDownloadProducts(): void
    {
        $policy = $this->policy([]);

        // 200 はダウンロード商品だが、カタログからは除外しない
        $this->assertSame([], $policy->excludedCatalogProductIds($this->connection));
        $this->assertFalse($policy->isCatalogProductExcluded($this->connection, 200));
    }

    public function testOrderExcludesDownloadProductByIdAndSaleType(): void
    {
        $policy = $this->policy([]);

        $downloadClass = $this->productClassMock(200, 'ダウンロード商品');
        $this->assertTrue($policy->isOrderProductClassExcluded($downloadClass, $this->connection));
        $this->assertTrue($policy->isOrderProductClassExcluded($downloadClass), 'DB なしでも販売種別名で判定する');

        $normalClass = $this->productClassMock(100, '通常商品');
        $this->assertFalse($policy->isOrderProductClassExcluded($normalClass, $this->connection));
        $this->assertFalse($policy->isOrderProductClassExcluded($normalClass));
    }

    public function testOrderDownloadExclusionCanBeDisabled(): void
    {
        $policy = $this->policy([], 0);
        $downloadClass = $this->productClassMock(200, 'ダウンロード商品');

        $this->assertFalse($policy->isDownloadExclusionEnabled());
        $this->assertFalse($policy->isOrderProductClassExcluded($downloadClass, $this->connection));
        $this->assertFalse($policy->isOrderProductClassExcluded($downloadClass));
    }

    public function testOrderExcludesProductInExcludedCategory(): void
    {
        $policy = $this->policy([1]);

        $this->assertTrue($policy->isOrderProductClassExcluded(
            $this->productClassMock(100, '通常商品'),
            $this->connection
        ));
        $this->assertFalse($policy->isOrderProductClassExcluded(
            $this->productClassMock(300, '通常商品'),
            $this->connection
        ));
    }

    public function testOrderFallsBackToProductCategoryEntities(): void
    {
        $policy = $this->policy([2]);
        $category = new class {
            public function getId(): int
            {
                return 2;
            }
        };
        $link = new class ($category) {
            public function __construct(private object $category)
            {
            }

            public function getCategory(): object
            {
                return $this->category;
            }
        };
        $product = $this->createMock(Product::class);
        $product->method('getProductCategories')->willReturn([$link]);
        $productClass = $this->createMock(ProductClass::class);
        $productClass->method('getProduct')->willReturn($product);
        $productClass->method('getSaleType')->willReturn($this->saleTypeMock('通常商品'));

        $this->assertTrue($policy->isOrderProductClassExcluded($productClass));
    }

    public function testDownloadSaleTypeNameDetection(): void
    {
        $this->assertTrue(ProductExclusionPolicy::isDownloadSaleTypeName('ダウンロード商品'));
        $this->assertTrue(ProductExclusionPolicy::isDownloadSaleTypeName('Digital Download'));
        $this->assertFalse(ProductExclusionPolicy::isDownloadSaleTypeName('通常商品'));
        $this->assertFalse(ProductExclusionPolicy::isDownloadSaleTypeName(''));
    }

    public function testCategoryChoicesReturnIdAndNameInSortOrder(): void
    {
        $choices = $this->policy([])->categoryChoices($this->connection);

        $this->assertSame([
            ['id' => 1, 'name' => '食品'],
            ['id' => 2, 'name' => '菓子'],
            ['id' => 3, 'name' => '飲料'],
            ['id' => 4, 'name' => 'ゼロ件'],
        ], $choices);
    }

    private function productClassMock(int $productId, string $saleTypeName): ProductClass
    {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn($productId);
        $productClass = $this->createMock(ProductClass::class);
        $productClass->method('getProduct')->willReturn($product);
        $productClass->method('getSaleType')->willReturn($this->saleTypeMock($saleTypeName));

        return $productClass;
    }

    private function saleTypeMock(string $name): SaleType
    {
        $saleType = $this->createMock(SaleType::class);
        $saleType->method('getName')->willReturn($name);

        return $saleType;
    }
}
