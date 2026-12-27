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
 * OAuth のスコープ集合。
 *
 * カタログは公開のまま、注文の読み取りと書き込みを分けて発行できるようにする。
 */
final class McpOAuthScopes
{
    public const CATALOG_READ = 'catalog.read';
    public const ORDERS_READ = 'orders.read';
    public const ORDERS_WRITE = 'orders.write';

    public const ALL = [self::CATALOG_READ, self::ORDERS_READ, self::ORDERS_WRITE];

    /**
     * 同意画面に出す表示名と説明。
     *
     * 文言は仮（設計書 10 章の未決事項: 法務確認）。
     */
    public const LABELS = [
        self::CATALOG_READ => [
            'label' => '商品情報の参照',
            'description' => '商品名・価格・在庫などの商品情報を参照します。',
        ],
        self::ORDERS_READ => [
            'label' => '注文履歴の参照',
            'description' => '会員の注文履歴と注文内容を参照します。',
        ],
        self::ORDERS_WRITE => [
            'label' => '注文の下見・確定',
            'description' => '注文内容の確認（下見）と注文の確定を行います。',
        ],
    ];

    /**
     * 空白区切りの scope 文字列を配列にし、未知の scope を拒否する。
     *
     * @return array<int, string>
     */
    public static function parse(string $raw): array
    {
        $parts = preg_split('/\s+/', trim($raw)) ?: [];
        $scopes = [];
        foreach ($parts as $scope) {
            if ($scope === '') {
                continue;
            }
            if (!in_array($scope, self::ALL, true)) {
                throw new McpOAuthException('invalid_scope', 'Unknown scope: ' . $scope);
            }
            $scopes[$scope] = true;
        }

        if ($scopes === []) {
            throw new McpOAuthException('invalid_scope', 'At least one scope is required');
        }

        return array_keys($scopes);
    }

    /**
     * 要求された scope と発行可能な scope の積を返す。
     *
     * @param array<int, string> $requested
     * @param array<int, string> $allowed
     *
     * @return array<int, string>
     */
    public static function intersect(array $requested, array $allowed): array
    {
        return array_values(array_intersect($requested, $allowed));
    }

    /**
     * scope が要求された権限を満たすか。
     *
     * @param array<int, string> $granted
     */
    public static function covers(array $granted, string $required): bool
    {
        return in_array($required, $granted, true);
    }

    /**
     * 同意画面用に scope を表示用の配列にする。
     *
     * ラベル未定義の scope は値そのものを表示する（`parse()` が未知 scope を拒否するため
     * 通常は起こらないが、将来 scope を増やした際に画面が壊れないようにする）。
     *
     * @param array<int, string> $scopes
     *
     * @return array<int, array{scope: string, label: string, description: string}>
     */
    public static function describe(array $scopes): array
    {
        $described = [];
        foreach ($scopes as $scope) {
            $labels = self::LABELS[$scope] ?? ['label' => $scope, 'description' => ''];
            $described[] = [
                'scope' => $scope,
                'label' => $labels['label'],
                'description' => $labels['description'],
            ];
        }

        return $described;
    }
}
