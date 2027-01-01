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
use Plugin\AiChatAssistant42\Service\ProductSearchNormalizer;

/**
 * 商品検索（案 B）の挙動を SQLite の最小スキーマで固定する。
 *
 * - クエリ正規化・スクリプト分割・AND→OR（トークン 6 個以下）
 * - `%` / `_` のリテラル扱い、トークン 7 個以上で OR しないこと
 * - 候補内 BM25 の関連性順と update_date / id のタイブレーク
 * - `keyword=''`・`limit` / `offset`・カテゴリ・公開状態・除外ポリシー
 */
class ProductRepositorySearchTest extends TestCase
{
    private Connection $connection;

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

        $this->connection->insert('dtb_category', ['id' => 10, 'category_name' => '食品', 'hierarchy' => 1, 'parent_category_id' => null, 'sort_no' => 1]);
        $this->connection->insert('dtb_category', ['id' => 11, 'category_name' => '菓子', 'hierarchy' => 2, 'parent_category_id' => 10, 'sort_no' => 2]);
        $this->connection->insert('dtb_category', ['id' => 20, 'category_name' => '飲料', 'hierarchy' => 1, 'parent_category_id' => null, 'sort_no' => 3]);
    }

    private function createRepository(?ProductExclusionPolicy $policy = null): ProductRepository
    {
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getConnection')->willReturn($this->connection);

        return new ProductRepository(
            $this->createMock(ManagerRegistry::class),
            $entityManager,
            null,
            null,
            null,
            $policy
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function seedProduct(int $id, string $name, array $options = []): void
    {
        $date = $options['update_date'] ?? '2026-12-01 00:00:00';
        $this->connection->insert('dtb_product', [
            'id' => $id,
            'name' => $name,
            'search_word' => $options['search_word'] ?? null,
            'description_list' => $name . 'の説明',
            'update_date' => $date,
            'product_status_id' => $options['status'] ?? 1,
        ]);
        $this->connection->insert('dtb_product_class', [
            'id' => $id,
            'product_id' => $id,
            'product_code' => $options['code'] ?? ('SKU-' . $id),
            'price02' => $options['price'] ?? 1000,
            'visible' => $options['visible'] ?? true,
            'stock_unlimited' => $options['stock_unlimited'] ?? false,
        ], ['visible' => \Doctrine\DBAL\ParameterType::BOOLEAN, 'stock_unlimited' => \Doctrine\DBAL\ParameterType::BOOLEAN]);
        $this->connection->insert('dtb_product_stock', ['product_class_id' => $id, 'stock' => $options['stock'] ?? 5]);
        $this->connection->insert('dtb_product_category', [
            'product_id' => $id,
            'category_id' => $options['category_id'] ?? 20,
        ]);
    }

    /**
     * @return list<string>
     */
    private function searchNames(ProductRepository $repo, string $keyword, ?int $categoryId = null, int $limit = 20, int $offset = 0): array
    {
        return array_column($repo->search($keyword, $categoryId, $limit, $offset), 'name');
    }

    /**
     * @return list<int>
     */
    private function searchIds(ProductRepository $repo, string $keyword, ?int $categoryId = null, int $limit = 20, int $offset = 0): array
    {
        return array_map('intval', array_column($repo->search($keyword, $categoryId, $limit, $offset), 'id'));
    }

    public function testEmptyAndBlankKeywordReturnAllInLegacyOrder(): void
    {
        $this->seedProduct(1, '通常A', ['update_date' => '2026-12-01 00:00:00']);
        $this->seedProduct(2, '通常B', ['update_date' => '2026-12-03 00:00:00']);
        $this->seedProduct(3, '通常C', ['update_date' => '2026-12-02 00:00:00']);
        $repo = $this->createRepository();

        $this->assertSame(['通常B', '通常C', '通常A'], $this->searchNames($repo, ''));
        $this->assertSame(['通常B', '通常C', '通常A'], $this->searchNames($repo, '   '));
        $this->assertSame(['通常B', '通常C'], $this->searchNames($repo, '', null, 2));
        $this->assertSame(['通常C', '通常A'], $this->searchNames($repo, '', null, 2, 1));
    }

    public function testSingleTokenMatchesNameSearchWordAndCode(): void
    {
        $this->seedProduct(1, 'りんご果汁', ['search_word' => 'APPLE 果実', 'code' => 'apple-001']);
        $this->seedProduct(2, 'みかん', ['search_word' => 'ORANGE', 'code' => 'orange-002']);
        $this->seedProduct(3, 'ぶどう', ['code' => 'SKU-777']);
        $repo = $this->createRepository();

        $this->assertSame(['りんご果汁'], $this->searchNames($repo, 'りんご'));
        $this->assertSame(['りんご果汁'], $this->searchNames($repo, 'apple'));
        $this->assertSame(['みかん'], $this->searchNames($repo, 'orange'));
        $this->assertSame(['ぶどう'], $this->searchNames($repo, '777'));
    }

    public function testFullwidthAndCaseAreNormalizedOnQuerySide(): void
    {
        $this->seedProduct(1, 'ABCジュース', ['code' => 'TEST-1']);
        $repo = $this->createRepository();

        $this->assertSame(['ABCジュース'], $this->searchNames($repo, 'ａｂｃ'));
        $this->assertSame(['ABCジュース'], $this->searchNames($repo, '  abc   ジュース  '));
        $this->assertSame(['ABCジュース'], $this->searchNames($repo, 'ＴＥＳＴ'));
    }

    public function testMultipleTokensUseAnd(): void
    {
        $this->seedProduct(1, 'りんごジュース');
        $this->seedProduct(2, 'りんご');
        $this->seedProduct(3, 'ジュース');
        $repo = $this->createRepository();

        $this->assertSame(['りんごジュース'], $this->searchNames($repo, 'りんご ジュース'));
    }

    public function testAndZeroHitsFallsBackToOrWhenTokensAtMostSix(): void
    {
        $this->seedProduct(1, 'りんご');
        $this->seedProduct(2, 'ジュース');
        $repo = $this->createRepository();

        $names = $this->searchNames($repo, 'りんご ジュース');
        sort($names);

        $this->assertSame(['りんご', 'ジュース'], $names);
    }

    public function testSevenTokensReturnEmptyWithoutOrFallback(): void
    {
        $tokens = ['あ', 'い', 'う', 'え', 'お', 'か', 'き'];
        foreach ($tokens as $index => $token) {
            $this->seedProduct($index + 1, $token);
        }
        $this->assertCount(7, (new ProductSearchNormalizer())->tokenizeQuery(implode(' ', $tokens)));
        $repo = $this->createRepository();

        $this->assertSame([], $repo->search(implode(' ', $tokens)));
    }

    public function testLiteralPercentAndUnderscore(): void
    {
        $this->seedProduct(1, '100%ジュース');
        $this->seedProduct(2, '100Xジュース');
        $this->seedProduct(3, 'a_bナッツ');
        $this->seedProduct(4, 'aXbナッツ');
        $repo = $this->createRepository();

        $this->assertSame(['100%ジュース'], $this->searchNames($repo, '100%'));
        $this->assertSame(['a_bナッツ'], $this->searchNames($repo, 'a_b'));
    }

    public function testBm25RanksRelevantProductAheadOfNewerProduct(): void
    {
        $this->seedProduct(1, 'コーヒー', [
            'code' => 'C-1',
            'update_date' => '2026-12-01 00:00:00',
        ]);
        $this->seedProduct(2, 'コーヒー豆 お徳用 大容量 送料無料 ドリップバッグ', [
            'code' => 'C-2',
            'update_date' => '2026-12-03 00:00:00',
        ]);
        $repo = $this->createRepository();

        $this->assertSame(
            ['コーヒー', 'コーヒー豆 お徳用 大容量 送料無料 ドリップバッグ'],
            $this->searchNames($repo, 'コーヒー')
        );
    }

    public function testEqualScoresFallBackToUpdateDateDescThenIdDesc(): void
    {
        $this->seedProduct(10, 'ナッツ', ['search_word' => 'ナッツ', 'code' => 'NUTS', 'update_date' => '2026-12-02 00:00:00']);
        $this->seedProduct(11, 'ナッツ', ['search_word' => 'ナッツ', 'code' => 'NUTS', 'update_date' => '2026-12-03 00:00:00']);
        $this->seedProduct(12, 'ナッツ', ['search_word' => 'ナッツ', 'code' => 'NUTS', 'update_date' => '2026-12-03 00:00:00']);
        $repo = $this->createRepository();

        $this->assertSame([12, 11, 10], $this->searchIds($repo, 'ナッツ'));
    }

    public function testLimitAndOffsetApplyToRankedOrder(): void
    {
        $this->seedProduct(1, 'ナッツ', ['update_date' => '2026-12-01 00:00:00']);
        $this->seedProduct(2, 'ナッツ', ['update_date' => '2026-12-02 00:00:00']);
        $this->seedProduct(3, 'ナッツ', ['update_date' => '2026-12-03 00:00:00']);
        $repo = $this->createRepository();

        $this->assertSame([3], $this->searchIds($repo, 'ナッツ', null, 1, 0));
        $this->assertSame([2], $this->searchIds($repo, 'ナッツ', null, 1, 1));
        $this->assertSame([3, 2], $this->searchIds($repo, 'ナッツ', null, 2, 0));
        $this->assertSame([], $this->searchIds($repo, 'ナッツ', null, 0, 0));
    }

    public function testLimitIsClampedTo100(): void
    {
        for ($i = 1; $i <= 105; $i++) {
            $this->seedProduct($i, 'Item ' . $i);
        }
        $repo = $this->createRepository();

        $this->assertCount(100, $repo->search('item', null, 1000, 0));
    }

    public function testSymbolOnlyKeywordFallsBackToWholeQueryLike(): void
    {
        $this->seedProduct(1, 'セール!!!');
        $this->seedProduct(2, 'セール');
        $repo = $this->createRepository();

        $this->assertSame(['セール!!!'], $this->searchNames($repo, '!!!'));
    }

    public function testKeywordSearchKeepsVisibilityStatusAndExclusionFiltering(): void
    {
        $this->seedProduct(1, 'りんご 通常', ['category_id' => 20]);
        $this->seedProduct(2, 'りんご 禁止', ['category_id' => 11]);
        $this->seedProduct(3, 'りんご 非表示', ['category_id' => 20, 'visible' => false]);
        $this->seedProduct(4, 'りんご 下書き', ['category_id' => 20, 'status' => 2]);
        $this->seedProduct(5, 'りんご 通常2', ['category_id' => 20]);

        $config = (new Config())->setMcpExcludedCategoryIds([10]);
        $configRepository = $this->createMock(ConfigRepository::class);
        $configRepository->method('get')->willReturn($config);
        $repo = $this->createRepository(new ProductExclusionPolicy($configRepository));

        $ids = $this->searchIds($repo, 'りんご');
        sort($ids);
        $this->assertSame([1, 5], $ids);
        $this->assertSame([], $repo->search('禁止'));
    }

    public function testCategoryFilterAppliesToKeywordSearch(): void
    {
        $this->seedProduct(1, 'りんご 食品', ['category_id' => 10]);
        $this->seedProduct(2, 'りんご 飲料', ['category_id' => 20]);
        $repo = $this->createRepository();

        $this->assertSame(['りんご 食品'], $this->searchNames($repo, 'りんご', 10));
        $this->assertSame(['りんご 飲料'], $this->searchNames($repo, 'りんご', 20));
    }

    public function testDeepOffsetBeyondCandidateLimitFallsBackToLegacy(): void
    {
        $this->seedProduct(1, 'りんご');
        $repo = $this->createRepository();

        // offset + limit > 2000 は候補上限を超えるため、従来の任意順ページングへ戻す。
        $this->assertSame([], $repo->search('りんご', null, 20, 2000));
    }
}
