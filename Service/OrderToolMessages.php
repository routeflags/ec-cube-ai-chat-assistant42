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
 * 注文系ツール（prepare_order / place_order）が AI に返す文言。
 *
 * 1 か所に集める理由は 2 つ。
 *
 * - AI が読んで次の行動を決める文章なので、「同じ状況で文言が茫れる」ことを避けたい。
 *   在庫・上限・金額変更は利用者の次の行動が違うため別の文言にし、
 *   支払方法の設定不備は理由を漏らさないよう 1 つの汎用文言にする（D-11）。
 * - テストが文言そのものを固定する。文字列を各クラスに散らすと、
 *   「どのメッセージが契約なのか」が読めなくなる。
 */
final class OrderToolMessages
{
    /** 会員を特定できない（未ログイン・静的トークン）ときの応答。読み取り系と同一文言。 */
    public const MEMBER_LOGIN_REQUIRED = 'This tool requires member login (OAuth).'
        . ' Connect with OAuth so the shop can identify the member;'
        . ' a static MCP token cannot name a member.';

    /** OAuth は通ったが会員が消えている場合。 */
    public const MEMBER_NOT_FOUND = 'This member account is no longer available. Connect with OAuth again.';

    /** items が空・未指定。 */
    public const ITEMS_EMPTY = 'items must not be empty.';

    /** items[i].product_class_id が無い・不正。 */
    public const ITEM_PRODUCT_CLASS_REQUIRED = 'items[%d].product_class_id is required.';

    /** items[i].quantity が正の整数でない。 */
    public const ITEM_QUANTITY_INVALID = 'items[%d].quantity must be a positive integer.';

    /** 規格が存在しない・削除されている。 */
    public const ITEM_PRODUCT_CLASS_UNAVAILABLE = 'Product class %d is not available.';

    /** 規格または商品が非公開。 */
    public const ITEM_NOT_ON_SALE = 'Product "%s" is not on sale.';

    /** 除外カテゴリ・ダウンロード商品など、注文対象外の商品。 */
    public const ITEM_NOT_ORDERABLE = 'Product "%s" is not available for ordering through this assistant.';

    /** 在庫不足。 */
    public const ITEM_OUT_OF_STOCK = 'Not enough stock for "%s". Available: %d.';

    /** 販売制限（sale_limit）超過。 */
    public const ITEM_OVER_SALE_LIMIT = 'Quantity exceeds the sale limit for "%s". Limit: %d.';

    /**
     * 1 注文 1 販売種別。
     *
     * EC-CUBE 本体は販売種別ごとに配送（Shipping）を作る。本ツールは 1 配送のみなので、
     * 混在を受け取ると構造の違う注文を黙って作ってしまう。
     */
    public const ITEMS_MULTIPLE_SALE_TYPES = 'Items of different sale types cannot be ordered together.'
        . ' Split them into separate orders.';

    /** 届け先（都道府県と住所1）が埋まらない。 */
    public const SHIPPING_REQUIRED = 'This member has no shipping address. Ask the shop to register one.';

    /** 届け先の都道府県が存在しない。 */
    public const SHIPPING_PREF_UNKNOWN = 'Unknown prefecture for the shipping address.';

    /**
     * 支払方法の設定不備（未設定・取得不可・非表示・クラス違い・配送対象外）。
     *
     * 理由の詳細はログにだけ出す。設定ミスを AI 経由で店舗の利用者に晒さないため（D-11）。
     * ただし「何をすればよいか」は伝える（店舗に有効化を依頼する）。
     */
    public const ORDERING_UNAVAILABLE = 'Ordering is not available on this shop. Ask the shop to enable ordering.';

    /** プラグインの上限額（税・送料・手数料込みの total）。 */
    public const TOTAL_LIMIT = 'Order total exceeds the limit (50000 JPY).';

    /** 支払方法の `rule_max` 超過。 */
    public const PAYMENT_LIMIT = 'Order total exceeds the payment limit.';

    /** 支払方法の `rule_min` 未満。 */
    public const PAYMENT_MINIMUM = 'Order total is below the payment limit.';

    /** token 不正・期限切れ・使用済み・他人の token（区別しない、D-04）。 */
    public const DRAFT_NOT_FOUND = 'Draft not found. Call prepare_order again.';

    /** 提示額と再計算額が違う。 */
    public const PRICES_CHANGED = 'Prices have changed. Call prepare_order again.';

    /** 購入フローがその他の理由で受注を拒否した。 */
    public const ORDER_NOT_ACCEPTED = 'This order could not be accepted. Call prepare_order again.';

    /** 想定外の例外。内部情報を含めない。 */
    public const UNEXPECTED_ERROR = 'The order could not be placed. Please try again later.';

    /** 書込みサービスが DI されていない（カタログだけの構成）。 */
    public const ORDER_FEATURE_UNAVAILABLE = 'Ordering is not available on this server.';

    /** prepare_order 応答の note。 */
    public const PREPARE_NOTE = 'This is not an order yet. Show these amounts to the user and call place_order'
        . ' with this token within 15 minutes to place it. The token works only once.';

    /** place_order 応答の note。 */
    public const PLACED_NOTE = 'The order is placed and cannot be cancelled from this chat.'
        . ' Ask the shop to change it if needed.';
}
