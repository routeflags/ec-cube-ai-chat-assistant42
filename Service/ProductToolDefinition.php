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

/**
 * AI ツール定義の値オブジェクト。
 *
 * ProductRepository からツールスキーマを分離し、
 * 重複定義を排除して単一の正本とする。
 * Claude / OpenAI 互換のツール定義を返す。
 *
 * 商品カタログ 7 ツール（OAuth `catalog.read`）と、会員本人の注文を読む 2 ツール（OAuth `orders.read`）、
 * 注文を書く 2 ツール（OAuth `orders.write`）で構成する。
 * `/mcp` は全リクエストで有効な資格情報を要求するため、商品カタログも `oauth2` を宣言する。
 */
final class ProductToolDefinition
{
    /**
     * 全ツール共通の安全注釈。
     *
     * 本サーバーは店舗の商品カタログを読むだけで、状態を変えない。
     * 外部ネットワークも参照しない（自店舗 DB の閉じた範囲）。
     * ChatGPT / Claude の審査では、この注釈が実挙動と一致していることが確認される。
     */
    private const READ_ONLY_ANNOTATIONS = [
        'readOnlyHint' => true,
        'destructiveHint' => false,
        'openWorldHint' => false,
    ];

    /**
     * ツールごとの認可要件（OpenAI は `_meta.securitySchemes` を読む）。
     *
     * 商品カタログ 7 ツールも `/mcp` 自体が認証必須（未認証は 401）なので
     * `oauth2` + `catalog.read` を宣言する。#23 の決定（全リクエストで有効な資格情報を要求）と宣言を一致させる。
     * 注文系（会員固有）は `['type' => 'oauth2', 'scopes' => [...]]` を宣言する。
     * サーバー全体でまとめて指定せずツール単位で宣言するのは、後から個別に
     * 厳しくするため（OpenAI の推奨）。
     */
    private const CATALOG_SECURITY = [[
        'type' => 'oauth2',
        'scopes' => [McpOAuthScopes::CATALOG_READ],
    ]];

    /**
     * 会員本人のデータを返すツールの認可要件。
     *
     * scope の値は McpToolScopeMap（OAuth トークンの scope 検査）と同じ定数を指す。
     * ここだけ別名にすると「宣言は oauth2 なのに scope 判定は別物」という
     * ずれが生まれるため、正本は McpOAuthScopes に置く。
     */
    private const MEMBER_SECURITY = [[
        'type' => 'oauth2',
        'scopes' => [McpOAuthScopes::ORDERS_READ],
    ]];

    /**
     * 注文を書くツールの認可要件（`orders.write`）。
     *
     * 読み取り（`orders.read`）と分けるのは、注文履歴を見せるだけの同意で
     * 発注まで通ってしまうことを防ぐため。
     */
    private const ORDERS_WRITE_SECURITY = [[
        'type' => 'oauth2',
        'scopes' => [McpOAuthScopes::ORDERS_WRITE],
    ]];

    /**
     * 状態を変えるが取り消せる道具（下見）の注釈。
     *
     * `prepare_order` は DB のドラフトを作るだけで、注文は作らない。
     */
    private const PREPARE_ANNOTATIONS = [
        'readOnlyHint' => false,
        'destructiveHint' => false,
        'openWorldHint' => false,
    ];

    /**
     * 状態を変え、取り消せない道具（注文確定）の注釈。
     *
     * 同じ token で 2 回目は失敗する（単発）ので idempotent でもない。
     */
    private const PLACE_ANNOTATIONS = [
        'readOnlyHint' => false,
        'destructiveHint' => true,
        'idempotentHint' => false,
        'openWorldHint' => false,
    ];

