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

namespace Plugin\AiChatAssistant42\Tests\Unit\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\FilterCollection;
use Eccube\Entity\Master\OrderStatus;
use Eccube\Entity\Master\Pref;
use Eccube\Entity\Order;
use Eccube\Entity\OrderItem;
use Eccube\Entity\Payment;
use Eccube\Entity\Shipping;
use Eccube\Repository\OrderRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\ProductToolExecutor;

/**
 * 注文系ツール（get_order_history / get_order_detail）の実行層。
 *
 * EC-CUBE 本体の Order エンティティはプラグイン単体では組み立てられないため、
 * リポジトリとエンティティをモックし、次の契約を固定する。
 *
 * - 会員は必ずクエリ条件（findBy / findOneBy の criteria）に入れる（PHP 側で撓まない）
 * - 他人の注文番号と存在しない注文番号は同じ応答になる（存在を漏らさない）
 * - 会員 ID が無い呼び出しでは 1 件も読まない
 * - 個人情報は都道府県と住所1の先頭 20 文字までしか返さない
 * - limit の既定は 5、上限は 20
 */
class ProductToolExecutorOrderTest extends TestCase
{
    private const CUSTOMER_ID = 7;

    /** @var ProductRepository&MockObject */
    private ProductRepository $productRepository;

    /** @var OrderRepository&MockObject */
    private OrderRepository $orderRepository;

    private ProductToolExecutor $executor;

    protected function setUp(): void
    {
        $this->productRepository = $this->createMock(ProductRepository::class);
        $this->orderRepository = $this->createMock(OrderRepository::class);

        // 注文ツールは購入処理中・決済処理中の受注を隠す Doctrine フィルタを
        // 有効化するため、EntityManager も渡す（フィルタ条件そのものは
        // EC-CUBE 側の設定が正本なので、ここでは呼び出しだけを許す）。
        $filters = $this->createMock(FilterCollection::class);
        $filters->method('isEnabled')->willReturn(false);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getFilters')->willReturn($filters);

        $this->executor = new ProductToolExecutor($this->productRepository, $this->orderRepository, $entityManager);
    }

    // ================================================================
    //  S14 注文履歴
    // ================================================================

    public function testOrderHistoryQueriesByMemberAndReturnsNewestFirst(): void
    {
        $orders = [
            $this->order(['getOrderNo' => '1000-2', 'getOrderDate' => new DateTimeImmutable('2026-09-02 10:00:00')]),
            $this->order(['getOrderNo' => '1000-1', 'getOrderDate' => new DateTimeImmutable('2026-08-01 09:30:00')]),
        ];

        // 会員はクエリ条件、並び順は order_date DESC、件数は既定 5
        $this->orderRepository->expects(self::once())
            ->method('findBy')
            ->with(['Customer' => self::CUSTOMER_ID], ['order_date' => 'DESC'], 5)
            ->willReturn($orders);

        $result = $this->executor->execute('get_order_history', [], self::CUSTOMER_ID);

        self::assertSame(['1000-2', '1000-1'], array_column($result, 'order_no'), '取得順をそのまま返す');
        self::assertSame('2026-09-02 10:00:00', $result[0]['order_date']);
    }

    public function testOrderHistoryMapsHeaderFieldsForAi(): void
    {
        $order = $this->order([
            'getOrderNo' => '1000-1',
            'getOrderDate' => new DateTimeImmutable('2026-09-10 12:00:00'),
            'getTotal' => '3300',
            'getPaymentMethod' => 'クレジットカード決済',
            'getOrderStatus' => $this->master(OrderStatus::class, '入金済み'),
        ], [$this->productItem('テスト商品', 2, 2200)]);

        $this->orderRepository->method('findBy')->willReturn([$order]);

        $result = $this->executor->execute('get_order_history', [], self::CUSTOMER_ID);

        self::assertSame([
            'order_no' => '1000-1',
            'order_date' => '2026-09-10 12:00:00',
            'total' => 3300,
            'payment_method' => 'クレジットカード決済',
            'status' => '入金済み',
            'items' => [['name' => 'テスト商品', 'quantity' => 2]],
            'items_omitted' => 0,
        ], $result[0], '金額は税込（int）、状態は OrderStatus の表示名');
    }

