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

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Master\ProductStatus;
use Eccube\Entity\Master\SaleType;
use Eccube\Entity\Product;
use Eccube\Entity\ProductClass;
use Eccube\Repository\ProductClassRepository;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Service\OrderCatalogService;
use Plugin\AiChatAssistant42\Service\OrderRejectedException;
use Plugin\AiChatAssistant42\Service\OrderToolMessages;
use Plugin\AiChatAssistant42\Service\ProductExclusionPolicy;

/**
 * prepare_order / place_order の商品除外（#41・G11）。
 *
 * - ダウンロード商品（販売種別名がダウンロード）は注文できない
 * - 除外カテゴリに属する商品（子孫カテゴリ含む）は注文できない
 * - ダウンロード商品の除外は管理画面で無効にできる
 */
class OrderCatalogExclusionTest extends TestCase
{
    /** @var array<int, ProductClass> */
    private array $productClasses = [];

    private ProductClassRepository $productClassRepository;

    protected function setUp(): void
    {
        $this->productClassRepository = $this->createMock(ProductClassRepository::class);
        $this->productClassRepository->method('find')
            ->willReturnCallback(fn (int $id) => $this->productClasses[$id] ?? null);
    }

    private function policy(array $excludedCategoryIds = [], int $excludeDownload = 1): ProductExclusionPolicy
    {
        $config = (new Config())
            ->setMcpExcludedCategoryIds($excludedCategoryIds)
            ->setMcpExcludeDownloadProducts($excludeDownload);
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return new ProductExclusionPolicy($repository);
    }

    private function givenProduct(
        int $classId,
        int $productId,
        string $productName,
        string $saleTypeName = '通常商品',
        ?array $categoryIds = null
    ): void {
        $product = $this->createMock(Product::class);
        $product->method('getId')->willReturn($productId);
        $product->method('getName')->willReturn($productName);
        $status = $this->createMock(ProductStatus::class);
        $status->method('getId')->willReturn(ProductStatus::DISPLAY_SHOW);
        $product->method('getStatus')->willReturn($status);

        if ($categoryIds !== null) {
            $links = [];
            foreach ($categoryIds as $categoryId) {
                $category = new class ($categoryId) {
                    public function __construct(private int $id)
                    {
                    }

                    public function getId(): int
                    {
                        return $this->id;
                    }
                };
                $links[] = new class ($category) {
                    public function __construct(private object $category)
                    {
                    }

                    public function getCategory(): object
                    {
                        return $this->category;
                    }
                };
            }
            $product->method('getProductCategories')->willReturn($links);
        }

        $saleType = $this->createMock(SaleType::class);
        $saleType->method('getName')->willReturn($saleTypeName);
        $saleType->method('getId')->willReturn(1);

        $productClass = $this->createMock(ProductClass::class);
        $productClass->method('getId')->willReturn($classId);
        $productClass->method('getCode')->willReturn('SKU-' . $classId);
        $productClass->method('getStock')->willReturn(10);
        $productClass->method('isStockUnlimited')->willReturn(false);
        $productClass->method('getSaleLimit')->willReturn(null);
        $productClass->method('getPrice02')->willReturn('1000');
        $productClass->method('isVisible')->willReturn(true);
        $productClass->method('getProduct')->willReturn($product);
        $productClass->method('getSaleType')->willReturn($saleType);

        $this->productClasses[$classId] = $productClass;
    }

    private function items(int $classId): array
    {
        return [['product_class_id' => $classId, 'quantity' => 1]];
    }

    public function testDownloadProductIsRejected(): void
    {
        $this->givenProduct(1, 10, 'PDFマニュアル', 'ダウンロード商品');
        $service = new OrderCatalogService($this->productClassRepository, $this->policy());

        $this->expectException(OrderRejectedException::class);
        $this->expectExceptionMessage(sprintf(OrderToolMessages::ITEM_NOT_ORDERABLE, 'PDFマニュアル'));

        $service->resolve($this->items(1));
    }

    public function testDownloadProductCanBeOrderedWhenExclusionIsDisabled(): void
    {
        $this->givenProduct(1, 10, 'PDFマニュアル', 'ダウンロード商品');
        $service = new OrderCatalogService($this->productClassRepository, $this->policy([], 0));

        $lines = $service->resolve($this->items(1));

        $this->assertCount(1, $lines);
        $this->assertSame(1, $lines[0]->productClassId());
    }

    public function testProductInExcludedCategoryIsRejected(): void
    {
        $this->givenProduct(1, 10, '対象外の商品', '通常商品', [2]);
        $service = new OrderCatalogService($this->productClassRepository, $this->policy([2]));

        $this->expectException(OrderRejectedException::class);
        $this->expectExceptionMessage(sprintf(OrderToolMessages::ITEM_NOT_ORDERABLE, '対象外の商品'));

        $service->resolve($this->items(1));
    }

    public function testProductInDescendantOfExcludedCategoryIsRejectedWithDatabase(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE dtb_category (id INTEGER PRIMARY KEY, parent_category_id INTEGER NULL)');
        $connection->executeStatement('CREATE TABLE dtb_product_category (product_id INTEGER NOT NULL, category_id INTEGER NOT NULL)');
        $connection->executeStatement('CREATE TABLE dtb_product_class (id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL, sale_type_id INTEGER NULL)');
        $connection->executeStatement('CREATE TABLE mtb_sale_type (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL)');
        $connection->insert('dtb_category', ['id' => 1, 'parent_category_id' => null]);
        $connection->insert('dtb_category', ['id' => 2, 'parent_category_id' => 1]);
        $connection->insert('dtb_product_category', ['product_id' => 10, 'category_id' => 2]);
        $connection->insert('mtb_sale_type', ['id' => 1, 'name' => '通常商品']);
        $connection->insert('dtb_product_class', ['id' => 1, 'product_id' => 10, 'sale_type_id' => 1]);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($connection);

        $this->givenProduct(1, 10, '子カテゴリの商品', '通常商品', [2]);
        $service = new OrderCatalogService(
            $this->productClassRepository,
            $this->policy([1]),
            $entityManager
        );

        $this->expectException(OrderRejectedException::class);
        $this->expectExceptionMessage(sprintf(OrderToolMessages::ITEM_NOT_ORDERABLE, '子カテゴリの商品'));

        $service->resolve($this->items(1));
    }

    public function testNormalProductIsAccepted(): void
    {
        $this->givenProduct(1, 10, '通常の商品', '通常商品', [20]);
        $service = new OrderCatalogService($this->productClassRepository, $this->policy([10]));

        $lines = $service->resolve($this->items(1));

        $this->assertCount(1, $lines);
    }
}
