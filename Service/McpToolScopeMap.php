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

use Plugin\AiChatAssistant42\Service\McpOAuthScopes;

/**
 * MCP ツール / JSON-RPC メソッドごとの必要 scope。
 *
 * ツール名 → scope の対応はここが唯一の正本。OAuth トークンで認証した
 * 呼び出しにだけ適用する（静的トークンは管理用なので制限しない）。
 * ツールを追加したら必ず 1 行足すこと。足し忘れは
 * Tests/Unit/Service/McpToolScopeMapTest.php が検出する。
 *
 * 注文の読み取り（`get_order_history` / `get_order_detail`）は `orders.read`、
 * 注文の書き込み（`prepare_order` / `place_order`）は `orders.write`。
 * 参照だけの同意で発注まで通らないように分けている。
 */
final class McpToolScopeMap
{
    /** @var array<string, string> */
    private const TOOL_SCOPES = [
        'search_products' => McpOAuthScopes::CATALOG_READ,
        'get_product_detail' => McpOAuthScopes::CATALOG_READ,
        'get_stock' => McpOAuthScopes::CATALOG_READ,
        'get_categories' => McpOAuthScopes::CATALOG_READ,
        'get_category_products' => McpOAuthScopes::CATALOG_READ,
        'get_tags' => McpOAuthScopes::CATALOG_READ,
        'search_by_tag' => McpOAuthScopes::CATALOG_READ,
        'get_order_history' => McpOAuthScopes::ORDERS_READ,
        'get_order_detail' => McpOAuthScopes::ORDERS_READ,
        'prepare_order' => McpOAuthScopes::ORDERS_WRITE,
        'place_order' => McpOAuthScopes::ORDERS_WRITE,
    ];


    /**
     * ツール 1 件に必要な scope。未知のツール名は null を返す。
     *
     * 未知のツール名は ProductToolExecutor 側で「Unknown tool」エラーになるため、
     * scope 判定で先回りして拒否しない（存在しない権限を要求しない）。
     */
    public static function forTool(string $toolName): ?string
    {
        return self::TOOL_SCOPES[$toolName] ?? null;
    }

    /**
     * JSON-RPC メソッド単位の必要 scope。
     *
     * tools/call だけがツール固有の scope を要求する。initialize / tools/list /
     * notifications/* / ping などは「有効なトークンであれば可」なので null を返す。
     */
    public static function forMethod(string $method, ?string $toolName = null): ?string
    {
        if ($method !== 'tools/call' || $toolName === null || $toolName === '') {
            return null;
        }

        return self::forTool($toolName);
    }

    /**
     * 対応表そのもの（テストで定義との突き合わせに使う）。
     *
     * @return array<string, string>
     */
    public static function all(): array
    {
        return self::TOOL_SCOPES;
    }
}
