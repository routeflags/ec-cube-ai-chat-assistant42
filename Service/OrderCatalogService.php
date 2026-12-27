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

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Master\ProductStatus;
use Eccube\Entity\ProductClass;
use Eccube\Repository\ProductClassRepository;

/**
 * 明細（規格 ID と数量）を、購入フローに渡せる `OrderLine` に変換する。
 *
 * `prepare_order` と `place_order` の両方がここを通る。確定時は、提示から
 * 時間が経っている間に在庫・販売制限・公開状態が変わっている可能性があるので、
 * 「同じ規格を同じ数量で買えるか」を毎回この 1 か所で検証し直す。
 *
 * 検証の順序は利用者の次の行動が変わる順にした（存在しない → 売っていない →
 * 在庫 → 販売制限）。同じ規格が複数行に分かれているときは数量を合算する。
 * EC-CUBE の在庫・販売制限の検証も明細を規格ごとにまとめて合算で見るため。
 */
final class OrderCatalogService
{
    public function __construct(
        private ProductClassRepository $productClassRepository,
        private ?ProductExclusionPolicy $exclusionPolicy = null,
        private ?EntityManagerInterface $entityManager = null,
    ) {
    }

    /**
     * @param array<int, array{product_class_id: int, quantity: int}> $items
     *
     * @return OrderLine[]
     *
     * @throws OrderRejectedException 規格が無い・非公開・在庫不足・販売制限超過・販売種別混在
     */
    public function resolve(array $items): array
    {
        // 1 遍目: 規格を引き当て、同じ規格の数量を合算する。
        // 在庫と販売制限は「規格ごとの合計」で見る（EC-CUBE の Multiple 検証と同じ）。
        $productClasses = [];
        $quantities = [];
        $order = [];

        foreach ($items as $item) {
            $productClassId = (int) $item['product_class_id'];
            $quantity = (int) $item['quantity'];

            if (!isset($productClasses[$productClassId])) {
                $productClass = $this->productClassRepository->find($productClassId);
                if (!$productClass instanceof ProductClass) {
                    throw new OrderRejectedException(
                        sprintf(OrderToolMessages::ITEM_PRODUCT_CLASS_UNAVAILABLE, $productClassId)
                    );
                }
                $productClasses[$productClassId] = $productClass;
                $quantities[$productClassId] = 0;
                $order[] = $productClassId;
            }

            $quantities[$productClassId] += $quantity;
        }

        if ($order === []) {
            throw new OrderRejectedException(OrderToolMessages::ITEMS_EMPTY);
        }

        // 2 遍目: 提示順に検証し、利用者の次の行動が変わる順で最初の失敗を返す。
        $lines = [];
        $saleTypeIds = [];
        foreach ($order as $productClassId) {
            $productClass = $productClasses[$productClassId];
            $quantity = $quantities[$productClassId];
            $name = $this->productName($productClass);

            $this->assertOnSale($productClass, $name);
            $this->assertOrderable($productClass, $name);
            $this->assertStock($productClass, $quantity, $name);
            $this->assertSaleLimit($productClass, $quantity, $name);

            $saleTypeIds[$this->saleTypeIdOf($productClass)] = true;
            $lines[] = new OrderLine($productClass, $quantity);
        }

        if (count($saleTypeIds) > 1) {
            throw new OrderRejectedException(OrderToolMessages::ITEMS_MULTIPLE_SALE_TYPES);
        }

        return $lines;
    }

    /**
     * 明細の販売種別（1 種類だけであることは resolve() が保証する）。
     *
     * @param OrderLine[] $lines
     */
    public function saleTypeId(array $lines): int
    {
        $first = $lines[0] ?? null;

        return $first === null ? 0 : $first->saleTypeId();
    }

    private function productName(ProductClass $productClass): string
    {
        $product = $productClass->getProduct();

        return $product === null ? '' : (string) $product->getName();
    }

    /**
     * 規格と商品の公開状態。EC-CUBE の ProductStatusValidator / ClassCategoryValidator と同じ規則。
     */
    private function assertOnSale(ProductClass $productClass, string $name): void
    {
        if (!$productClass->isVisible()) {
            throw new OrderRejectedException(sprintf(OrderToolMessages::ITEM_NOT_ON_SALE, $name));
        }

        $product = $productClass->getProduct();
        $status = $product === null ? null : $product->getStatus();
        if ($status === null || (int) $status->getId() !== ProductStatus::DISPLAY_SHOW) {
            throw new OrderRejectedException(sprintf(OrderToolMessages::ITEM_NOT_ON_SALE, $name));
        }
    }

    /**
     * 注文対象外の商品（除外カテゴリ・ダウンロード商品）を拒否する。
     *
     * カタログ系ツールは除外カテゴリだけを隠すが、注文系はダウンロード商品も
     * 対象外にする（OpenAI の物理商品限定要件 5.1 / G11）。
     */
    private function assertOrderable(ProductClass $productClass, string $name): void
    {
        if ($this->exclusionPolicy === null) {
            return;
        }

        $connection = null;
        if ($this->entityManager !== null) {
            try {
                $connection = $this->entityManager->getConnection();
            } catch (\Throwable) {
                $connection = null;
            }
        }

        if ($this->exclusionPolicy->isOrderProductClassExcluded($productClass, $connection)) {
            throw new OrderRejectedException(sprintf(OrderToolMessages::ITEM_NOT_ORDERABLE, $name));
        }
    }

    /**
     * 在庫。在庫無制限の規格は常に通す（EC-CUBE の StockMultipleValidator と同じ）。
     */
    private function assertStock(ProductClass $productClass, int $quantity, string $name): void
    {
        if ($productClass->isStockUnlimited()) {
            return;
        }

        $stock = (int) $productClass->getStock();
        if ($stock < $quantity) {
            throw new OrderRejectedException(sprintf(OrderToolMessages::ITEM_OUT_OF_STOCK, $name, $stock));
        }
    }

    /**
     * 販売制限（null は制限なし）。
     */
    private function assertSaleLimit(ProductClass $productClass, int $quantity, string $name): void
    {
        $limit = $productClass->getSaleLimit();
        if ($limit === null) {
            return;
        }

        if ($quantity > (int) $limit) {
            throw new OrderRejectedException(
                sprintf(OrderToolMessages::ITEM_OVER_SALE_LIMIT, $name, (int) $limit)
            );
        }
    }

    private function saleTypeIdOf(ProductClass $productClass): int
    {
        $saleType = $productClass->getSaleType();

        return $saleType === null ? 0 : (int) $saleType->getId();
    }
}
