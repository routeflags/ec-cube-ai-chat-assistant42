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
 * - クエリ正規化・スクリプト分割（重複除去 → 上限 8）・AND→OR（トークン 8 個以下）
 * - 新検索の候補 0 件での原文キーワードフォールバック（全角商品名の救済）
 * - `%` / `_` のリテラル扱い、7〜8 語でも OR し、9 語目以降は切り捨てること
 * - 候補内 BM25（b=1.0）＋一致トークン・前方一致ボーナスの関連性順と
 *   update_date / id のタイブレーク、複数規格でも重複 ID なし
 * - `keyword=''`・`limit` / `offset`（2,000 超で従来順）・カテゴリ・公開状態・除外ポリシー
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

    /**
     * 全角で登録された商品名は新検索（クエリ側だけ NFKC）では届かないが、
     * 候補 0 件のときに原文キーワードの従来検索へフォールバックして救う。
     */
    public function testFullwidthProductNameFallsBackToLegacySearch(): void
    {
        $this->seedProduct(1, 'ＡＢＣジュース', ['code' => 'FW-1']);
        $repo = $this->createRepository();

        $this->assertSame(['ＡＢＣジュース'], $this->searchNames($repo, 'ＡＢＣ'));
    }

    public function testFullwidthQueryMatchesHalfwidthProductNameInNewSearch(): void
    {
        $this->seedProduct(1, 'ABCジュース', ['code' => 'HW-1']);
        $repo = $this->createRepository();

        $this->assertSame(['ABCジュース'], $this->searchNames($repo, 'ＡＢＣ'));
    }

    public function testNonexistentProductNameQueryReturnsEmpty(): void
    {
        $this->seedProduct(1, 'りんご');
        $repo = $this->createRepository();

        $this->assertSame([], $repo->search('存在しない商品名XYZ123'));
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

    /**
     * 重複トークンは除去してから上限 8・OR 上限 8 を判定する。
     * 6 回のりんご + ジュースは実質 2 語なので OR に切り替わる。
     */
    public function testDuplicateTokensAreDedupedBeforeOrFallbackThreshold(): void
    {
        $this->seedProduct(1, 'りんご');
        $this->seedProduct(2, 'ジュース');
        $repo = $this->createRepository();

        $names = $this->searchNames($repo, 'りんご りんご りんご りんご りんご りんご ジュース');
        sort($names);

        $this->assertSame(['りんご', 'ジュース'], $names);
    }

    /**
     * 7 語・8 語のクエリでも、AND が 0 件なら OR で見つかる（OR 上限 8）。
     */
    public function testSevenAndEightTokensFallBackToOr(): void
    {
        $tokens = ['あ', 'い', 'う', 'え', 'お', 'か', 'き', 'く'];
        foreach ($tokens as $index => $token) {
            $this->seedProduct($index + 1, $token);
        }
        $normalizer = new ProductSearchNormalizer();
        $repo = $this->createRepository();

        $seven = $tokens[0] . ' ' . $tokens[1] . ' ' . $tokens[2] . ' ' . $tokens[3]
            . ' ' . $tokens[4] . ' ' . $tokens[5] . ' ' . $tokens[6];
        $this->assertCount(7, $normalizer->tokenizeQuery($seven));
        $sevenNames = $this->searchNames($repo, $seven);
        sort($sevenNames);
        $this->assertSame(array_slice($tokens, 0, 7), $sevenNames);

        $eight = $seven . ' ' . $tokens[7];
        $this->assertCount(8, $normalizer->tokenizeQuery($eight));
        $eightNames = $this->searchNames($repo, $eight);
        sort($eightNames);
        $this->assertSame($tokens, $eightNames);
    }

    /**
     * 9 語目以降のトークンは SQL にも OR にも使わない（上限 8）。
     */
    public function testNinthTokenIsDroppedFromOrFallback(): void
    {
        $tokens = ['あ', 'い', 'う', 'え', 'お', 'か', 'き', 'く', 'け'];
        foreach ($tokens as $index => $token) {
            $this->seedProduct($index + 1, $token);
        }
        $repo = $this->createRepository();

        $names = $this->searchNames($repo, implode(' ', $tokens));
        sort($names);
        $this->assertSame(array_slice($tokens, 0, 8), $names);
        $this->assertNotContains('け', $names);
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

    /**
     * 前方一致ボーナス: name が正規化済みクエリで始まる候補が、
     * BM25 が同点なら更新日時が古くても上位になる。
     *
     * `x ab_cd` と `ab_cd x` は BM25 の文書項（x / ab / cd / sku-k）が同じで、
     * 一致トークン数も 1 で並ぶ。前方一致の有無だけが順位を変える。
     */
    public function testPrefixMatchBonusRanksCandidateHigher(): void
    {
        $this->seedProduct(1, 'x ab_cd', ['code' => 'SKU-K', 'update_date' => '2026-12-03 00:00:00']);
        $this->seedProduct(2, 'ab_cd x', ['code' => 'SKU-K', 'update_date' => '2026-12-01 00:00:00']);
        $repo = $this->createRepository();

        $this->assertSame([2, 1], $this->searchIds($repo, 'ab_cd'));
    }

    /**
     * 一致トークン数ボーナス: name に含まれるクエリトークンが多い候補が上位になる。
     *
     * 3 語目 `zz` は AND を 0 件にして OR 経路に載せるためのもので、どの商品にも当たらない。
     * `ab_cd` と `ab cd` は BM25 の文書項が同じなので、一致トークン数（2 対 1）の差だけで
     * 更新日時が新しい id=2 を抜く。
     */
    public function testMatchedTokenBonusRanksCandidateHigher(): void
    {
        $this->seedProduct(1, 'ab_cd', ['code' => 'SKU-K', 'update_date' => '2026-12-01 00:00:00']);
        $this->seedProduct(2, 'ab cd', ['code' => 'SKU-K', 'update_date' => '2026-12-03 00:00:00']);
        $repo = $this->createRepository();

        $this->assertSame([1, 2], $this->searchIds($repo, 'ab_cd cd zz'));
    }

    /**
     * 複数規格の商品でも、候補内 BM25 と詳細行の重複で同じ商品 ID を 2 回返さない。
     */
    public function testMultipleClassesReturnSingleRowPerProduct(): void
    {
        $this->seedProduct(1, 'りんご', ['code' => 'APPLE-1']);
        // 価格・在庫が異なる 2 つ目の規格。詳細クエリはこの商品に 2 行返す。
        $this->connection->insert('dtb_product_class', [
            'id' => 2,
            'product_id' => 1,
            'product_code' => 'APPLE-1-L',
            'price02' => 1500,
            'visible' => true,
            'stock_unlimited' => false,
        ], [
            'visible' => \Doctrine\DBAL\ParameterType::BOOLEAN,
            'stock_unlimited' => \Doctrine\DBAL\ParameterType::BOOLEAN,
        ]);
        $this->connection->insert('dtb_product_stock', ['product_class_id' => 2, 'stock' => 2]);
        $repo = $this->createRepository();

        $rows = $repo->search('りんご');

        $this->assertCount(1, $rows);
        $this->assertSame([1], array_map('intval', array_column($rows, 'id')));
    }

    /**
     * 複数規格の代表行は在庫あり優先・低価格優先で決まり、DB の行順に依存しない。
     *
     * 最安の規格（800 円）が在庫 0 でも、それを代表にして在庫なしと見せない。
     */
    public function testMultipleClassesPickInStockLowestPriceAsRepresentative(): void
    {
        // 在庫 0 の最安規格
        $this->seedProduct(1, 'りんご', ['price' => 800, 'stock' => 0, 'code' => 'APPLE-1']);
        // 在庫ありで高い規格
        $this->connection->insert('dtb_product_class', [
            'id' => 2,
            'product_id' => 1,
            'product_code' => 'APPLE-1-M',
            'price02' => 1500,
            'visible' => true,
            'stock_unlimited' => false,
        ], [
            'visible' => \Doctrine\DBAL\ParameterType::BOOLEAN,
            'stock_unlimited' => \Doctrine\DBAL\ParameterType::BOOLEAN,
        ]);
        $this->connection->insert('dtb_product_stock', ['product_class_id' => 2, 'stock' => 2]);
        // 在庫ありで最安の規格
        $this->connection->insert('dtb_product_class', [
            'id' => 3,
            'product_id' => 1,
            'product_code' => 'APPLE-1-S',
            'price02' => 1000,
            'visible' => true,
            'stock_unlimited' => false,
        ], [
            'visible' => \Doctrine\DBAL\ParameterType::BOOLEAN,
            'stock_unlimited' => \Doctrine\DBAL\ParameterType::BOOLEAN,
        ]);
        $this->connection->insert('dtb_product_stock', ['product_class_id' => 3, 'stock' => 5]);
        $repo = $this->createRepository();

        $rows = $repo->search('りんご');

        $this->assertCount(1, $rows);
        $this->assertSame(1, (int) $rows[0]['id']);
        $this->assertSame(1000, (int) $rows[0]['price']);
        $this->assertSame(5, (int) $rows[0]['stock']);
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
        $this->seedDeepOffsetCorpus(2010);
        $repo = $this->createRepository();

        // 先頭は関連性順（短い完全一致の id=1 が最古でも 1 番目）。
        $this->assertSame([1], $this->searchIds($repo, 'りんご', null, 1, 0));

        // offset + limit = 2000 は新検索の上限内（候補 2,000 件を BM25 で次序）。
        $this->assertSame(
            [21, 20, 19, 18, 17, 16, 15, 14, 13, 12],
            $this->searchIds($repo, 'りんご', null, 10, 1990)
        );

        // offset + limit > 2000 は候補上限を超えるため、従来の任意順
        // （update_date DESC, id DESC）のページングへ戻す。
        $this->assertSame(
            [10, 9, 8, 7, 6, 5, 4, 3, 2, 1],
            $this->searchIds($repo, 'りんご', null, 10, 2000)
        );
    }

    /**
     * 深い offset のテスト用に 2,000 件超の商品と規格を一括投入する。
     *
     * id=1 は古い更新日時で短い商品名（BM25 で先頭）、id>=2 は同じ長い商品名で
     * 更新日時を id 順に進める。詳細クエリが使う列だけを埋め、件数分のクエリを
     * 1 回あたり 100 行の一括 INSERT にまとめる。
     */
    private function seedDeepOffsetCorpus(int $count): void
    {
        $baseTime = strtotime('2026-01-01 00:00:00 UTC');
        $this->connection->beginTransaction();
        try {
            for ($start = 1; $start <= $count; $start += 100) {
                $end = min($count, $start + 99);
                $productValues = [];
                $productParams = [];
                $classValues = [];
                $classParams = [];
                for ($i = $start; $i <= $end; $i++) {
                    $name = $i === 1 ? 'りんご' : 'りんご 大容量 送料無料 ギフト';
                    $date = $i === 1
                        ? '2000-01-01 00:00:00'
                        : gmdate('Y-m-d H:i:s', $baseTime + $i);
                    $productValues[] = '(?, ?, ?, ?, ?, ?)';
                    array_push($productParams, $i, $name, null, $name . 'の説明', $date, 1);
                    $classValues[] = '(?, ?, ?, ?, ?, ?)';
                    array_push($classParams, $i, $i, 'SKU-' . $i, 1000, 1, 0);
                }
                $this->connection->executeStatement(
                    'INSERT INTO dtb_product'
                    . ' (id, name, search_word, description_list, update_date, product_status_id)'
                    . ' VALUES ' . implode(', ', $productValues),
                    $productParams
                );
                $this->connection->executeStatement(
                    'INSERT INTO dtb_product_class'
                    . ' (id, product_id, product_code, price02, visible, stock_unlimited)'
                    . ' VALUES ' . implode(', ', $classValues),
                    $classParams
                );
            }
            $this->connection->commit();
        } catch (\Throwable $e) {
            $this->connection->rollBack();
            throw $e;
        }
    }
}
