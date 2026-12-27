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
use Eccube\Repository\OrderRepository;
use InvalidArgumentException;
use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Repository\ProductRepository;

/**
 * AI ツール実行の Facade。
 *
 * ProductRepository を委譲保持し、ツール名から対応する
 * リポジトリメソッドへディスパッチする責務を持つ。呼び出し前に
 * ProductToolDefinition の `input_schema.required` で必須引数を検証する。
 * DBAL QueryBuilder の詳細はリポジトリ側に留め、
 * サービス層へ漏らさない。
 *
 * 注文系ツール（get_order_history / get_order_detail / prepare_order / place_order）だけは
 * 「誰の注文か」を呼び出し元から受け取る必要があるため、execute() の第 3 引数 $customerId を使う。
 * 会員 ID は OAuth トークンに紐づく値であり、ツール引数からは受け取らない
 * （AI が他人の会員 ID を指定できてしまうため。引数 `customer_id` は黙って無視する）。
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

    /** 会員本人のデータを返すツール・会員本人の注文を作るツール。会員 ID が無い呼び出しでは実行しない。 */
    private const MEMBER_REQUIRED_TOOLS = [
        'get_order_history',
        'get_order_detail',
        'prepare_order',
        'place_order',
    ];

    /** 会員を特定できない（静的トークン・無認証）場合の応答。 */
    private const MEMBER_LOGIN_REQUIRED = OrderToolMessages::MEMBER_LOGIN_REQUIRED;

    /** OrderRepository 未注入時の応答（商品カタログだけで動く構成）。 */
    private const ORDER_FEATURE_UNAVAILABLE = 'Order lookup is not configured on this server.';

    /** 注文書き込みサービスが未注入時の応答（カタログだけで動く構成）。 */
    private const ORDER_WRITE_UNAVAILABLE = OrderToolMessages::ORDER_FEATURE_UNAVAILABLE;

    /**
     * 他人の注文番号・存在しない注文番号の共通応答。
     *
     * 両者を区別すると「その注文番号が存在するか」が漏れるため、
     * 会員条件をクエリに入れたうえで同じ文言を返す。
     */
    private const ORDER_NOT_FOUND = 'Order not found.';

    /**
     * 購入処理中・決済処理中（注文番号が未採番のドラフト）を隠す
     * Doctrine フィルタ。
     *
     * マイページの購入履歴と同じ規則（MypageController も同じ
     * フィルタを有効化している）。フィルタ名と既定の有効/無効は
     * app/config/eccube/packages/doctrine.yaml が正本。
     */
    private const INCOMPLETE_ORDER_FILTER = 'incomplete_order_status_hidden';

    /** get_order_history の既定件数・上限。 */
    private const ORDER_HISTORY_DEFAULT_LIMIT = 5;
    private const ORDER_HISTORY_MAX_LIMIT = 20;

    /** 履歴に載せる商品明細の行数。残りは件数（items_omitted）だけ返す。 */
    private const ORDER_SUMMARY_LINES = 3;

    /** 住所1を返す文字数上限（番地以降を返さないための防御）。 */
    private const ADDRESS_PREVIEW_LENGTH = 20;

    /** 日時の応答フォーマット（店舗のタイムゾーン）。 */
    private const DATETIME_FORMAT = 'Y-m-d H:i:s';

    public function __construct(
        private ProductRepository $productRepository,
        private ?OrderRepository $orderRepository = null,
        private ?EntityManagerInterface $entityManager = null,
        private ?OrderPreparationService $orderPreparationService = null,
        private ?OrderPlacementService $orderPlacementService = null,
    ) {
    }

    /**
     * ツールを実行する。
     *
     * @param array<string, mixed> $args
     * @param int|null             $customerId OAuth で認証した会員 ID（無認証は null）
     * @param string               $channel    注文の経路（`place_order` のドラフトに記録する）
     *
     * @return array<mixed>
     */
    public function execute(
        string $name,
        array $args,
        ?int $customerId = null,
        string $channel = OrderDraft::CHANNEL_MCP_DIRECT
    ): array {
        $missing = $this->findMissingRequiredArgument($name, $args);
        if ($missing !== null) {
            // 例外ではなく、AI がそのまま読み返せる形で返す（ターンを止めない）
            return ['error' => $missing];
        }

        // 会員 ID が無いと「誰の注文か」を決められない。引数が揃っていても実行しない。
        // 引数検証を先に置くのは、必須引数の正本がツール定義側にあるという
        // 一つの規則（findMissingRequiredArgument）を全ツールで崩さないため。
        if ($customerId === null && in_array($name, self::MEMBER_REQUIRED_TOOLS, true)) {
            return ['error' => self::MEMBER_LOGIN_REQUIRED];
        }

        return match ($name) {
            'search_products' => $this->executeSearchProducts($args),
            'get_product_detail' => $this->executeGetProductDetail($args),
            'get_stock' => $this->executeGetStock($args),
            'get_categories' => $this->executeGetCategories($args),
            'get_category_products' => $this->executeGetCategoryProducts($args),
            'get_tags' => $this->executeGetTags(),
            'search_by_tag' => $this->executeSearchByTag($args),
            'get_order_history' => $this->executeGetOrderHistory($args, (int) $customerId),
            'get_order_detail' => $this->executeGetOrderDetail($args, (int) $customerId),
            'prepare_order' => $this->executePrepareOrder($args, (int) $customerId),
            'place_order' => $this->executePlaceOrder($args, (int) $customerId, $channel),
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

    // ================================================================
    //  注文（会員本人の読み取り専用）
    // ================================================================

    /**
     * 会員自身の注文履歴を新しい順に返す。
     *
     * 会員での絞り込みは必ずクエリ条件（findBy の criteria）に入れる。
     * 取得後に PHP 側で Customer を比較する形にすると、
     * 条件を書き忘れたときに全件が AI へ渡ってしまう。
     *
     * @param array<string, mixed> $args
     *
     * @return array<mixed>
     */
    private function executeGetOrderHistory(array $args, int $customerId): array
    {
        if ($this->orderRepository === null || $this->entityManager === null) {
            return ['error' => self::ORDER_FEATURE_UNAVAILABLE];
        }

        // 注文番号が未採番のドラフト（購入手続きの途中で作られる受注）は
        // マイページ同様に履歴へ出さない。素の findBy のままだと、
        // 途中離脱したカートが「注文番号なし・購入処理中」で並ぶ。
        $orders = $this->withoutIncompleteOrders(
            fn (): array => $this->orderRepository->findBy(
                ['Customer' => $customerId],
                ['order_date' => 'DESC'],
                $this->normalizeOrderLimit($args['limit'] ?? null)
            )
        );

        $history = [];
        foreach ($orders as $order) {
            $history[] = $this->orderSummary($order);
        }

        return $history;
    }

    /**
     * 会員自身の注文 1 件を返す。
     *
     * 注文番号だけを条件にせず会員も条件に入れる。他人の注文番号を渡された場合は
     * 「存在しない」と同じ応答（ORDER_NOT_FOUND）になるので、注文の有無を漏らさない。
     *
     * @param array<string, mixed> $args
     *
     * @return array<mixed>
     */
    private function executeGetOrderDetail(array $args, int $customerId): array
    {
        if ($this->orderRepository === null || $this->entityManager === null) {
            return ['error' => self::ORDER_FEATURE_UNAVAILABLE];
        }

        $orderNo = trim((string) $args['order_no']);
        if ($orderNo === '') {
            return ['error' => self::ORDER_NOT_FOUND];
        }

        $order = $this->withoutIncompleteOrders(
            fn (): ?object => $this->orderRepository->findOneBy([
                'order_no' => $orderNo,
                'Customer' => $customerId,
            ])
        );

        if (!is_object($order)) {
            return ['error' => self::ORDER_NOT_FOUND];
        }

        return $this->orderDetail($order);
    }

    // ================================================================
    //  注文（会員本人の書き込み）
    // ================================================================

    /**
     * 注文の下見（まだ注文しない）。
     *
     * 会員は OAuth トークンの `$customerId` だけで決まる。引数に `customer_id` が
     * 入っていても読まない（他人の注文を作れる経路を残さない）。
     *
     * @param array<string, mixed> $args
     *
     * @return array<mixed>
     */
    private function executePrepareOrder(array $args, int $customerId): array
    {
        if ($this->orderPreparationService === null) {
            return ['error' => self::ORDER_WRITE_UNAVAILABLE];
        }

        return $this->orderPreparationService->prepare($customerId, $args);
    }

    /**
     * 注文の確定（取り消せない）。
     *
     * `prepare_order` と同じく、会員はトークンで決まる。
     *
     * @param array<string, mixed> $args
     *
     * @return array<mixed>
     */
    private function executePlaceOrder(array $args, int $customerId, string $channel): array
    {
        if ($this->orderPlacementService === null) {
            return ['error' => self::ORDER_WRITE_UNAVAILABLE];
        }

        return $this->orderPlacementService->place($customerId, $args, $channel);
    }

    /**
     * 購入処理中・決済処理中の受注を除いてクエリを実行する。
     *
     * フィルタはリクエスト全体に効くため、呼び出し前に有効だったかを
     * 覚えておき、呼び出し後に元へ戻す（他のクエリの挙動は変えない）。
     *
     * @template T
     *
     * @param callable(): T $query
     *
     * @return T
     */
    private function withoutIncompleteOrders(callable $query)
    {
        $filters = $this->entityManager->getFilters();
        $wasEnabled = $filters->isEnabled(self::INCOMPLETE_ORDER_FILTER);
        if (!$wasEnabled) {
            $filters->enable(self::INCOMPLETE_ORDER_FILTER);
        }

        try {
            return $query();
        } finally {
            if (!$wasEnabled) {
                $filters->disable(self::INCOMPLETE_ORDER_FILTER);
            }
        }
    }

    /**
     * 履歴 1 件分。商品明細は先頭 ORDER_SUMMARY_LINES 行と残件数に留める。
     *
     * @return array<string, mixed>
     */
    private function orderSummary(object $order): array
    {
        $productItems = $this->productOrderItems($order);

        $items = [];
        foreach (array_slice($productItems, 0, self::ORDER_SUMMARY_LINES) as $item) {
            $items[] = [
                'name' => (string) $item->getProductName(),
                'quantity' => (int) $item->getQuantity(),
            ];
        }

        return $this->orderHeader($order) + [
            'items' => $items,
            'items_omitted' => max(0, count($productItems) - self::ORDER_SUMMARY_LINES),
        ];
    }

    /**
     * 詳細 1 件分。商品明細は全件、金額は内訳し、配送先は町域までに限定する。
     *
     * @return array<string, mixed>
     */
    private function orderDetail(object $order): array
    {
        $items = [];
        foreach ($this->productOrderItems($order) as $item) {
            $items[] = [
                'name' => (string) $item->getProductName(),
                'code' => $this->nullIfEmpty($item->getProductCode()),
                'quantity' => (int) $item->getQuantity(),
                'total' => (int) $item->getTotalPrice(),
            ];
        }

        // 入金状態は入金日で判定する（paid と paid_at が矛盾しないよう一度だけ読む）
        $paidAt = $this->formatDateTime($order->getPaymentDate());

        return $this->orderHeader($order) + [
            'items' => $items,
            'shipping' => [
                'pref' => $this->prefName($order),
                'addr01' => $this->addressPreview($order),
            ],
            'payment' => [
                'paid' => $paidAt !== null,
                'paid_at' => $paidAt,
            ],
            'shipping_status' => $this->shippingStatus($order),
            'amounts' => [
                'subtotal' => (int) $order->getSubtotal(),
                'delivery_fee' => (int) $order->getDeliveryFeeTotal(),
                'charge' => (int) $order->getCharge(),
                'discount' => (int) $order->getDiscount(),
                'total' => (int) $order->getTotal(),
            ],
        ];
    }

    /**
     * 履歴と詳細で共通のヘッダ。
     *
     * @return array<string, mixed>
     */
    private function orderHeader(object $order): array
    {
        return [
            'order_no' => (string) $order->getOrderNo(),
            'order_date' => $this->formatDateTime($order->getOrderDate()),
            'total' => (int) $order->getTotal(),
            'payment_method' => $this->paymentMethod($order),
            'status' => $this->statusName($order),
        ];
    }

    /**
     * 商品明細（送料・手数料・値引き・税・ポイントの明細は除く）。
     *
     * 金額は getTotalPrice()（税込単価 × 数量）を使う。getPrice() は
     * 税率表示区分によって税込/税抜が変わるため、そのままでは意味が定まらない。
     *
     * @return array<int, object>
     */
    private function productOrderItems(object $order): array
    {
        $items = [];
        foreach ($order->getOrderItems() as $item) {
            if (is_object($item) && $item->isProduct()) {
                $items[] = $item;
            }
        }

        return $items;
    }

    /**
     * 支払方法。注文時の文字列（payment_method）を優先し、無ければ支払方法マスタ名。
     */
    private function paymentMethod(object $order): ?string
    {
        $method = $this->nullIfEmpty($order->getPaymentMethod());
        if ($method !== null) {
            return $method;
        }

        $payment = $order->getPayment();
        if (!is_object($payment)) {
            return null;
        }

        return $this->nullIfEmpty($payment->getMethod());
    }

    /**
     * 注文状態の表示名（OrderStatus マスタの name）。
     */
    private function statusName(object $order): ?string
    {
        $status = $order->getOrderStatus();
        if (!is_object($status)) {
            return null;
        }

        return $this->nullIfEmpty($status->getName());
    }

    /**
     * 都道府県名（Pref マスタの name）。
     */
    private function prefName(object $order): ?string
    {
        $pref = $order->getPref();
        if (!is_object($pref)) {
            return null;
        }

        return $this->nullIfEmpty($pref->getName());
    }

    /**
     * 住所1の先頭 ADDRESS_PREVIEW_LENGTH 文字。
     *
     * 住所2（番地・建物名）は返さない。店舗が住所1に番地まで入力している
     * 場合に備え、文字数でも切る（個人情報の返却範囲はツール説明にも明記する）。
     */
    private function addressPreview(object $order): ?string
    {
        $addr01 = $this->nullIfEmpty($order->getAddr01());
        if ($addr01 === null) {
            return null;
        }

        return mb_substr($addr01, 0, self::ADDRESS_PREVIEW_LENGTH);
    }

    /**
     * 発送状態。発送日（shipping_date）が入っている配送を「発送済み」とする。
     *
     * @return array{shipped: bool, shipped_at: string|null}
     */
    private function shippingStatus(object $order): array
    {
        $latest = null;
        foreach ($order->getShippings() as $shipping) {
            if (!is_object($shipping)) {
                continue;
            }
            $shippedAt = $shipping->getShippingDate();
            if ($shippedAt instanceof \DateTimeInterface && ($latest === null || $shippedAt > $latest)) {
                $latest = $shippedAt;
            }
        }

        return [
            'shipped' => $latest !== null,
            'shipped_at' => $this->formatDateTime($latest),
        ];
    }

    /**
     * limit を 1..ORDER_HISTORY_MAX_LIMIT に丸める。
     *
     * 未指定・数値でない値・0 以下は既定件数。上限超は上限に切る
     * （AI が大きな limit を渡しても取得件数が店舗の想定を超えないようにする）。
     */
    private function normalizeOrderLimit(mixed $raw): int
    {
        $limit = filter_var($raw, FILTER_VALIDATE_INT);
        if (!is_int($limit) || $limit < 1) {
            return self::ORDER_HISTORY_DEFAULT_LIMIT;
        }

        return min($limit, self::ORDER_HISTORY_MAX_LIMIT);
    }

    /**
     * 日時を応答フォーマットへ。日時でない値（null を含む）は null。
     */
    private function formatDateTime(mixed $value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format(self::DATETIME_FORMAT) : null;
    }

    /**
     * 空文字を null に寄せる（空の payment_method や product_code を返さない）。
     */
    private function nullIfEmpty(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        return $value;
    }
}
