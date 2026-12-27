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

namespace Plugin\AiChatAssistant42\Tests\Unit\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\ProductExclusionPolicy;

/**
 * 除外カテゴリの商品がカタログ 7 ツールの結果から消えること（#41・G11）。
 *
 * EC-CUBE 本体を入れずに SQLite の最小スキーマでリポジトリの SQL を検証する。
 * 除外カテゴリの子孫カテゴリに属する商品も除外される。
 */
class ProductRepositoryExclusionTest extends TestCase
{
    private Connection $connection;
    private ProductRepository $repository;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->connection->executeStatement('CREATE TABLE dtb_product (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL, search_word TEXT NULL, description_list TEXT NULL, create_date TIMESTAMP NULL, update_date TIMESTAMP NULL, product_status_id INT NOT NULL DEFAULT 1)');
        $this->connection->executeStatement('CREATE TABLE dtb_product_class (id INTEGER PRIMARY KEY, product_id INT NOT NULL, product_code VARCHAR(255) NULL, price02 DECIMAL(12,2) NULL, visible BOOLEAN NOT NULL DEFAULT TRUE, stock_unlimited BOOLEAN NOT NULL DEFAULT FALSE, class_category_id1 INT NULL, class_category_id2 INT NULL)');
        $this->connection->executeStatement('CREATE TABLE dtb_product_stock (product_class_id INT NOT NULL PRIMARY KEY, stock INT NULL)');
        $this->connection->executeStatement('CREATE TABLE dtb_product_category (product_id INT NOT NULL, category_id INT NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE dtb_category (id INTEGER PRIMARY KEY, category_name VARCHAR(255) NOT NULL, hierarchy INT NOT NULL DEFAULT 1, parent_category_id INT NULL, sort_no INT NOT NULL DEFAULT 0)');
        $this->connection->executeStatement('CREATE TABLE dtb_tag (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL, sort_no INT NOT NULL DEFAULT 0)');
        $this->connection->executeStatement('CREATE TABLE dtb_product_tag (product_id INT NOT NULL, tag_id INT NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE dtb_product_image (id INTEGER PRIMARY KEY, product_id INT NOT NULL, file_name VARCHAR(255) NOT NULL, sort_no INT NOT NULL DEFAULT 0)');
        $this->connection->executeStatement('CREATE TABLE dtb_class_category (id INTEGER PRIMARY KEY, name VARCHAR(255) NOT NULL)');

        $this->connection->insert('dtb_category', ['id' => 10, 'category_name' => '禁止カテゴリ', 'hierarchy' => 1, 'parent_category_id' => null, 'sort_no' => 1]);
        $this->connection->insert('dtb_category', ['id' => 11, 'category_name' => '禁止カテゴリ子', 'hierarchy' => 2, 'parent_category_id' => 10, 'sort_no' => 2]);
        $this->connection->insert('dtb_category', ['id' => 20, 'category_name' => '通常カテゴリ', 'hierarchy' => 1, 'parent_category_id' => null, 'sort_no' => 3]);
        $this->connection->insert('dtb_tag', ['id' => 200, 'name' => '共用タグ', 'sort_no' => 1]);
        $this->connection->insert('dtb_tag', ['id' => 201, 'name' => '除外専用タグ', 'sort_no' => 2]);

        // A: 通常 / B: 除外カテゴリ（子）・除外専用タグ / C: 除外カテゴリ（子）・共用タグ / D: 通常
        $this->seedProduct(1, '通常商品A', 20, 200);
        $this->seedProduct(2, '禁止商品B', 11, 201);
        $this->seedProduct(3, '禁止商品C', 11, 200);
        $this->seedProduct(4, '通常商品D', 20, null);

        $config = (new Config())->setMcpExcludedCategoryIds([10]);
        $configRepository = $this->createMock(ConfigRepository::class);
        $configRepository->method('get')->willReturn($config);
        $policy = new ProductExclusionPolicy($configRepository);

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);
        $registry = $this->createMock(ManagerRegistry::class);

        $this->repository = new ProductRepository($registry, $entityManager, null, null, null, $policy);
    }

    private function seedProduct(int $id, string $name, int $categoryId, ?int $tagId): void
    {
        $this->connection->insert('dtb_product', [
            'id' => $id,
            'name' => $name,
            'search_word' => $name,
            'description_list' => $name,
            'update_date' => '2026-12-27 00:00:00',
            'product_status_id' => 1,
        ]);
        $this->connection->insert('dtb_product_class', [
            'id' => $id,
            'product_id' => $id,
            'product_code' => 'SKU-' . $id,
            'price02' => 1000,
            'visible' => true,
            'stock_unlimited' => false,
        ], ['visible' => \Doctrine\DBAL\ParameterType::BOOLEAN, 'stock_unlimited' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
        $this->connection->insert('dtb_product_stock', ['product_class_id' => $id, 'stock' => 5]);
        $this->connection->insert('dtb_product_category', ['product_id' => $id, 'category_id' => $categoryId]);
        if ($tagId !== null) {
            $this->connection->insert('dtb_product_tag', ['product_id' => $id, 'tag_id' => $tagId]);
        }
    }

    public function testSearchExcludesProductsInExcludedCategoryAndDescendants(): void
    {
        $names = array_column($this->repository->search(''), 'name');

        $this->assertSame(['通常商品D', '通常商品A'], $names);
        $this->assertSame([], $this->repository->search('禁止'));
    }

    public function testGetDetailReturnsNullForExcludedProduct(): void
    {
        $this->assertNull($this->repository->getDetail(2));
        $this->assertNull($this->repository->getDetail(3));
        $detail = $this->repository->getDetail(1);
        $this->assertNotNull($detail);
        $this->assertSame('通常商品A', $detail['name']);
    }

    public function testGetStockReturnsEmptyForExcludedProduct(): void
    {
        $this->assertSame([], $this->repository->getStock(2));
        $this->assertNotEmpty($this->repository->getStock(1));
    }

    public function testGetCategoryProductsExcludesProductsForExcludedCategory(): void
    {
        $this->assertSame([], $this->repository->getCategoryProducts(10));
        $this->assertSame([], $this->repository->getCategoryProducts(11));
        $names = array_column($this->repository->getCategoryProducts(20), 'name');
        $this->assertSame(['通常商品D', '通常商品A'], $names);
    }

    public function testGetCategoriesHidesExcludedCategoryAndDescendants(): void
    {
        $roots = $this->repository->getCategories();
        $this->assertSame(['通常カテゴリ'], array_column($roots, 'name'));
        $this->assertSame([], $this->repository->getCategories(10));
    }

    public function testGetTagsHidesTagsAttachedOnlyToExcludedProducts(): void
    {
        $names = array_column($this->repository->getTags(), 'name');

        $this->assertSame(['共用タグ'], $names, '共用タグは通常商品にも付くので残す');
    }

    public function testSearchByTagExcludesProductsInExcludedCategory(): void
    {
        $names = array_column($this->repository->searchByTag(200), 'name');

        $this->assertSame(['通常商品A'], $names);
    }

    public function testWithoutPolicyExistingBehaviourIsUnchanged(): void
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);
        $repo = new ProductRepository($this->createMock(ManagerRegistry::class), $entityManager);

        $this->assertCount(4, $repo->search(''));
        $this->assertNotNull($repo->getDetail(2));
        $this->assertCount(2, $repo->getCategories());
    }
}
