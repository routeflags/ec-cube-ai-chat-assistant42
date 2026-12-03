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

use InvalidArgumentException;
use Plugin\AiChatAssistant42\Repository\ProductRepository;

/**
 * AI ツール実行の Facade。
 *
 * ProductRepository を委譲保持し、ツール名から対応する
 * リポジトリメソッドへディスパッチする責務を持つ。呼び出し前に
 * ProductToolDefinition の `input_schema.required` で必須引数を検証する。
 * DBAL QueryBuilder の詳細はリポジトリ側に留め、
 * サービス層へ漏らさない。
 */
class ProductToolExecutor
{
    /**
     * 必須引数の不足時に、呼び出し元（AI）の次の行動を促す補足。
     *
     * どの引数が必須かの正本は ProductToolDefinition の input_schema.required で、
     * ここは「不足したときにどう案内するか」だけを持つ。
     */
    private const MISSING_ARGUMENT_HINTS = [
        'tag_id' => ' Call get_tags first to obtain available tag IDs.',
    ];

    public function __construct(
        private ProductRepository $productRepository
    ) {
    }

    /**
     * @param array<string, mixed> $args
     * @return array<mixed>
     */
    public function execute(string $name, array $args): array
    {
        $missing = $this->findMissingRequiredArgument($name, $args);
        if ($missing !== null) {
            // 例外ではなく、AI がそのまま読み返せる形で返す（ターンを止めない）
            return ['error' => $missing];
        }

        return match ($name) {
            'search_products' => $this->executeSearchProducts($args),
            'get_product_detail' => $this->executeGetProductDetail($args),
            'get_stock' => $this->executeGetStock($args),
            'get_categories' => $this->executeGetCategories($args),
            'get_category_products' => $this->executeGetCategoryProducts($args),
            'get_tags' => $this->executeGetTags(),
            'search_by_tag' => $this->executeSearchByTag($args),
            default => throw new InvalidArgumentException(sprintf('Unknown tool: %s', $name)),
        };
    }

    /**
     * 必須引数の不足を検出し、利用者向けのエラーメッセージを返す（足りていれば null）。
     *
     * 必須判定はツール定義を正本とする。未設定・null・空文字を「不足」とみなし、
     * `(int) null = 0` のような黙った変換（誤った商品 ID での推測）を起こさない。
     */
    private function findMissingRequiredArgument(string $name, array $args): ?string
    {
        foreach ($this->requiredArguments($name) as $key) {
            if (!array_key_exists($key, $args) || $args[$key] === null || $args[$key] === '') {
                return $key . ' is required.' . (self::MISSING_ARGUMENT_HINTS[$key] ?? '');
            }
        }

        return null;
    }

    /**
     * ツール定義（ProductToolDefinition）から必須引数名を取得する。
     *
     * @return string[]
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    private function requiredArguments(string $name): array
    {
        foreach (ProductToolDefinition::all() as $definition) {
            if ($definition['name'] === $name) {
                return $definition['input_schema']['required'] ?? [];
            }
        }

        // 未知のツール名はここでは判定せず、execute() の match で例外にする
        return [];
    }

    private function executeSearchProducts(array $args): array
    {
        return $this->productRepository->search(
            $args['keyword'] ?? '',
            isset($args['category_id']) ? (int) $args['category_id'] : null,
            (int) ($args['limit'] ?? 20),
            (int) ($args['offset'] ?? 0)
        );
    }

    private function executeGetProductDetail(array $args): array
    {
        return $this->productRepository->getDetail((int) $args['product_id']) ?? ['error' => 'Product not found'];
    }

    private function executeGetStock(array $args): array
    {
        return $this->productRepository->getStock((int) $args['product_id']);
    }

    private function executeGetCategories(array $args): array
    {
        return $this->productRepository->getCategories(
            isset($args['parent_id']) ? (int) $args['parent_id'] : null
        );
    }

    private function executeGetCategoryProducts(array $args): array
    {
        return $this->productRepository->getCategoryProducts(
            (int) $args['category_id'],
            (int) ($args['limit'] ?? 50),
            (int) ($args['offset'] ?? 0)
        );
    }

    private function executeGetTags(): array
    {
        return $this->productRepository->getTags();
    }

    private function executeSearchByTag(array $args): array
    {
        return $this->productRepository->searchByTag(
            (int) $args['tag_id'],
            (int) ($args['limit'] ?? 20),
            (int) ($args['offset'] ?? 0)
        );
    }
}