    public function testOrderHistorySummarizesItemsToThreeLines(): void
    {
        $items = [];
        foreach (['A', 'B', 'C', 'D', 'E'] as $name) {
            $items[] = $this->productItem($name, 1, 100);
        }
        // 送料明細は商品明細ではないので要約にも残件数にも数えない
        $items[] = $this->nonProductItem('送料', 1, 500);

        $this->orderRepository->method('findBy')->willReturn([$this->order([], $items)]);

        $result = $this->executor->execute('get_order_history', [], self::CUSTOMER_ID);

        self::assertSame(['A', 'B', 'C'], array_column($result[0]['items'], 'name'));
        self::assertSame(2, $result[0]['items_omitted'], '載せなかった商品明細の件数');
    }

    public function testOrderHistoryReturnsEmptyListForMemberWithoutOrders(): void
    {
        $this->orderRepository->method('findBy')->willReturn([]);

        self::assertSame([], $this->executor->execute('get_order_history', [], self::CUSTOMER_ID));
    }

    /**
     * limit の既定値・上限はツール定義と実装の両方で一つの規則にする。
     *
     * @return iterable<string, array{0: mixed, 1: int}>
     */
    public function provideLimits(): iterable
    {
        yield '未指定は既定 5' => [null, 5];
        yield '0 は既定 5' => [0, 5];
        yield '負数は既定 5' => [-3, 5];
        yield '数値でない値は既定 5' => ['abc', 5];
        yield '文字列の数値はそのまま' => ['3', 3];
        yield '上限 20 はそのまま' => [20, 20];
        yield '上限超は 20 に切る' => [100, 20];
    }

    /**
     * @dataProvider provideLimits
     */
    public function testOrderHistoryNormalizesLimit(mixed $limit, int $expected): void
    {
        $this->orderRepository->expects(self::once())
            ->method('findBy')
            ->with(['Customer' => self::CUSTOMER_ID], ['order_date' => 'DESC'], $expected)
            ->willReturn([]);

        $args = $limit === null ? [] : ['limit' => $limit];
        $this->executor->execute('get_order_history', $args, self::CUSTOMER_ID);
    }

    // ================================================================
    //  S15 注文詳細
    // ================================================================

    public function testOrderDetailQueriesByOrderNoAndMember(): void
    {
        $this->orderRepository->expects(self::once())
            ->method('findOneBy')
            ->with(['order_no' => '1000-1', 'Customer' => self::CUSTOMER_ID])
            ->willReturn(null);

        $this->executor->execute('get_order_detail', ['order_no' => ' 1000-1 '], self::CUSTOMER_ID);
    }

    public function testOrderDetailReturnsAllItemsAmountsAndShipping(): void
    {
        $order = $this->order([
            'getOrderNo' => '1000-1',
            'getOrderDate' => new DateTimeImmutable('2026-09-10 12:00:00'),
            'getTotal' => 4300,
            'getSubtotal' => 3300,
            'getDeliveryFeeTotal' => 500,
            'getCharge' => 300,
            'getDiscount' => 200,
            'getPaymentMethod' => null,
            'getPayment' => $this->payment('銀行振込'),
            'getPaymentDate' => new DateTimeImmutable('2026-09-11 08:00:00'),
            'getOrderStatus' => $this->master(OrderStatus::class, '入金済み'),
            'getPref' => $this->master(Pref::class, '東京都'),
            'getAddr01' => '千代田区丸の内一丁目',
            'getAddr02' => '丸の内ビル 10F',
        ], [
            $this->productItem('商品A', 2, 2200, 'SKU-A'),
            $this->productItem('商品B', 1, 1100, 'SKU-B'),
        ], [$this->shipping(new DateTimeImmutable('2026-09-12 15:00:00'))]);

        $this->orderRepository->method('findOneBy')->willReturn($order);

        $result = $this->executor->execute('get_order_detail', ['order_no' => '1000-1'], self::CUSTOMER_ID);

        self::assertSame([
            'order_no' => '1000-1',
            'order_date' => '2026-09-10 12:00:00',
            'total' => 4300,
            'payment_method' => '銀行振込',
            'status' => '入金済み',
        ], array_intersect_key($result, array_flip([
            'order_no',
            'order_date',
            'total',
            'payment_method',
            'status',
        ])), '支払方法は payment_method が空なら支払方法マスタ名を使う');

        self::assertSame([
            ['name' => '商品A', 'code' => 'SKU-A', 'quantity' => 2, 'total' => 2200],
            ['name' => '商品B', 'code' => 'SKU-B', 'quantity' => 1, 'total' => 1100],
        ], $result['items'], '明細は全件、金額は税込');

        self::assertSame(['pref' => '東京都', 'addr01' => '千代田区丸の内一丁目'], $result['shipping']);
        self::assertSame(['paid' => true, 'paid_at' => '2026-09-11 08:00:00'], $result['payment']);
        self::assertSame(['shipped' => true, 'shipped_at' => '2026-09-12 15:00:00'], $result['shipping_status']);
        self::assertSame([
            'subtotal' => 3300,
            'delivery_fee' => 500,
            'charge' => 300,
            'discount' => 200,
            'total' => 4300,
        ], $result['amounts']);
    }