    /**
     * @var array<int, array{
     *     type: string,
     *     name: string,
     *     title: string,
     *     description: string,
     *     annotations: array{readOnlyHint: bool, destructiveHint: bool, openWorldHint: bool, idempotentHint?: bool},
     *     security_schemes: array,
     *     input_schema: array
     * }>
     */
    private const DEFINITIONS = [
        [
            'type' => 'function',
            'name' => 'search_products',
            'title' => '商品を検索する',
            'description' => '商品名・検索ワード・商品コードを対象にキーワード検索し、カテゴリでも絞り込めます。'
                . '結果は関連性の高い順です。'
                . '0 件のときは語を短くする・別の言い方やブランド名・型番に変えると見つかりやすくなります。'
                . '価格は税抜価格です。'
                . '各商品の url は、ショップの商品詳細ページの絶対 URL です。',
            'annotations' => self::READ_ONLY_ANNOTATIONS,
            'security_schemes' => self::CATALOG_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'keyword' => [
                        'type' => 'string',
                        'description' => '検索キーワード。複数の語は空白で区切って指定でき、'
                            . 'すべての語を含む商品を優先、見つからないときは一部の語でも検索します。'
                            . '大文字小文字・全角半角は区別しません。'
                            . '短い語や商品名の一部でも検索できます。',
                    ],
                    'category_id' => ['type' => 'integer', 'description' => 'カテゴリ ID'],
                    'limit' => ['type' => 'integer', 'description' => '取得件数上限（デフォルト: 20、最大: 100）', 'default' => 20],
                    'offset' => ['type' => 'integer', 'description' => '関連性順の何件目から取得するか（デフォルト: 0）', 'default' => 0],
                ],
            ],
        ],
        [
            'type' => 'function',
            'name' => 'get_product_detail',
            'title' => '商品の詳細を取得する',
            'description' => '1 商品の詳細を返します。規格・在庫・カテゴリ・画像・タグを含みます。'
                . '価格は税抜価格です（EC-CUBE の price02 は税抜保存）。'
                . 'url は、ショップの商品詳細ページの絶対 URL です。',
            'annotations' => self::READ_ONLY_ANNOTATIONS,
            'security_schemes' => self::CATALOG_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'product_id' => ['type' => 'integer', 'description' => '商品 ID'],
                ],
                'required' => ['product_id'],
            ],
        ],
        [
            'type' => 'function',
            'name' => 'get_stock',
            'title' => '在庫を確認する',
            'description' => '商品 ID に対する規格（product_class）ごとの在庫数を返します。'
                . '価格は税抜価格です。',
            'annotations' => self::READ_ONLY_ANNOTATIONS,
            'security_schemes' => self::CATALOG_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'product_id' => ['type' => 'integer', 'description' => '商品 ID'],
                ],
                'required' => ['product_id'],
            ],
        ],
        [
            'type' => 'function',
            'name' => 'get_categories',
            'title' => 'カテゴリ一覧を取得する',
            'description' => 'カテゴリ階層を返します。parent_id を指定すると、その子カテゴリのみを返します。',
            'annotations' => self::READ_ONLY_ANNOTATIONS,
            'security_schemes' => self::CATALOG_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'parent_id' => ['type' => 'integer', 'description' => '親カテゴリ ID（省略時はルートカテゴリ）'],
                ],
            ],
        ],
        [
            'type' => 'function',
            'name' => 'get_category_products',
            'title' => 'カテゴリの商品を取得する',
            'description' => '指定カテゴリに属する商品一覧を返します。'
                . '価格は税抜価格です。各商品の url は、ショップの商品詳細ページの絶対 URL です。',
            'annotations' => self::READ_ONLY_ANNOTATIONS,
            'security_schemes' => self::CATALOG_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'category_id' => ['type' => 'integer', 'description' => 'カテゴリ ID'],
                    'limit' => ['type' => 'integer', 'description' => '取得件数上限（デフォルト: 50）', 'default' => 50],
                    'offset' => ['type' => 'integer', 'description' => 'オフセット（デフォルト: 0）', 'default' => 0],
                ],
                'required' => ['category_id'],
            ],
        ],
        [
            'type' => 'function',
            'name' => 'get_tags',
            'title' => 'タグ一覧を取得する',
            'description' => '登録されている全タグを返します。',
            'annotations' => self::READ_ONLY_ANNOTATIONS,
            'security_schemes' => self::CATALOG_SECURITY,
            'input_schema' => ['type' => 'object', 'properties' => []],
        ],
        [
            'type' => 'function',
            'name' => 'search_by_tag',
            'title' => 'タグの商品を検索する',
            'description' => '指定タグに紐づく商品一覧を返します。'
                . '価格は税抜価格です。各商品の url は、ショップの商品詳細ページの絶対 URL です。',
            'annotations' => self::READ_ONLY_ANNOTATIONS,
            'security_schemes' => self::CATALOG_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'tag_id' => ['type' => 'integer', 'description' => 'タグ ID'],
                    'limit' => ['type' => 'integer', 'description' => '取得件数上限（デフォルト: 20）', 'default' => 20],
                    'offset' => ['type' => 'integer', 'description' => 'オフセット（デフォルト: 0）', 'default' => 0],
                ],
                'required' => ['tag_id'],
            ],
        ],
        [
            'type' => 'function',
            'name' => 'get_order_history',
            'title' => '注文履歴を取得する',
            'description' => 'ログイン中の会員自身の注文を新しい順に返します。金額は税込・日本円です。'
                . '会員のログイン（OAuth）が必要で、返るのはその会員の注文だけです。'
                . '商品明細は先頭 3 行までの要約と、載せなかった行数（items_omitted）を返します。'
                . '明細全件は get_order_detail で取得します。',
            'annotations' => self::READ_ONLY_ANNOTATIONS,
            'security_schemes' => self::MEMBER_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'limit' => [
                        'type' => 'integer',
                        'description' => '取得件数上限（デフォルト: 5、最大: 20）',
                        'default' => 5,
                    ],
                ],
            ],
        ],
        [
            'type' => 'function',
            'name' => 'get_order_detail',
            'title' => '注文の詳細を取得する',
            'description' => '注文番号を指定して、ログイン中の会員自身の注文 1 件を返します。'
                . '金額は税込・日本円です。会員のログイン（OAuth）が必要です。'
                . '他人の注文番号を指定した場合も「見つからない」として扱います。'
                . '配送先は都道府県と住所1の先頭 20 文字までで、番地以降・氏名・連絡先は返しません。',
            'annotations' => self::READ_ONLY_ANNOTATIONS,
            'security_schemes' => self::MEMBER_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'order_no' => [
                        'type' => 'string',
                        'description' => '注文番号（get_order_history が返す order_no）',
                    ],
                ],
                'required' => ['order_no'],
            ],
        ],
        [
            'type' => 'function',
            'name' => 'prepare_order',
            'title' => '注文内容を確かめる（まだ注文しない）',
            'description' => '注文の明細・金額（税込・日本円、送料と手数料を含む）を確かめ、'
                . '確定用の一度きりの token を返します。この時点ではまだ注文は成立しません。'
                . '注文は OAuth で認証した会員本人のものとして扱い、会員 ID は引数では受け取りません。'
                . '届け先は会員の既定の届け先を使います（引数では指定できません）。'
                . '返った token を place_order に渡すと注文が確定します。token は 15 分で失効し、1 回だけ使えます。'
                . '商品は規格（product_class）単位で指定し、配送は 1 つだけです。',
            'annotations' => self::PREPARE_ANNOTATIONS,
            'security_schemes' => self::ORDERS_WRITE_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'items' => [
                        'type' => 'array',
                        'description' => '注文する明細（1 件以上）',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'product_class_id' => [
                                    'type' => 'integer',
                                    'description' => '規格（product_class）の ID。get_stock が返す class_id',
                                ],
                                'quantity' => [
                                    'type' => 'integer',
                                    'description' => '数量（1 以上の整数）',
                                ],
                            ],
                            'required' => ['product_class_id', 'quantity'],
                        ],
                    ],
                ],
                'required' => ['items'],
            ],
        ],
        [
            'type' => 'function',
            'name' => 'place_order',
            'title' => '注文を確定する',
            'description' => 'prepare_order が返した token で注文を確定します。取り消せません。'
                . 'token は 1 回だけ使え、15 分で失効します。注文は OAuth で認証した会員本人のものとなり、'
                . '会員 ID は引数では受け取りません。'
                . '金額が prepare_order の提示額と変わっていた場合は確定せず、やり直しを求めます。',
            'annotations' => self::PLACE_ANNOTATIONS,
            'security_schemes' => self::ORDERS_WRITE_SECURITY,
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'token' => [
                        'type' => 'string',
                        'description' => 'prepare_order が返した token（15 分で失効、1 回だけ）',
                    ],
                ],
                'required' => ['token'],
            ],
        ],
    ];

    private function __construct()
    {
    }

    /**
     * @return array<int, array{
     *     type: string,
     *     name: string,
     *     title: string,
     *     description: string,
     *     annotations: array{readOnlyHint: bool, destructiveHint: bool, openWorldHint: bool, idempotentHint?: bool},
     *     security_schemes: array,
     *     input_schema: array
     * }>
     */
    public static function all(): array
    {
        return array_map(static function (array $definition): array {
            $definition['input_schema'] = self::normalizeSchema($definition['input_schema']);

            return $definition;
        }, self::DEFINITIONS);
    }

    /**
     * JSON Schema の「オブジェクトであるべき空配列」を object にする。
     *
     * PHP の空配列は json_encode で `[]` になり、JSON Schema の `properties` が
     * 配列として出力される。実際に公式 MCP SDK のクライアントが `tools/list` の
     * 検証で落ちた（get_tags が引数なしのため該当）。ChatGPT 側でも同じ検証を
     * 行う可能性があるため、ここで 1 か所だけ直す。
     *
     * @param mixed $schema
     *
     * @return mixed
     */
    private static function normalizeSchema(mixed $schema)
    {
        if (!is_array($schema)) {
            return $schema;
        }

        if (array_key_exists('properties', $schema)) {
            $schema['properties'] = self::normalizeMap($schema['properties']);
        }

        return $schema;
    }

    /**
     * `properties` は JSON では常に object。空のときだけ stdClass にする。
     *
     * @param mixed $map
     *
     * @return mixed
     */
    private static function normalizeMap(mixed $map)
    {
        if (!is_array($map)) {
            return $map;
        }

        if ($map === []) {
            return new \stdClass();
        }

        foreach ($map as $key => $value) {
            $map[$key] = self::normalizeSchema($value);
        }

        return $map;
    }
}
