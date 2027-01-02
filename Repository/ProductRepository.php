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

namespace Plugin\AiChatAssistant42\Repository;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Eccube\Repository\AbstractRepository;
use Plugin\AiChatAssistant42\Service\ProductExclusionPolicy;
use Plugin\AiChatAssistant42\Service\ProductSearchNormalizer;
use Plugin\AiChatAssistant42\Service\ProductSearchRanker;
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;
use Plugin\AiChatAssistant42\Service\ProductToolExecutor;
use Plugin\AiChatAssistant42\Service\ShopContextService;
use Plugin\AiChatAssistant42\Service\TwigPlainTextExtractor;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\RequestContext;
use InvalidArgumentException;

/**
 * AI チャットアシスタント用の商品リポジトリ。
 *
 * EC-CUBE の商品テーブル群を検索し、AI ツールから呼び出されるための
 * フラットな配列データを返す。 Doctrine の QueryBuilder を使い、
 * 全パラメータはバインドパラメータで渡す（SQL インジェクション防止）。
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class ProductRepository extends AbstractRepository
{
    /** search() の limit 上限（既存の API 仕様）。 */
    private const MAX_LIMIT = 100;
    /** 2 段階検索の候補下限（通常の limit=20 / offset=0 は 1,000 件）。 */
    private const MIN_CANDIDATE_LIMIT = 1000;
    /** 2 段階検索の候補上限。offset + limit がこれを超えたら従来の任意順へ戻す。 */
    private const MAX_CANDIDATE_LIMIT = 2000;
    /**
     * AND が 0 件のときに OR へ切り替える最大トークン数。
     *
     * クエリのトークン上限（`ProductSearchNormalizer::MAX_QUERY_TOKENS` = 8）と同じ値。
     * そのため実質“AND が 0 件なら常に OR”になる（7〜8 語のクエリでも 0 件を救う）。
     */
    private const OR_FALLBACK_MAX_TOKENS = 8;

    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TwigPlainTextExtractor $textExtractor;
    private ShopContextService $shopContextService;
    private LoggerInterface $logger;
    private ?ProductExclusionPolicy $exclusionPolicy;
    private ProductSearchNormalizer $searchNormalizer;
    private ProductSearchRanker $searchRanker;

    public function __construct(
        ManagerRegistry $registry,
        EntityManagerInterface $entityManager,
        ?TwigPlainTextExtractor $textExtractor = null,
        ?ShopContextService $shopContextService = null,
        ?LoggerInterface $logger = null,
        ?ProductExclusionPolicy $exclusionPolicy = null
    ) {
        parent::__construct($registry, \Eccube\Entity\Product::class);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        $this->exclusionPolicy = $exclusionPolicy;
        $this->textExtractor = $textExtractor ?? new TwigPlainTextExtractor();
        $this->logger = $logger ?? new NullLogger();
        // ShopContextService は EC-CUBE の DI から注入されるが、単体テスト時のフォールバックとして nullable とする
        $this->shopContextService = $shopContextService ?? $this->createFallbackShopContextService();
        $this->searchNormalizer = new ProductSearchNormalizer();
        $this->searchRanker = new ProductSearchRanker($this->searchNormalizer);
    }

    private function createFallbackShopContextService(): ShopContextService
    {
        // テスト環境や CLI で RequestStack が無い場合のフォールバック。BaseInfo 由来のショップ名/URL は使えないが、
        // 相対パス生成で最低限動作する。
        $fallbackLogger = $this->logger;

        return new ShopContextService(
            new class ($fallbackLogger) extends \Eccube\Repository\BaseInfoRepository {
                private LoggerInterface $fallbackLogger;

                public function __construct(LoggerInterface $fallbackLogger)
                {
                    $this->fallbackLogger = $fallbackLogger;
                }

                public function get($id = 1)
                {
                    // $id を検証して監査ログに残す（フォールバックでは id=1 のみが正規）
                    if ($id !== 1) {
                        $this->fallbackLogger->debug(sprintf('[AiChatAssistant42] Fallback BaseInfoRepository::get unexpected id=%s', (string) $id));
                    }

                    return new class {
                        public function getShopName()
                        {
                            return '';
                        }

                        public function getEmail01()
                        {
                            return '';
                        }

                        public function getEmail02()
                        {
                            return '';
                        }

                        public function getEmail03()
                        {
                            return '';
                        }
                    };
                }
            },
            new RequestStack(),
            new class ($fallbackLogger) implements \Symfony\Component\Routing\Generator\UrlGeneratorInterface {
                private LoggerInterface $fallbackLogger;
                private RequestContext $storedContext;

                public function __construct(LoggerInterface $fallbackLogger)
                {
                    $this->fallbackLogger = $fallbackLogger;
                    $this->storedContext = new RequestContext();
                }

                public function generate(
                    string $name,
                    array $parameters = [],
                    int $referenceType = self::ABSOLUTE_PATH
                ): string {
                    // パラメータを例外メッセージに含め、デバッグ時の原因特定を容易にする
                    $paramJson = json_encode($parameters, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    $this->fallbackLogger->debug(sprintf(
                        '[AiChatAssistant42] Fallback UrlGenerator::generate route=%s params=%s referenceType=%d',
                        $name,
                        $paramJson !== false ? $paramJson : '[]',
                        $referenceType
                    ));

                    throw new RouteNotFoundException(sprintf(
                        'Route "%s" not found (fallback generator, params: %s).',
                        $name,
                        $paramJson !== false ? $paramJson : '[]'
                    ));
                }

                public function getContext(): RequestContext
                {
                    return $this->storedContext;
                }

                public function setContext(RequestContext $context): void
                {
                    $this->storedContext = $context;
                }
            }
        );
    }

    // ================================================================
    //  ツール実装メソッド（AI からの呼び出し想定）
    // ================================================================

    /**
     * 商品をキーワード・カテゴリで検索する。
     *
     * キーワードは正規化してスクリプト境界でトークン分割し、SQL で全トークン
     * AND の候補を取得する（0 件なら 8 語以下で OR に切り替えて再検索）。
     * 候補は PHP で候補内 BM25 により再ランクし、`offset` / `limit` を適用する。
     *
     * 次の場合は従来のクエリ全体 LIKE ＋更新日時順にフォールバックする:
     * - キーワードが空・空白のみ（絞り込みなしの全件）
     * - 正規化後にトークンが無い（記号のみ等。従来のクエリ全体 LIKE）
     * - `offset + limit > 2000`（全件ページングを壊さないため任意順で返す）
     * - 新検索の候補が 0 件（AND も OR も 0 件）。
     *   クエリ側だけを NFKC するため全角で登録された商品名には届かないことがあり、
     *   原文キーワードで従来検索を試す
     *
     * 新検索は商品 ID ごとに 1 行（複数規格は在庫あり優先・低価格優先で代表を選ぶ）を返す。
     * フォールバックの従来検索は従来どおり規格ごとの行を返す。
     *
     * @param string      $keyword  検索キーワード（name / search_word / product_code を検索）
     * @param int|null    $categoryId カテゴリ ID（NULL なら全カテゴリ対象）
     * @param int         $limit    取得件数上限（最大 100）
     * @param int         $offset   オフセット（関連性順の何件目から）
     *
     * @return array<int, array{id: int, name: string, price: string|null, stock: string|null,
     *               stock_unlimited: bool, description_list: string|null, images: array<int, string>}>
     */
    public function search(string $keyword = '', ?int $categoryId = null, int $limit = 20, int $offset = 0): array
    {
        $limit = min(max(0, $limit), self::MAX_LIMIT);
        $offset = max(0, $offset);
        if ($limit <= 0) {
            return [];
        }

        $normalizedKeyword = $this->searchNormalizer->normalize($keyword);
        $tokens = $this->searchNormalizer->tokenizeQuery($keyword);
        if ($tokens === [] || $offset + $limit > self::MAX_CANDIDATE_LIMIT) {
            // 空白のみのキーワードは従来の「フィルタなし全件」と同じ扱いにする。
            $legacyKeyword = $normalizedKeyword === '' ? '' : $keyword;

            return $this->searchLegacy($legacyKeyword, $categoryId, $limit, $offset);
        }

        $candidateLimit = min(
            max(self::MIN_CANDIDATE_LIMIT, $offset + $limit),
            self::MAX_CANDIDATE_LIMIT
        );
        $candidates = $this->fetchSearchCandidates($normalizedKeyword, $tokens, $categoryId, $candidateLimit);
        if ($candidates === []) {
            // 全角で登録された商品名（`ＡＢＣジュース` に `ＡＢＣ` 等）はクエリ側の
            // NFKC だけでは届かないため、原文キーワードの従来検索で救済する。
            return $this->searchLegacy($keyword, $categoryId, $limit, $offset);
        }

        $rankedIds = $this->searchRanker->rank($tokens, $candidates, $normalizedKeyword);
        $pageIds = array_slice($rankedIds, $offset, $limit);
        if ($pageIds === []) {
            return [];
        }

        $products = $this->fetchProductRowsByIds($pageIds);
        $products = $this->orderProductRowsByRank($products, $pageIds, $limit);

        return $this->hydrateProducts($products);
    }

    /**
     * 従来の検索（クエリ全体 LIKE ＋更新日時順）。
     */
    private function searchLegacy(string $keyword, ?int $categoryId, int $limit, int $offset): array
    {
        // LIMIT/OFFSET は setMaxResults/setFirstResult に任せ、LIKE は
        // プレースホルダに % を含めて渡すことで DB 差異を吸収する。
        $qb = $this->createProductQuery()
            ->setMaxResults($limit)
            ->setFirstResult($offset);

        if ($keyword !== '') {
            $escaped = $this->escapeLikeKeyword($keyword);
            $likeKeyword = '%' . $escaped . '%';
            $escape = $this->likeEscapeClause();
            $qb->andWhere("(p.name LIKE :kw {$escape} OR p.search_word LIKE :kw_sw {$escape} OR pc.product_code LIKE :kw_code {$escape})")
                ->setParameter('kw', $likeKeyword)
                ->setParameter('kw_sw', $likeKeyword)
                ->setParameter('kw_code', $likeKeyword);
        }

        if ($categoryId !== null) {
            $qb->andWhere('pct.category_id = :category_id')
                ->setParameter('category_id', $categoryId);
        }

        if ($this->exclusionPolicy !== null) {
            $this->exclusionPolicy->applyCatalogExclusion($qb, $this->connection, 'p');
        }

        return $this->hydrateProducts($qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * 商品検索の基本クエリ（表示条件・結合・グループ化・従来の並び順）。
     */
    private function createProductQuery(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()
            ->select('p.id', 'p.name', 'pc.price02 AS price', 'ps.stock', 'pc.stock_unlimited', 'p.description_list', 'p.update_date')
            ->from('dtb_product', 'p')
            ->innerJoin('p', 'dtb_product_class', 'pc', 'pc.product_id = p.id')
            ->leftJoin('p', 'dtb_product_stock', 'ps', 'ps.product_class_id = pc.id')
            ->leftJoin('p', 'dtb_product_category', 'pct', 'pct.product_id = p.id')
            ->where('p.product_status_id = 1')
            ->andWhere('pc.visible = :visible')->setParameter('visible', true, ParameterType::BOOLEAN)
            ->groupBy('p.id', 'pc.price02', 'ps.stock', 'pc.stock_unlimited', 'p.description_list', 'p.update_date')
            ->orderBy('p.update_date', 'DESC')
            ->addOrderBy('p.id', 'DESC');
    }

    /**
     * 1 段階目: 候補を取得する（全トークン AND、0 件なら OR で再検索）。
     *
     * OR を試すのはトークンが `OR_FALLBACK_MAX_TOKENS`（= クエリの上限 8 語）以下のとき。
     * トークンは上限 8 語なので、実質「AND が 0 件なら常に OR」になる。
     *
     * @param list<string> $tokens
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchSearchCandidates(
        string $queryNorm,
        array $tokens,
        ?int $categoryId,
        int $limit
    ): array {
        $rows = $this->buildCandidateQuery($queryNorm, $tokens, $categoryId, $limit, false)
            ->executeQuery()
            ->fetchAllAssociative();
        if ($rows !== [] || count($tokens) > self::OR_FALLBACK_MAX_TOKENS) {
            return $rows;
        }

        return $this->buildCandidateQuery($queryNorm, $tokens, $categoryId, $limit, true)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @param list<string> $tokens
     */
    private function buildCandidateQuery(
        string $queryNorm,
        array $tokens,
        ?int $categoryId,
        int $limit,
        bool $useOr
    ): QueryBuilder {
        $qb = $this->connection->createQueryBuilder()
            ->select('p.id', 'p.name', 'p.search_word', 'MIN(pc.product_code) AS product_code', 'p.update_date')
            ->from('dtb_product', 'p')
            ->innerJoin('p', 'dtb_product_class', 'pc', 'pc.product_id = p.id')
            ->where('p.product_status_id = 1')
            ->andWhere('pc.visible = :visible')->setParameter('visible', true, ParameterType::BOOLEAN)
            ->groupBy('p.id', 'p.name', 'p.search_word', 'p.update_date');

        if ($categoryId !== null) {
            $qb->innerJoin('p', 'dtb_product_category', 'pct', 'pct.product_id = p.id')
                ->andWhere('pct.category_id = :category_id')
                ->setParameter('category_id', $categoryId);
        }

        $sqlTokens = array_values(array_unique($tokens));
        $conditions = [];
        foreach ($sqlTokens as $index => $token) {
            $conditions[] = $this->tokenLikeCondition($qb, 'where' . $index, $token);
        }
        $qb->andWhere(implode($useOr ? ' OR ' : ' AND ', $conditions));

        // 完全一致優先 →（OR のときは）一致トークン数 DESC → 更新日時・ID。
        $qb->addOrderBy('CASE WHEN LOWER(p.name) = :query_norm THEN 0 ELSE 1 END', 'ASC');
        if ($useOr) {
            $hits = [];
            foreach ($sqlTokens as $index => $token) {
                $hits[] = 'CASE WHEN ' . $this->tokenLikeCondition($qb, 'hit' . $index, $token)
                    . ' THEN 1 ELSE 0 END';
            }
            $qb->addOrderBy('SUM(' . implode(' + ', $hits) . ')', 'DESC');
        }
        $qb->addOrderBy('p.update_date', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults($limit)
            ->setParameter('query_norm', $queryNorm);

        if ($this->exclusionPolicy !== null) {
            $this->exclusionPolicy->applyCatalogExclusion($qb, $this->connection, 'p');
        }

        return $qb;
    }

    /**
     * 1 トークン分の LIKE 条件（3 列の OR）。DB 差異を避けるため出現ごとに別パラメータを使う。
     */
    private function tokenLikeCondition(QueryBuilder $qb, string $prefix, string $token): string
    {
        $escape = $this->likeEscapeClause();
        $like = '%' . $this->escapeLikeKeyword($token) . '%';
        $nameParam = $prefix . 'Name';
        $wordParam = $prefix . 'Word';
        $codeParam = $prefix . 'Code';
        $qb->setParameter($nameParam, $like)
            ->setParameter($wordParam, $like)
            ->setParameter($codeParam, $like);

        return sprintf(
            '(LOWER(p.name) LIKE :%1$s %4$s OR LOWER(p.search_word) LIKE :%2$s %4$s'
            . ' OR LOWER(pc.product_code) LIKE :%3$s %4$s)',
            $nameParam,
            $wordParam,
            $codeParam,
            $escape
        );
    }

    /**
     * 2 段階目: 再ランク後の商品 ID 群で詳細行（価格・在庫・説明）を取得する。
     *
     * @param list<int> $productIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchProductRowsByIds(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $qb = $this->createProductQuery()
            ->andWhere('p.id IN (:product_ids)')
            ->setParameter('product_ids', array_map('intval', $productIds), Connection::PARAM_INT_ARRAY);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * 詳細行を再ランクの ID 順に並べ直し、limit 件に収める。
     *
     * @param array<int, array<string, mixed>> $products
     * @param list<int>                        $pageIds
     *
     * @return array<int, array<string, mixed>>
     */
    private function orderProductRowsByRank(array $products, array $pageIds, int $limit): array
    {
        $positions = array_flip(array_map('intval', $pageIds));
        $grouped = [];
        foreach ($products as $row) {
            $position = $positions[(int) $row['id']] ?? PHP_INT_MAX;
            $grouped[$position][] = $row;
        }
        ksort($grouped);

        $ordered = [];
        foreach ($grouped as $rows) {
            // 複数規格の商品は価格・在庫の違いで詳細行が複数返るため、
            // 商品 ID ごとに代表の 1 行だけ返して重複 ID を出さない。
            $ordered[] = $this->pickRepresentativeRow($rows);
        }

        return count($ordered) > $limit ? array_slice($ordered, 0, $limit) : $ordered;
    }

    /**
     * 複数規格の詳細行から代表の 1 行を選ぶ。
     *
     * 在庫あり（無制限を含む）を優先し、次に価格が低い行を選ぶ。完全に同値なら
     * 先頭行。DB の行順（PostgreSQL / MySQL / SQLite で異なる）に依存しない。
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function pickRepresentativeRow(array $rows): array
    {
        $best = $rows[0];
        foreach ($rows as $row) {
            $bestAvailable = $this->isRowAvailable($best) ? 0 : 1;
            $rowAvailable = $this->isRowAvailable($row) ? 0 : 1;
            if ($rowAvailable !== $bestAvailable) {
                if ($rowAvailable < $bestAvailable) {
                    $best = $row;
                }
                continue;
            }
            if ((int) ($row['price'] ?? PHP_INT_MAX) < (int) ($best['price'] ?? PHP_INT_MAX)) {
                $best = $row;
            }
        }

        return $best;
    }

    /**
     * 販売可能在庫があるか（在庫なし・在庫数 0 でなく、無制限を含む）。
     *
     * @param array<string, mixed> $row
     */
    private function isRowAvailable(array $row): bool
    {
        if (!empty($row['stock_unlimited'])) {
            return true;
        }

        return (int) ($row['stock'] ?? 0) > 0;
    }

    /**
     * 画像を付与し、既存の返却形（update_date 除去）に整える。
     *
     * @param array<int, array<string, mixed>> $products
     *
     * @return array<int, array<string, mixed>>
     */
    private function hydrateProducts(array $products): array
    {
        $productIds = array_column($products, 'id');
        $imagesMap = $this->fetchImagesByProductIds($productIds);
        $this->castProductRows($products, $imagesMap, ['update_date']);

        return $products;
    }

    /**
     * 商品の詳細情報を返す。
     *
     * 外部の AI クライアント（MCP）にもそのまま返るため、内部管理用の列
     * （product_status_id / create_date / update_date）は取得しない。
     *
     * @param int $productId 商品 ID
     *
     * @return array|null 商品情報（存在しない場合は null）
     */
    public function getDetail(int $productId): ?array
    {
        if ($this->exclusionPolicy?->isCatalogProductExcluded($this->connection, $productId) === true) {
            return null;
        }

        $qb = $this->connection->createQueryBuilder()
            ->select('p.id', 'p.name', 'p.description_list')
            ->from('dtb_product', 'p')
            ->where('p.id = :product_id')
            ->andWhere('p.product_status_id = 1')
            ->setParameter('product_id', $productId);

        $product = $qb->executeQuery()->fetchAssociative();

        if ($product === false) {
            return null;
        }

        $product['id'] = (int) $product['id'];
        $product['url'] = $this->buildProductUrl((int) $product['id']);
        $product['classes'] = $this->getProductClasses($productId);
        $product['stock'] = $this->getStock($productId);
        $product['categories'] = $this->getProductCategories($productId);
        $product['images'] = $this->getImages($productId);
        $product['tags'] = $this->getProductTags($productId);

        return $product;
    }

    /**
     * 商品規格ごとの在庫情報を返す。
     *
     * @param int $productId 商品 ID
     *
     * @return array<int, array{class_id: int, code: string|null, stock: string|null,
     *               stock_unlimited: bool, price: string|null, class_category1: string|null,
     *               class_category2: string|null}>
     */
    public function getStock(int $productId): array
    {
        if ($this->exclusionPolicy?->isCatalogProductExcluded($this->connection, $productId) === true) {
            return [];
        }

        $qb = $this->connection->createQueryBuilder()
            ->select(
                'pc.id AS class_id',
                'pc.product_code AS code',
                'ps.stock',
                'pc.stock_unlimited',
                'pc.price02 AS price',
                'cc1.name AS class_category1',
                'cc2.name AS class_category2'
            )
            ->from('dtb_product_class', 'pc')
            ->leftJoin('pc', 'dtb_product_stock', 'ps', 'ps.product_class_id = pc.id')
            ->leftJoin('pc', 'dtb_class_category', 'cc1', 'cc1.id = pc.class_category_id1')
            ->leftJoin('pc', 'dtb_class_category', 'cc2', 'cc2.id = pc.class_category_id2')
            ->where('pc.product_id = :product_id')
            ->andWhere('pc.visible = :visible')->setParameter('visible', true, ParameterType::BOOLEAN)
            ->orderBy('pc.id', 'ASC')
            ->setParameter('product_id', $productId);

        $rows = $qb->executeQuery()->fetchAllAssociative();

        foreach ($rows as &$row) {
            $row['class_id'] = (int) $row['class_id'];
            $row['stock_unlimited'] = (bool) $row['stock_unlimited'];
            if ($row['stock_unlimited']) {
                $row['stock'] = null;
            }
        }
        unset($row);

        return $rows;
    }

    /**
     * カテゴリ階層を返す。
     * parentId を指定した場合はその子カテゴリのみ、NULL ならルートから全階層。
     *
     * @param int|null $parentId 親カテゴリ ID（NULL ならルート）
     *
     * @return array<int, array{id: int, name: string, hierarchy: int, parent_id: int|null, children_count: int}>
     */
    public function getCategories(?int $parentId = null): array
    {
        $excludedCategoryIds = $this->exclusionPolicy === null
            ? []
            : $this->exclusionPolicy->excludedCategoryIdsWithDescendants($this->connection);
        if ($parentId !== null && in_array($parentId, $excludedCategoryIds, true)) {
            return [];
        }

        $childrenCountSql = '(SELECT COUNT(*) FROM dtb_category sub WHERE sub.parent_category_id = c.id';
        if ($excludedCategoryIds !== []) {
            $childrenCountSql .= ' AND sub.id NOT IN (:excluded_category_ids_for_count)';
        }
        $childrenCountSql .= ') AS children_count';

        $qb = $this->connection->createQueryBuilder()
            ->select(
                'c.id',
                'c.category_name AS name',
                'c.hierarchy',
                'c.parent_category_id AS parent_id',
                $childrenCountSql
            )
            ->from('dtb_category', 'c')
            ->orderBy('c.sort_no', 'ASC')
            ->addOrderBy('c.id', 'ASC');

        if ($parentId !== null) {
            $qb->where('c.parent_category_id = :parent_id')
                ->setParameter('parent_id', $parentId);
        }

        if ($parentId === null) {
            $qb->where('c.parent_category_id IS NULL');
        }

        if ($excludedCategoryIds !== []) {
            $qb->andWhere('c.id NOT IN (:excluded_category_ids)')
                ->setParameter('excluded_category_ids', $excludedCategoryIds, Connection::PARAM_INT_ARRAY);
            if (str_contains($childrenCountSql, ':excluded_category_ids_for_count')) {
                $qb->setParameter(
                    'excluded_category_ids_for_count',
                    $excludedCategoryIds,
                    Connection::PARAM_INT_ARRAY
                );
            }
        }

        $rows = $qb->executeQuery()->fetchAllAssociative();

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['hierarchy'] = (int) $row['hierarchy'];
            $row['children_count'] = (int) $row['children_count'];
        }
        unset($row);

        return $rows;
    }

    /**
     * カテゴリに属する商品一覧を返す。
     *
     * @param int $categoryId カテゴリ ID
     * @param int $limit      取得件数上限
     * @param int $offset     オフセット
     *
     * @return array<int, array{id: int, name: string, price: string|null, stock: string|null,
     *               stock_unlimited: bool, description_list: string|null, images: array<int, string>}>
     */
    public function getCategoryProducts(int $categoryId, int $limit = 50, int $offset = 0): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('p.id', 'p.name', 'pc.price02 AS price', 'ps.stock', 'pc.stock_unlimited', 'p.description_list')
            ->from('dtb_product', 'p')
            ->innerJoin('p', 'dtb_product_class', 'pc', 'pc.product_id = p.id')
            ->leftJoin('p', 'dtb_product_stock', 'ps', 'ps.product_class_id = pc.id')
            ->innerJoin('p', 'dtb_product_category', 'pct', 'pct.product_id = p.id')
            ->where('p.product_status_id = 1')
            ->andWhere('pc.visible = :visible')->setParameter('visible', true, ParameterType::BOOLEAN)
            ->andWhere('pct.category_id = :category_id')
            ->setParameter('category_id', $categoryId)
            ->groupBy('p.id', 'pc.price02', 'ps.stock', 'pc.stock_unlimited', 'p.description_list')
            ->orderBy('p.update_date', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults(min(max(0, $limit), 100))
            ->setFirstResult(max(0, $offset));

        if ($this->exclusionPolicy !== null) {
            $this->exclusionPolicy->applyCatalogExclusion($qb, $this->connection, 'p');
        }

        $products = $qb->executeQuery()->fetchAllAssociative();

        $productIds = array_column($products, 'id');
        $imagesMap = $this->fetchImagesByProductIds($productIds);

        $this->castProductRows($products, $imagesMap);

        return $products;
    }

    /**
     * 全タグ一覧を返す。
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function getTags(): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('t.id', 't.name')
            ->from('dtb_tag', 't')
            ->orderBy('t.sort_no', 'ASC')
            ->addOrderBy('t.id', 'ASC');

        $rows = $qb->executeQuery()->fetchAllAssociative();

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
        }
        unset($row);

        if ($this->exclusionPolicy === null) {
            return $rows;
        }

        return $this->exclusionPolicy->filterCatalogTags($this->connection, $rows);
    }

    /**
     * 特定タグに紐づく商品を返す。
     *
     * @param int $tagId   タグ ID
     * @param int $limit   取得件数上限
     * @param int $offset  オフセット
     *
     * @return array<int, array{id: int, name: string, price: string|null, stock: string|null,
     *               stock_unlimited: bool, description_list: string|null, images: array<int, string>}>
     */
    public function searchByTag(int $tagId, int $limit = 20, int $offset = 0): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('p.id', 'p.name', 'pc.price02 AS price', 'ps.stock', 'pc.stock_unlimited', 'p.description_list')
            ->from('dtb_product', 'p')
            ->innerJoin('p', 'dtb_product_class', 'pc', 'pc.product_id = p.id')
            ->leftJoin('p', 'dtb_product_stock', 'ps', 'ps.product_class_id = pc.id')
            ->innerJoin('p', 'dtb_product_tag', 'pt', 'pt.product_id = p.id')
            ->where('p.product_status_id = 1')
            ->andWhere('pc.visible = :visible')->setParameter('visible', true, ParameterType::BOOLEAN)
            ->andWhere('pt.tag_id = :tag_id')
            ->setParameter('tag_id', $tagId)
            ->groupBy('p.id', 'pc.price02', 'ps.stock', 'pc.stock_unlimited', 'p.description_list')
            ->orderBy('p.update_date', 'DESC')
            ->addOrderBy('p.id', 'DESC')
            ->setMaxResults(min(max(0, $limit), 100))
            ->setFirstResult(max(0, $offset));

        if ($this->exclusionPolicy !== null) {
            $this->exclusionPolicy->applyCatalogExclusion($qb, $this->connection, 'p');
        }

        $products = $qb->executeQuery()->fetchAllAssociative();

        $productIds = array_column($products, 'id');
        $imagesMap = $this->fetchImagesByProductIds($productIds);

        $this->castProductRows($products, $imagesMap);

        return $products;
    }

    // ================================================================
    //  AI ツール定義
    // ================================================================

    /**
     * Claude / OpenAI 互換のツール定義を返す。
     *
     * @return array<int, array{type: string, name: string, description: string, input_schema: array}>
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    public function getToolDefinitions(): array
    {
        return ProductToolDefinition::all();
    }

    /**
     * AI ツール呼び出しを対応するメソッドにルーティングする。
     *
     * @deprecated ProductToolExecutor::execute() を使用すること。互換保持のための委譲ラッパ。
     *
     * @param string $name ツール名
     * @param array  $args ツール引数
     *
     * @return array ツール実行結果
     *
     * @throws InvalidArgumentException 未知のツール名の場合
     */
    public function executeTool(string $name, array $args): array
    {
        return (new ProductToolExecutor($this))->execute($name, $args);
    }

    // ================================================================
    //  静的ページ（ヘルプ）・ニュース・記事 取得ロジック
    // ================================================================

    /**
     * 最新のお知らせを取得する。
     *
     * @deprecated News は汎用化により廃止（データソースはナレッジと商品のみ）。
     */
    public function getNews(int $limit = 10): array
    {
        // パラメータを検証しつつ互換性を保つ（未使用扱いを避けるため意味あるガードを行う）
        $limit = max(1, min((int) $limit, 100));

        return [];
    }

    // getArticles は EasyArticle 依存のため完全削除済み（汎用プラグイン化）。
    // 旧 plg_ea_article テーブルが存在しても参照しない。

    /**
     * @deprecated Help は汎用化により廃止（データソースはナレッジと商品のみ）。
     */
    public function searchHelp(string $keyword = '', int $limit = 10): array
    {
        // 将来の復活時に備え、入力を検証して監査しやすくする
        $keyword = trim($keyword);
        if ($keyword === '') {
            return [];
        }
        $limit = max(1, min((int) $limit, 100));

        return [];
    }

    /**
     * 静的ページの詳細を url で取得する。
     *
     * @return array{page_name: string|null, url: string, meta_robots: string|null, content: string}|null
     */
    public function getHelpDetail(string $url): ?array
    {
        if ($url === '') {
            return null;
        }

        $qb = $this->connection->createQueryBuilder()
            ->select('page_name', 'url', 'meta_robots', 'file_name')
            ->from('dtb_page')
            ->where('url = :url')
            ->setMaxResults(1)
            ->setParameter('url', $url);

        $row = $qb->executeQuery()->fetchAssociative();

        if ($row === false) {
            return null;
        }

        $textContent = $this->resolveHelpContentText($row['file_name'] ?? null);

        return [
            'page_name' => $row['page_name'],
            'url' => $row['url'],
            'meta_robots' => $row['meta_robots'],
            'content' => $textContent,
        ];
    }

    /**
     * 記事行の slug を url に変換する共通ヘルパー。
     *
     * URL はヒット時に必ず追記して返答するため、絶対URL（/guide/{category}/{slug}）で返す。
     * カテゴリが取得できない場合は /guide/{slug} にフォールバックする。
     *
     * @param array<int, array<string, mixed>> $rows
     *
    // formatArticleRows / buildArticleUrl は EasyArticle 依存のため完全削除済み。

    /**
     * ヘルプページの twig ファイルからテキストを抽出する。
     */
    private function resolveHelpContentText(?string $fileName): string
    {
        if ($fileName === null || $fileName === '') {
            return '';
        }

        $projectDir = dirname(__DIR__, 4);
        $candidates = [
            $projectDir . '/app/template/default/' . $fileName . '.twig',
            $projectDir . '/src/Eccube/Resource/template/default/' . $fileName . '.twig',
        ];

        $filePath = null;
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $filePath = $candidate;
                break;
            }
        }

        if ($filePath === null) {
            return '';
        }

        $raw = (string) file_get_contents($filePath);

        return $this->htmlToPlainText($raw);
    }

    /**
     * HTML/Twig 文字列からプレーンテキストを抽出する。
     * 共通ヘルパー TwigPlainTextExtractor に委譲する。
     */
    private function htmlToPlainText(string $html): string
    {
        return $this->textExtractor->extract($html);
    }

    /**
     * LIKE 用 ESCAPE 句を返す。
     *
     * エスケープ文字には `!` を使う。バックスラッシュは SQL リテラル中での
     * 解釈が DB ごとに異なり（MySQL=`'\\'` で1文字、SQLite/Postgres=`'\'` で
     * 1文字）、かつ Doctrine DBAL の Postgres 用プレースホルダ変換が
     * `ESCAPE '\'` 内の `\'` をエスケープ済みクォートと誤読して HY093
     *（Invalid parameter number）を起こす。`!` は全 DB で素直な1文字であり、
     * プラットフォーム分岐そのものが不要になる（a5d6f88/6b6e2d1 の分岐史を解消）。
     */
    private function likeEscapeClause(): string
    {
        return "ESCAPE '!'";
    }

    /**
     * LIKE 検索用にワイルドカードをエスケープする。
     *
     * バインドパラメータで SQL インジェクションは防げるが、LIKE の %/_ は
     * ワイルドカードとして解釈されるためエスケープが必要。エスケープ文字は
     * likeEscapeClause() と対にした `!` を使う（`!`→`!!`、`%`→`!%`、`_`→`!_`）。
     */
    private function escapeLikeKeyword(string $keyword): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $keyword);
    }

    // ================================================================
    //  行キャスト共通ヘルパー（重複 foreach を排除して CC を削減）
    // ================================================================

    /**
     * 商品行配列の型変換と画像付与を行う。
     *
     * search / getCategoryProducts / searchByTag の3メソッドで共通する
     * foreach ループを1箇所に集約し、クラス全体の CC を削減する。
     *
     * @param array<int, array<string, mixed>> $products  商品行（参照渡しで変更）
     * @param array<int, array<int, string>>   $imagesMap 商品 ID => 画像ファイル名
     * @param array<int, string>               $removeKeys 除去するキー（例: update_date）
     */
    private function castProductRows(array &$products, array $imagesMap, array $removeKeys = []): void
    {
        foreach ($products as &$product) {
            $productId = (int) $product['id'];
            $product['id'] = $productId;
            $product['url'] = $this->buildProductUrl($productId);
            $product['price'] = $product['price'] ?? null;
            $product['stock_unlimited'] = (bool) $product['stock_unlimited'];
            // stock_unlimited が true の場合は在庫数を曖昧化（null で返す）し数量推測を防ぐ
            $product['stock'] = $product['stock_unlimited'] ? null : ($product['stock'] ?? null);
            $product['description_list'] = $product['description_list'] ?? null;
            $product['images'] = $imagesMap[$productId] ?? [];

            foreach ($removeKeys as $key) {
                unset($product[$key]);
            }
        }
        unset($product);
    }

    /**
     * 商品IDから絶対URLを生成する。汎用化のため ShopContextService に委譲する。
     */
    private function buildProductUrl(int $productId): string
    {
        return $this->shopContextService->getProductDetailUrl($productId);
    }

    // ================================================================
    //  内部ヘルパーメソッド
    // ================================================================

    /**
     * 複数商品 ID の画像ファイル名を一括取得する。
     *
     * @param array<int, int> $productIds
     *
     * @return array<int, array<int, string>> 商品 ID => 画像ファイル名の配列
     */
    private function fetchImagesByProductIds(array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }

        $qb = $this->connection->createQueryBuilder()
            ->select('product_id', 'file_name')
            ->from('dtb_product_image')
            ->where('product_id IN (:product_ids)')
            ->orderBy('sort_no', 'ASC')
            ->setParameter('product_ids', $productIds, \Doctrine\DBAL\Connection::PARAM_INT_ARRAY);

        $rows = $qb->executeQuery()->fetchAllAssociative();

        $map = [];
        foreach ($rows as $row) {
            $pid = (int) $row['product_id'];
            $map[$pid][] = $row['file_name'];
        }

        return $map;
    }

    /**
     * 商品の規格クラス情報を取得する。
     *
     * @return array<int, array{class_id: int, code: string|null, price: string|null,
     *               class_category1: string|null, class_category2: string|null}>
     */
    private function getProductClasses(int $productId): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select(
                'pc.id AS class_id',
                'pc.product_code AS code',
                'pc.price02 AS price',
                'cc1.name AS class_category1',
                'cc2.name AS class_category2'
            )
            ->from('dtb_product_class', 'pc')
            ->leftJoin('pc', 'dtb_class_category', 'cc1', 'cc1.id = pc.class_category_id1')
            ->leftJoin('pc', 'dtb_class_category', 'cc2', 'cc2.id = pc.class_category_id2')
            ->where('pc.product_id = :product_id')
            ->andWhere('pc.visible = :visible')->setParameter('visible', true, ParameterType::BOOLEAN)
            ->orderBy('pc.id', 'ASC')
            ->setParameter('product_id', $productId);

        $rows = $qb->executeQuery()->fetchAllAssociative();

        foreach ($rows as &$row) {
            $row['class_id'] = (int) $row['class_id'];
        }
        unset($row);

        return $rows;
    }

    /**
     * 商品に紐づくカテゴリ情報を取得する。
     *
     * @return array<int, array{id: int, name: string, hierarchy: int}>
     */
    private function getProductCategories(int $productId): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('c.id', 'c.category_name AS name', 'c.hierarchy')
            ->from('dtb_product_category', 'pct')
            ->innerJoin('pct', 'dtb_category', 'c', 'c.id = pct.category_id')
            ->where('pct.product_id = :product_id')
            ->orderBy('c.sort_no', 'ASC')
            ->setParameter('product_id', $productId);

        $rows = $qb->executeQuery()->fetchAllAssociative();

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['hierarchy'] = (int) $row['hierarchy'];
        }
        unset($row);

        return $rows;
    }

    /**
     * 商品に紐づく画像ファイル名を取得する。
     *
     * @return array<int, string>
     */
    private function getImages(int $productId): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('file_name')
            ->from('dtb_product_image')
            ->where('product_id = :product_id')
            ->orderBy('sort_no', 'ASC')
            ->setParameter('product_id', $productId);

        return array_column($qb->executeQuery()->fetchAllAssociative(), 'file_name');
    }

    /**
     * 商品に紐づくタグ情報を取得する。
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function getProductTags(int $productId): array
    {
        $qb = $this->connection->createQueryBuilder()
            ->select('t.id', 't.name')
            ->from('dtb_product_tag', 'pt')
            ->innerJoin('pt', 'dtb_tag', 't', 't.id = pt.tag_id')
            ->where('pt.product_id = :product_id')
            ->orderBy('t.sort_no', 'ASC')
            ->setParameter('product_id', $productId);

        $rows = $qb->executeQuery()->fetchAllAssociative();

        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
        }
        unset($row);

        return $rows;
    }
}