    public function testOrderDetailWithoutPaymentOrShippingIsUnpaidAndUnshipped(): void
    {
        $order = $this->order(['getOrderNo' => '1000-3']);
        $this->orderRepository->method('findOneBy')->willReturn($order);

        $result = $this->executor->execute('get_order_detail', ['order_no' => '1000-3'], self::CUSTOMER_ID);

        self::assertSame(['paid' => false, 'paid_at' => null], $result['payment']);
        self::assertSame(['shipped' => false, 'shipped_at' => null], $result['shipping_status']);
        self::assertSame(['pref' => null, 'addr01' => null], $result['shipping']);
        self::assertSame([], $result['items']);
    }

    public function testOrderDetailTruncatesAddressToTwentyCharacters(): void
    {
        $addr01 = str_repeat('あ', 30);
        $order = $this->order([
            'getOrderNo' => '1000-4',
            'getPref' => $this->master(Pref::class, '大阪府'),
            'getAddr01' => $addr01,
            'getAddr02' => '1-2-3',
        ]);
        $this->orderRepository->method('findOneBy')->willReturn($order);

        $result = $this->executor->execute('get_order_detail', ['order_no' => '1000-4'], self::CUSTOMER_ID);

        self::assertSame(str_repeat('あ', 20), $result['shipping']['addr01'], '20 文字で切る');
        self::assertStringNotContainsString('1-2-3', json_encode($result, JSON_UNESCAPED_UNICODE), '住所2（番地以降）は返さない');
    }

    /**
     * 他人の注文番号と存在しない注文番号は同じ応答。
     *
     * 会員条件をクエリに入れているので、リポジトリはどちらも null を返す。
     * 応答が同一であることを「注文の有無を漏らさない」の検証とする。
     */
    public function testOrderDetailHidesExistenceOfOtherMembersOrder(): void
    {
        $this->orderRepository->expects(self::exactly(2))
            ->method('findOneBy')
            ->willReturn(null);

        $foreign = $this->executor->execute('get_order_detail', ['order_no' => '2000-1'], self::CUSTOMER_ID);
        $unknown = $this->executor->execute('get_order_detail', ['order_no' => '9999-9'], self::CUSTOMER_ID);

        self::assertSame(['error' => 'Order not found.'], $foreign);
        self::assertSame($foreign, $unknown, '他人の注文番号と存在しない注文番号で応答を変えない');
    }

    // ================================================================
    //  会員の特定・未設定
    // ================================================================

    /**
     * 会員 ID が無い（静的トークン・無認証）ときは 1 件も読まない。
     *
     * @return iterable<string, array{0: string, 1: array<string, mixed>}>
     */
    public function provideOrderToolCalls(): iterable
    {
        yield 'get_order_history' => ['get_order_history', []];
        yield 'get_order_detail' => ['get_order_detail', ['order_no' => '1000-1']];
    }

