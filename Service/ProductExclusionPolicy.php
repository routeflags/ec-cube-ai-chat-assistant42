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

namespace Plugin\AiChatAssistant42\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Eccube\Entity\ProductClass;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;

/**
 * MCP のカタログ・注文ツールから商品を除外する判定（#41・G11）。
 *
 * - 管理画面で選んだ除外カテゴリ（子孫カテゴリを含む）に属する商品は、
 *   カタログ 7 ツールと注文ツールの両方から除外する。
 * - ダウンロード商品は注文ツールからのみ除外する（カタログの閲覧は許可）。
 *   EC-CUBE 4 は販売種別（mtb_sale_type）で通常商品とダウンロード商品を分けるため、
 *   販売種別名に「ダウンロード」または「download」を含む商品をダウンロード商品とみなす。
 *   ダウンロード商品の注文除外は既定で有効（Config::mcp_exclude_download_products = 1）。
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
final class ProductExclusionPolicy
{
    /** ダウンロード商品とみなす販売種別名のキーワード（大文字小文字は区別しない）。 */
    public const DOWNLOAD_SALE_TYPE_KEYWORDS = ['ダウンロード', 'download'];

    public function __construct(
        private ?ConfigRepository $configRepository = null,
    ) {
    }

    /**
     * 除外するカテゴリ ID（設定値そのもの。子孫は含まない）。
     *
     * @return array<int, int>
     */
    public function excludedCategoryIds(): array
    {
        try {
            $config = $this->configRepository?->get();
        } catch (\Throwable) {
            return [];
        }

        return $config?->getMcpExcludedCategoryIds() ?? [];
    }

    /**
     * ダウンロード商品の注文除外が有効か。
     *
     * 設定が読めない場合も既定（有効）として扱う。
     */
    public function isDownloadExclusionEnabled(): bool
    {
        try {
            $config = $this->configRepository?->get();
        } catch (\Throwable) {
            return true;
        }

        if ($config === null) {
            return true;
        }

        return $config->getMcpExcludeDownloadProducts() === 1;
    }

    /**
     * 除外するカテゴリ ID を、子孫カテゴリも含めて展開して返す。
     *
     * カテゴリ階層が引けない場合（旧スキーマ・DB エラー）は設定値だけを返す。
     *
     * @return array<int, int>
     */
    public function excludedCategoryIdsWithDescendants(Connection $connection): array
    {
        $roots = $this->excludedCategoryIds();
        if ($roots === []) {
            return [];
        }

        try {
            $rows = $connection->fetchAllAssociative('SELECT id, parent_category_id FROM dtb_category');
        } catch (\Throwable) {
            return $roots;
        }

        $children = [];
        foreach ($rows as $row) {
            $parentId = $row['parent_category_id'] ?? null;
            if ($parentId === null || $parentId === '') {
                continue;
            }
            $children[(int) $parentId][] = (int) $row['id'];
        }

        $expanded = [];
        $queue = $roots;
        while ($queue !== []) {
            $id = (int) array_shift($queue);
            if ($id <= 0 || isset($expanded[$id])) {
                continue;
            }
            $expanded[$id] = true;
            foreach ($children[$id] ?? [] as $childId) {
                $queue[] = $childId;
            }
        }

        $ids = array_keys($expanded);
        sort($ids);

        return $ids;
    }

    /**
     * カタログ系ツールから除外する商品 ID を返す。
     *
     * 除外カテゴリ（子孫含む）に属する商品だけが対象。ダウンロード商品は
     * カタログでは除外しない。
     *
     * @return array<int, int>
     */
    public function excludedCatalogProductIds(Connection $connection): array
    {
        $categoryIds = $this->excludedCategoryIdsWithDescendants($connection);
        if ($categoryIds === []) {
            return [];
        }

        try {
            $rows = $connection->fetchFirstColumn(
                'SELECT DISTINCT product_id FROM dtb_product_category WHERE category_id IN (:category_ids)',
                ['category_ids' => $categoryIds],
                ['category_ids' => Connection::PARAM_INT_ARRAY]
            );
        } catch (\Throwable) {
            return [];
        }

        $ids = array_values(array_unique(array_map('intval', $rows)));
        sort($ids);

        return $ids;
    }

    /**
     * カタログ系ツールから、この商品 ID を除外するか。
     */
    public function isCatalogProductExcluded(Connection $connection, int $productId): bool
    {
        if ($productId <= 0) {
            return false;
        }

        return $this->isProductInExcludedCategory($connection, $productId);
    }

    /**
     * 除外カテゴリの商品を QueryBuilder の条件に追加する。
     */
    public function applyCatalogExclusion(QueryBuilder $qb, Connection $connection, string $productAlias): void
    {
        $excludedProductIds = $this->excludedCatalogProductIds($connection);
        if ($excludedProductIds === []) {
            return;
        }

        $qb->andWhere($productAlias . '.id NOT IN (:excluded_product_ids)')
            ->setParameter('excluded_product_ids', $excludedProductIds, Connection::PARAM_INT_ARRAY);
    }

    /**
     * 除外カテゴリの商品にしか紐づかないタグを一覧から落とす。
     *
     * 除外商品と通常商品の両方に付くタグは、通常商品の検索に必要なので残す。
     *
     * @param array<int, array{id: int, name: string}> $rows
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function filterCatalogTags(Connection $connection, array $rows): array
    {
        $excludedProductIds = $this->excludedCatalogProductIds($connection);
        if ($excludedProductIds === [] || $rows === []) {
            return $rows;
        }

        $excludedMap = array_fill_keys($excludedProductIds, true);
        try {
            $links = $connection->fetchAllAssociative('SELECT tag_id, product_id FROM dtb_product_tag');
        } catch (\Throwable) {
            return $rows;
        }

        $usedTags = [];
        $allowedTags = [];
        foreach ($links as $link) {
            $tagId = (int) $link['tag_id'];
            $productId = (int) $link['product_id'];
            $usedTags[$tagId] = true;
            if (!isset($excludedMap[$productId])) {
                $allowedTags[$tagId] = true;
            }
        }

        return array_values(array_filter(
            $rows,
            static fn (array $row): bool => !isset($usedTags[$row['id']]) || isset($allowedTags[$row['id']])
        ));
    }

    /**
     * 注文ツール（prepare_order / place_order）から、この規格を除外するか。
     *
     * DB 接続と商品 ID が使える場合は DB のカテゴリ階層・販売種別で判定する。
     * 使えない場合はエンティティの関連（ProductCategories / SaleType）で判定する。
     */
    public function isOrderProductClassExcluded(ProductClass $productClass, ?Connection $connection = null): bool
    {
        $product = $productClass->getProduct();
        $productId = 0;
        if ($product !== null && method_exists($product, 'getId')) {
            $productId = (int) $product->getId();
        }

        if ($connection !== null && $productId > 0) {
            if ($this->isProductInExcludedCategory($connection, $productId)) {
                return true;
            }
            if (
                $this->isDownloadExclusionEnabled()
                && $this->isDownloadProductId($connection, $productId)
            ) {
                return true;
            }
        }

        // DB が引けない場合・DB の判定で拾えない場合もエンティティの関連で確認する
        if ($this->productClassHasExcludedCategory($productClass)) {
            return true;
        }

        return $this->isDownloadExclusionEnabled() && $this->isDownloadSaleType($productClass);
    }

    /**
     * 管理画面の除外カテゴリ選択肢。
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function categoryChoices(Connection $connection): array
    {
        try {
            $rows = $connection->fetchAllAssociative(
                'SELECT id, category_name FROM dtb_category ORDER BY sort_no ASC, id ASC'
            );
        } catch (\Throwable) {
            return [];
        }

        $choices = [];
        foreach ($rows as $row) {
            $choices[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['category_name'],
            ];
        }

        return $choices;
    }

    /**
     * 販売種別名がダウンロード商品を表すか。
     */
    public static function isDownloadSaleTypeName(string $name): bool
    {
        $name = trim($name);
        if ($name === '') {
            return false;
        }

        foreach (self::DOWNLOAD_SALE_TYPE_KEYWORDS as $keyword) {
            if (mb_stripos($name, $keyword) !== false) {
                return true;
            }
        }

        return false;
    }

    private function isProductInExcludedCategory(Connection $connection, int $productId): bool
    {
        $categoryIds = $this->excludedCategoryIdsWithDescendants($connection);
        if ($categoryIds === []) {
            return false;
        }

        try {
            $found = $connection->fetchOne(
                'SELECT 1 FROM dtb_product_category WHERE product_id = :product_id'
                . ' AND category_id IN (:category_ids)',
                ['product_id' => $productId, 'category_ids' => $categoryIds],
                [
                    'product_id' => ParameterType::INTEGER,
                    'category_ids' => Connection::PARAM_INT_ARRAY,
                ]
            );
        } catch (\Throwable) {
            return false;
        }

        return $found !== false && $found !== null;
    }

    /**
     * ダウンロード商品かどうかを DB の販売種別（mtb_sale_type）から判定する。
     */
    private function isDownloadProductId(Connection $connection, int $productId): bool
    {
        try {
            $saleTypeIds = $connection->fetchFirstColumn(
                'SELECT DISTINCT pc.sale_type_id FROM dtb_product_class pc'
                . ' WHERE pc.product_id = :product_id AND pc.sale_type_id IS NOT NULL',
                ['product_id' => $productId]
            );
        } catch (\Throwable) {
            return false;
        }

        if ($saleTypeIds === []) {
            return false;
        }

        $saleTypeIds = array_map('intval', $saleTypeIds);
        try {
            $saleTypes = $connection->fetchAllAssociative('SELECT id, name FROM mtb_sale_type');
        } catch (\Throwable) {
            return false;
        }

        foreach ($saleTypes as $saleType) {
            if (
                in_array((int) $saleType['id'], $saleTypeIds, true)
                && self::isDownloadSaleTypeName((string) $saleType['name'])
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * エンティティの ProductCategories から除外カテゴリに属するか判定する。
     *
     * DB が使えないテスト・単体実行向けのフォールバック（子孫は展開できない）。
     */
    private function productClassHasExcludedCategory(ProductClass $productClass): bool
    {
        $excluded = $this->excludedCategoryIds();
        if ($excluded === []) {
            return false;
        }

        $product = $productClass->getProduct();
        if ($product === null || !method_exists($product, 'getProductCategories')) {
            return false;
        }

        $links = $product->getProductCategories();
        if (!is_iterable($links)) {
            return false;
        }

        foreach ($links as $link) {
            if (!is_object($link) || !method_exists($link, 'getCategory')) {
                continue;
            }
            $category = $link->getCategory();
            if (
                $category !== null && method_exists($category, 'getId')
                && in_array((int) $category->getId(), $excluded, true)
            ) {
                return true;
            }
        }

        return false;
    }

    private function isDownloadSaleType(ProductClass $productClass): bool
    {
        if (!method_exists($productClass, 'getSaleType')) {
            return false;
        }

        $saleType = $productClass->getSaleType();
        if ($saleType === null || !method_exists($saleType, 'getName')) {
            return false;
        }

        return self::isDownloadSaleTypeName((string) $saleType->getName());
    }
}