    /**
     * @dataProvider provideOrderToolCalls
     *
     * @param array<string, mixed> $args
     */
    public function testOrderToolsAreNotExecutedWithoutMember(string $name, array $args): void
    {
        $this->orderRepository->expects(self::never())->method('findBy');
        $this->orderRepository->expects(self::never())->method('findOneBy');

        $result = $this->executor->execute($name, $args);

        self::assertArrayHasKey('error', $result);
        self::assertStringContainsString('OAuth', $result['error'], 'OAuth で会員ログインする必要があると伝える');
    }

    /**
     * 必須引数の検証は会員の検証より先（全ツール共通の規則）。
     */
    public function testOrderDetailStillReportsMissingOrderNoWithoutMember(): void
    {
        $result = $this->executor->execute('get_order_detail', []);

        self::assertSame(['error' => 'order_no is required.'], $result);
    }

    public function testOrderToolsReportUnconfiguredWhenRepositoryMissing(): void
    {
        $executor = new ProductToolExecutor($this->productRepository);

        $history = $executor->execute('get_order_history', [], self::CUSTOMER_ID);
        $detail = $executor->execute('get_order_detail', ['order_no' => '1000-1'], self::CUSTOMER_ID);

        self::assertSame(['error' => 'Order lookup is not configured on this server.'], $history);
        self::assertSame($history, $detail);
    }

    /**
     * 個人情報の返却範囲。
     *
     * 氏名・会社名・電話・郵便番号・メール・備考は Order のアクセサを呼びすらしない。
     */
    public function testOrderDetailReadsNoPersonalFields(): void
    {
        $order = $this->order([
            'getOrderNo' => '1000-5',
            'getPref' => $this->master(Pref::class, '福岡県'),
            'getAddr01' => '博多区博多駅前',
        ]);
        $order->expects(self::never())->method('getAddr02');

        $this->orderRepository->method('findOneBy')->willReturn($order);

        $result = $this->executor->execute('get_order_detail', ['order_no' => '1000-5'], self::CUSTOMER_ID);

        self::assertSame([
            'order_no',
            'order_date',
            'total',
            'payment_method',
            'status',
            'items',
            'shipping',
            'payment',
            'shipping_status',
            'amounts',
        ], array_keys($result), '返す項目を増やすと個人情報が漏れるため、キー集合も固定する');
    }

    // ================================================================
    //  Helper
    // ================================================================

    /**
     * @param array<string, mixed>  $values
     * @param array<int, OrderItem> $items
     * @param array<int, Shipping>  $shippings
     */
    private function order(array $values = [], array $items = [], array $shippings = []): Order
    {
        $order = $this->createMock(Order::class);
        $order->method('getOrderItems')->willReturn($items);
        $order->method('getShippings')->willReturn($shippings);
        foreach ($values as $method => $value) {
            $order->method($method)->willReturn($value);
        }

        return $order;
    }

    private function productItem(string $name, int $quantity, int $total, ?string $code = 'SKU-1'): OrderItem
    {
        $item = $this->createMock(OrderItem::class);
        $item->method('isProduct')->willReturn(true);
        $item->method('getProductName')->willReturn($name);
        $item->method('getProductCode')->willReturn($code);
        $item->method('getQuantity')->willReturn($quantity);
        $item->method('getTotalPrice')->willReturn($total);

        return $item;
    }

    private function nonProductItem(string $name, int $quantity, int $total): OrderItem
    {
        $item = $this->createMock(OrderItem::class);
        $item->method('isProduct')->willReturn(false);
        $item->method('getProductName')->willReturn($name);
        $item->method('getQuantity')->willReturn($quantity);
        $item->method('getTotalPrice')->willReturn($total);

        return $item;
    }

    private function payment(string $method): Payment
    {
        $payment = $this->createMock(Payment::class);
        $payment->method('getMethod')->willReturn($method);

        return $payment;
    }

    private function shipping(?DateTimeImmutable $shippedAt): Shipping
    {
        $shipping = $this->createMock(Shipping::class);
        $shipping->method('getShippingDate')->willReturn($shippedAt);

        return $shipping;
    }

    /**
     * @param class-string $masterClass
     */
    private function master(string $masterClass, string $name): object
    {
        $master = $this->createMock($masterClass);
        $master->method('getName')->willReturn($name);

        return $master;
    }
}
