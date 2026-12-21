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
use Eccube\Entity\Customer;
use Eccube\Entity\Delivery;
use Eccube\Entity\Master\Pref;
use Eccube\Entity\Master\ProductStatus;
use Eccube\Entity\Master\SaleType;
use Eccube\Entity\Order;
use Eccube\Entity\Payment;
use Eccube\Entity\Product;
use Eccube\Entity\ProductClass;
use Eccube\Repository\CustomerRepository;
use Eccube\Repository\DeliveryRepository;
use Eccube\Repository\PaymentRepository;
use Eccube\Repository\ProductClassRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Entity\OrderDraft;
use Plugin\AiChatAssistant42\Entity\OrderDraftItem;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\OrderDraftRepository;
use Plugin\AiChatAssistant42\Service\OrderAmounts;
use Plugin\AiChatAssistant42\Service\OrderCatalogService;
use Plugin\AiChatAssistant42\Service\OrderDeliveryResolver;
use Plugin\AiChatAssistant42\Service\OrderFlowInterface;
use Plugin\AiChatAssistant42\Service\OrderPaymentResolver;
use Plugin\AiChatAssistant42\Service\OrderPreparationService;
use Plugin\AiChatAssistant42\Service\OrderToolMessages;
use Psr\Log\LoggerInterface;

/**
 * prepare_order（注文の下見）と、支払方法の選択（T-04b）のユニットテスト。
 *
 * EC-CUBE の購入フローは `OrderFlowInterface` 越しにモックし、**本物の PurchaseFlow の
 * 計算結果**はここで検証しない（スタブの金額を確かめることになるため。実金額は Docker で
 * 確かめる）。ここで固定するのは「何を検証し、何を保存し、何を返すか」の契約：
 *
 * - 失敗時はドラフトを作らない（persist / flush を呼ばない）
 * - token は生値を返し、DB には SHA-256 hex だけを入れる
 * - 有効期間は 15 分。同会員の古い prepared は挿入前に失効させる
 * - 応答に customer_id を含めない
 */
class OrderWriteToolsTest extends TestCase
{
    private const CUSTOMER_ID = 42;
    private const PAYMENT_ID = 5;
    private const PREF_ID = 13;
    private const SALE_TYPE_ID = 1;

    /** @var ProductClassRepository&MockObject */
    private ProductClassRepository $productClassRepository;

    /** @var CustomerRepository&MockObject */
    private CustomerRepository $customerRepository;

    /** @var OrderDraftRepository&MockObject */
    private OrderDraftRepository $orderDraftRepository;

    /** @var ConfigRepository&MockObject */
    private ConfigRepository $configRepository;

    /** @var PaymentRepository&MockObject */
    private PaymentRepository $paymentRepository;

    /** @var DeliveryRepository&MockObject */
    private DeliveryRepository $deliveryRepository;

    /** @var EntityManagerInterface&MockObject */
    private EntityManagerInterface $entityManager;

    /** @var LoggerInterface&MockObject */
    private LoggerInterface $logger;

    /** @var OrderFlowInterface&MockObject */
    private OrderFlowInterface $orderFlow;

    private OrderPaymentResolver $paymentResolver;
    private OrderPreparationService $service;

    /** 保存された順序（失効が挿入より先かを確かめる） */
    private array $callOrder = [];

    /** @var OrderDraft[] */
    private array $persisted = [];

    /** @var OrderDraftItem[] */
    private array $persistedItems = [];

    /** persist() に渡された全エンティティ（Order が混ざらないことの確認用） */
    private array $persistedObjects = [];

    /** 購入フローのモックが受け取ったドラフト（prepare は未保存の一時ドラフト） */
    private ?OrderDraft $appliedDraft = null;

    /** 購入フローに渡した時点のドラフト id（persist 前なので null であるべき） */
    private ?int $appliedDraftId = null;

    /** 購入フローのモックが返した一時受注 */
    private ?Order $appliedOrder = null;

    private int $applyCount = 0;

    /** 明細の persist で失敗させるか（1 回の flush で draft を残さないことの確認） */
    private bool $failOnItemPersist = false;

    /** @var array<int, ProductClass> 規格 ID => 規格 */
    private array $productClasses = [];

    /**
     * 会員リポジトリの戻り値。false は「既定の会員」を意味する。
     *
     * モックは最初に登録した値を優先するため、テストごとに上書きできるよう
     * コールバックで包んでいる。
     */
    private mixed $customerResult = false;

    /** 設定リポジトリの戻り値。null は「既定の支払方法が設定された Config」を意味する。 */
    private ?Config $configResult = null;

    /** 支払方法リポジトリの find() の戻り値。 */
    private ?Payment $paymentResult = null;

    /** その支払方法が配送に紐づいている（findAllowedPayments が返す）か。 */
    private bool $paymentAllowed = true;

    /** @var Delivery[] 販売種別に紐づく配送（getDeliveries の戻り値） */
    private array $deliveries = [];

    /**
     * findAllowedPayments() が支払方法を返してよい配送。
     *
     * null は「どの配送でも可（既定）」。配列なら、その中の配送が含まれる
     * 呼び出しにだけ支払方法を返す。
     *
     * @var Delivery[]|null
     */
    private ?array $allowedDeliveries = null;

    protected function setUp(): void
    {
        $this->productClassRepository = $this->createMock(ProductClassRepository::class);
        $this->customerRepository = $this->createMock(CustomerRepository::class);
        $this->orderDraftRepository = $this->createMock(OrderDraftRepository::class);
        $this->configRepository = $this->createMock(ConfigRepository::class);
        $this->paymentRepository = $this->createMock(PaymentRepository::class);
        $this->deliveryRepository = $this->createMock(DeliveryRepository::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->orderFlow = $this->createMock(OrderFlowInterface::class);

        $this->deliveries = [$this->createMock(Delivery::class)];
        $this->deliveryRepository->method('getDeliveries')
            ->willReturnCallback(fn (): array => $this->deliveries);

        $this->productClassRepository->method('find')
            ->willReturnCallback(fn (int $id) => $this->productClasses[$id] ?? null);

        $this->entityManager->method('persist')->willReturnCallback(function (object $entity): void {
            $this->callOrder[] = 'persist';
            $this->persistedObjects[] = $entity;
            if ($entity instanceof OrderDraftItem && $this->failOnItemPersist) {
                throw new \RuntimeException('item persist failed');
            }
            if ($entity instanceof OrderDraft) {
                $this->persisted[] = $entity;
            }
            if ($entity instanceof OrderDraftItem) {
                $this->persistedItems[] = $entity;
            }
        });
        $this->entityManager->method('flush')->willReturnCallback(function (): void {
            $this->callOrder[] = 'flush';
            // IDENTITY 採番の代わりに、最初の flush で id を与える。
            foreach ($this->persisted as $draft) {
                if ($draft->getId() === null) {
                    $property = new \ReflectionProperty(OrderDraft::class, 'id');
                    $property->setAccessible(true);
                    $property->setValue($draft, 7);
                }
            }
        });

        $this->orderDraftRepository->method('expirePreparedForCustomer')
            ->willReturnCallback(function (int $customerId): int {
                $this->callOrder[] = 'expire';
                $this->assertSame(self::CUSTOMER_ID, $customerId);

                return 1;
            });

        $this->paymentResolver = new OrderPaymentResolver(
            $this->configRepository,
            $this->paymentRepository,
            $this->logger
        );
        $this->service = new OrderPreparationService(
            $this->orderDraftRepository,
            $this->customerRepository,
            new OrderCatalogService($this->productClassRepository),
            new OrderDeliveryResolver($this->deliveryRepository),
            $this->paymentResolver,
            $this->orderFlow,
            $this->entityManager
        );

        // 既定では「使える設定」を並べる。各テストが上書きする。
        $this->paymentResult = $this->payment(self::PAYMENT_ID, '銀行振込');
        $this->customerRepository->method('find')->willReturnCallback(
            fn () => $this->customerResult === false ? $this->customer() : $this->customerResult
        );
        $this->configRepository->method('get')->willReturnCallback(
            fn (): ?Config => $this->configResult ?? $this->configWithPayment(self::PAYMENT_ID)
        );
        $this->paymentRepository->method('find')->willReturnCallback(
            fn (): ?Payment => $this->paymentResult
        );
        $this->paymentRepository->method('findAllowedPayments')->willReturnCallback(
            function (array $deliveries): array {
                if (!$this->paymentAllowed || $this->paymentResult === null) {
                    return [];
                }

                if ($this->allowedDeliveries !== null) {
                    $matched = false;
                    foreach ($deliveries as $delivery) {
                        if (in_array($delivery, $this->allowedDeliveries, true)) {
                            $matched = true;
                            break;
                        }
                    }
                    if (!$matched) {
                        return [];
                    }
                }

                return [$this->paymentResult->getId() => $this->paymentResult];
            }
        );
    }

    // ================================================================
    //  T-03 正常系
    // ================================================================

    public function testPrepareReturnsAmountsItemsShippingAndToken(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1980, stock: 5);
        $this->givenOrderAmounts(subtotal: 3960, deliveryFee: 500, charge: 300, tax: 360, total: 4760);

        $response = $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [['product_class_id' => 1, 'quantity' => 2]],
        ]);

        $this->assertSame([
            'subtotal' => 3960,
            'delivery_fee' => 500,
            'charge' => 300,
            'tax' => 360,
            'total' => 4760,
        ], $response['amounts']);
        $this->assertTrue($response['prepared']);
        $this->assertSame([[
            'product_class_id' => 1,
            'name' => 'テスト商品A',
            'code' => 'SKU-1',
            'quantity' => 2,
            'unit_price' => 1980,
            'total' => 3960,
        ]], $response['items']);
        $this->assertSame([
            'pref_id' => self::PREF_ID,
            'addr01' => '千代田区丸の内',
            'addr02' => '丸の内ビル',
        ], $response['shipping'], '省略時は会員の既定の届け先');
        $this->assertSame(['method' => '銀行振込'], $response['payment']);
        $this->assertSame(OrderToolMessages::PREPARE_NOTE, $response['note']);
        $this->assertArrayNotHasKey('customer_id', $response, '応答に会員 ID を含めない');
        $this->assertArrayNotHasKey('error', $response);
    }

    public function testIgnoresShippingArgumentAndUsesMemberDefaultAddress(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts();

        // 旧仕様の引数が残っていても届け先は会員の既定値だけを使う。
        $response = $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [['product_class_id' => 1, 'quantity' => 1]],
            'shipping' => ['pref_id' => 27, 'addr01' => '大阪市北区', 'addr02' => '梅田 1-1'],
        ]);

        $this->assertSame([
            'pref_id' => self::PREF_ID,
            'addr01' => '千代田区丸の内',
            'addr02' => '丸の内ビル',
        ], $response['shipping'], '引数では上書きしない');
        $this->assertSame(self::PREF_ID, $this->persisted[0]->getPrefId());
        $this->assertSame('千代田区丸の内', $this->persisted[0]->getAddr01());
    }

    // ================================================================
    //  T-05 token と有効期間
    // ================================================================

    public function testTokenIsRandomAndOnlyItsSha256IsStored(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts();

        $first = $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());
        $second = $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());

        $token = $first['token'];
        $this->assertIsString($token);
        $this->assertSame(43, strlen($token), 'base64url の 32 バイトは 43 文字');
        $this->assertNotSame($token, $second['token'], '呼ぶたびに違う token');

        $draft = $this->persisted[0];
        $this->assertSame(hash('sha256', $token), $draft->getTokenHash());
        $this->assertSame(64, strlen($draft->getTokenHash()));
        $this->assertSame(strtolower($draft->getTokenHash()), $draft->getTokenHash(), '小文字 hex で保存する');
        $this->assertNotSame($token, $draft->getTokenHash(), '生 token は保存しない');
    }

    public function testDraftExpiresInFifteenMinutes(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts();

        $before = new DateTimeImmutable();
        $response = $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());
        $after = new DateTimeImmutable();

        $draft = $this->persisted[0];
        $this->assertSame(OrderDraft::STATUS_PREPARED, $draft->getStatus());
        $this->assertSame(
            $draft->getExpiresAt()->format('Y-m-d H:i:s'),
            $response['expires_at'],
            '応答の expires_at はドラフトと同じ値'
        );

        $expectedMin = $before->modify('+' . OrderDraft::DRAFT_TTL_MINUTES . ' minutes');
        $expectedMax = $after->modify('+' . OrderDraft::DRAFT_TTL_MINUTES . ' minutes');
        $this->assertGreaterThanOrEqual($expectedMin->getTimestamp(), $draft->getExpiresAt()->getTimestamp());
        $this->assertLessThanOrEqual($expectedMax->getTimestamp(), $draft->getExpiresAt()->getTimestamp());
        $this->assertSame(15, OrderDraft::DRAFT_TTL_MINUTES);
    }

    public function testOlderDraftsAreExpiredBeforeTheNewDraftIsInserted(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts();

        $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());

        $expireIndex = array_search('expire', $this->callOrder, true);
        $persistIndex = array_search('persist', $this->callOrder, true);

        $this->assertNotFalse($expireIndex, '同会員の古いドラフトを失効させる');
        $this->assertNotFalse($persistIndex);
        $this->assertLessThan($persistIndex, $expireIndex, '失効は挿入より先（新しい行を巻き込まない）');
    }

    public function testDraftAndItemsArePersistedWithSnapshotAmounts(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1500);
        $this->givenOrderAmounts(subtotal: 3000, deliveryFee: 500, charge: 0, tax: 270, total: 3770);

        $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [['product_class_id' => 1, 'quantity' => 2]],
        ]);

        $draft = $this->persisted[0];
        $this->assertSame(3000, $draft->getSubtotal());
        $this->assertSame(500, $draft->getDeliveryFeeTotal());
        $this->assertSame(0, $draft->getCharge());
        $this->assertSame(270, $draft->getTax());
        $this->assertSame(3770, $draft->getTotal());
        $this->assertSame(self::PAYMENT_ID, $draft->getPaymentId());
        $this->assertSame(self::CUSTOMER_ID, $draft->getCustomerId());

        $items = $this->persistedItems();
        $this->assertCount(1, $items);
        $this->assertSame(1, $items[0]->getProductClassId());
        $this->assertSame(2, $items[0]->getQuantity());
        $this->assertSame(1500, $items[0]->getUnitPrice());
    }

    public function testPrepareDoesNotPersistAnOrder(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts();

        $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());

        // 購入フローには未保存の一時ドラフトが渡され、一時受注の id は null のまま。
        $this->assertSame(1, $this->applyCount, '購入フローで見積りする');
        $this->assertInstanceOf(OrderDraft::class, $this->appliedDraft);
        $this->assertNull($this->appliedDraftId, '購入フローに渡す時点のドラフト id は null（persist 前）');
        $this->assertInstanceOf(Order::class, $this->appliedOrder);
        $this->assertNull($this->appliedOrder->getId(), '一時 Order は persist しない（id が null）');

        foreach ($this->persistedObjects as $entity) {
            $this->assertNotInstanceOf(Order::class, $entity, 'prepare_order は受注を永続化しない');
        }
    }

    public function testDraftAndItemsAreFlushedOnce(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts();

        $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());

        $this->assertSame(
            1,
            count(array_keys($this->callOrder, 'flush', true)),
            'ドラフトと明細は 1 回の flush で保存する'
        );
        $this->assertCount(1, $this->persistedItems);
        $this->assertSame(
            'persist',
            $this->callOrder[array_search('flush', $this->callOrder, true) - 1],
            '明細を persist してから flush する'
        );
    }

    public function testDraftIsNotFlushedWhenPersistingAnItemFails(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts();
        $this->failOnItemPersist = true;

        try {
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());
            $this->fail('明細の保存失敗は例外になる');
        } catch (\RuntimeException $e) {
            $this->assertSame('item persist failed', $e->getMessage());
        }

        $this->assertNotContains('flush', $this->callOrder, '明細の保存に失敗したらドラフトも flush しない');
        $this->assertSame([], $this->persistedItems);
    }

    // ================================================================
    //  T-04 異常系（引数・明細）
    // ================================================================

    public function testRejectsEmptyItems(): void
    {
        $this->givenNoWrites();

        $this->assertSame(
            ['error' => OrderToolMessages::ITEMS_EMPTY],
            $this->service->prepare(self::CUSTOMER_ID, ['items' => []])
        );
    }

    public function testRejectsItemWithoutProductClassId(): void
    {
        $this->givenNoWrites();

        $response = $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [['product_class_id' => 1, 'quantity' => 1], ['quantity' => 1]],
        ]);

        $this->assertSame(['error' => 'items[1].product_class_id is required.'], $response);
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public function provideInvalidQuantities(): iterable
    {
        yield '0' => [0];
        yield '負数' => [-1];
        yield '小数' => [1.5];
        yield '小数の文字列' => ['1.5'];
        yield '数値でない' => ['abc'];
        yield 'null' => [null];
        yield '空文字' => [''];
    }

    /**
     * @dataProvider provideInvalidQuantities
     */
    public function testRejectsInvalidQuantity(mixed $quantity): void
    {
        $this->givenNoWrites();

        $response = $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [['product_class_id' => 1, 'quantity' => $quantity]],
        ]);

        $this->assertSame(['error' => 'items[0].quantity must be a positive integer.'], $response);
    }

    public function testAcceptsIntegerQuantityAsString(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts();

        $response = $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [['product_class_id' => '1', 'quantity' => '2']],
        ]);

        $this->assertSame(2, $response['items'][0]['quantity']);
    }

    // ================================================================
    //  T-04 異常系（商品）
    // ================================================================

    public function testRejectsUnknownProductClass(): void
    {
        $this->givenNoWrites();
        $this->productClassRepository->method('find')->willReturn(null);

        $this->assertSame(['error' => 'Product class 999999 is not available.'], $this->service->prepare(
            self::CUSTOMER_ID,
            ['items' => [['product_class_id' => 999999, 'quantity' => 1]]]
        ));
    }

    public function testRejectsInvisibleProductClass(): void
    {
        $this->givenNoWrites();
        $this->givenProduct(1, 'テスト商品A', 1000, visible: false);

        $this->assertSame(
            ['error' => 'Product "テスト商品A" is not on sale.'],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    public function testRejectsProductThatIsNotPublished(): void
    {
        $this->givenNoWrites();
        $this->givenProduct(1, 'テスト商品A', 1000, status: ProductStatus::DISPLAY_HIDE);

        $this->assertSame(
            ['error' => 'Product "テスト商品A" is not on sale.'],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    public function testRejectsNotEnoughStock(): void
    {
        $this->givenNoWrites();
        $this->givenProduct(1, 'テスト商品A', 1000, stock: 1);

        $response = $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [['product_class_id' => 1, 'quantity' => 2]],
        ]);

        $this->assertSame(['error' => 'Not enough stock for "テスト商品A". Available: 1.'], $response);
    }

    public function testStockIsCheckedOnTheSummedQuantityOfTheSameProductClass(): void
    {
        $this->givenNoWrites();
        $this->givenProduct(1, 'テスト商品A', 1000, stock: 3);

        $response = $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [
                ['product_class_id' => 1, 'quantity' => 2],
                ['product_class_id' => 1, 'quantity' => 2],
            ],
        ]);

        $this->assertSame(['error' => 'Not enough stock for "テスト商品A". Available: 3.'], $response);
    }

    public function testRejectsOverSaleLimit(): void
    {
        $this->givenNoWrites();
        $this->givenProduct(1, 'テスト商品A', 1000, stock: 10, saleLimit: 2);

        $response = $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [['product_class_id' => 1, 'quantity' => 3]],
        ]);

        $this->assertSame(
            ['error' => 'Quantity exceeds the sale limit for "テスト商品A". Limit: 2.'],
            $response
        );
    }

    public function testRejectsItemsOfDifferentSaleTypes(): void
    {
        $this->givenNoWrites();
        $this->givenProduct(1, 'テスト商品A', 1000, saleTypeId: 1);
        $this->givenProduct(2, 'テスト商品B', 1000, saleTypeId: 2);

        $response = $this->service->prepare(self::CUSTOMER_ID, [
            'items' => [
                ['product_class_id' => 1, 'quantity' => 1],
                ['product_class_id' => 2, 'quantity' => 1],
            ],
        ]);

        $this->assertSame(['error' => OrderToolMessages::ITEMS_MULTIPLE_SALE_TYPES], $response);
    }

    // ================================================================
    //  T-04 異常系（会員・届け先）
    // ================================================================

    public function testRejectsMemberWithoutShippingAddress(): void
    {
        $this->givenNoWrites();
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->customerResult = $this->customer(prefId: null, addr01: null);

        $this->assertSame(
            ['error' => OrderToolMessages::SHIPPING_REQUIRED],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    public function testRejectsMissingMember(): void
    {
        $this->givenNoWrites();
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->customerResult = null;

        $this->assertSame(
            ['error' => OrderToolMessages::MEMBER_NOT_FOUND],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    // ================================================================
    //  T-04b 支払方法の検証（prepare と place で共通の 1 か所）
    // ================================================================

    public function testFailsClosedWhenNoPaymentIsConfigured(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->configResult = new Config();

        $this->assertSame(
            ['error' => OrderToolMessages::ORDERING_UNAVAILABLE],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
        $this->assertSame([], $this->persisted);
    }

    public function testFailsWhenConfiguredPaymentDoesNotExist(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->paymentResult = null;

        $this->assertSame(
            ['error' => OrderToolMessages::ORDERING_UNAVAILABLE],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    public function testFailsWhenConfiguredPaymentIsInvisible(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->configurePayment($this->payment(self::PAYMENT_ID, '銀行振込', visible: false));

        $this->assertSame(
            ['error' => OrderToolMessages::ORDERING_UNAVAILABLE],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    public function testFailsWhenPaymentIsNotCashClass(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->configurePayment($this->payment(
            self::PAYMENT_ID,
            'クレジットカード',
            methodClass: 'Eccube\\Service\\Payment\\Method\\CreditCard'
        ));

        $this->assertSame(
            ['error' => OrderToolMessages::ORDERING_UNAVAILABLE],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    public function testFailsWhenPaymentIsNotAllowedForTheSaleType(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->configurePayment($this->payment(self::PAYMENT_ID, '銀行振込'), allowed: false);

        $this->assertSame(
            ['error' => OrderToolMessages::ORDERING_UNAVAILABLE],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    /**
     * 同じ販売種別に配送が 2 つあり、支払方法が片方にだけ紐づいていても、
     * 実際に選ばれる配送（getDeliveries の先頭）に紐づいていれば通る。
     */
    public function testAcceptsPaymentAttachedToTheSelectedDeliveryOnly(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts();

        $selected = $this->createMock(Delivery::class);
        $other = $this->createMock(Delivery::class);
        $this->deliveries = [$selected, $other];
        $this->allowedDeliveries = [$selected];

        $response = $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());

        $this->assertArrayNotHasKey('error', $response);
        $this->assertSame(['method' => '銀行振込'], $response['payment']);
    }

    /**
     * 逆に、選ばれる配送ではなくもう 1 つの配送にしか紐づいていなければ拒否する。
     */
    public function testRejectsPaymentAttachedOnlyToAnotherDelivery(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $selected = $this->createMock(Delivery::class);
        $other = $this->createMock(Delivery::class);
        $this->deliveries = [$selected, $other];
        $this->allowedDeliveries = [$other];

        $this->assertSame(
            ['error' => OrderToolMessages::ORDERING_UNAVAILABLE],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    public function testRejectsWhenNoDeliveryIsConfiguredForTheSaleType(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->deliveries = [];

        $this->assertSame(
            ['error' => OrderToolMessages::ORDERING_UNAVAILABLE],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    /**
     * 設定不備の理由はログにだけ出す（AI 経由で店舗の設定ミスを晒さない）。
     */
    public function testLogsTheReasonButDoesNotLeakItToTheResponse(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->paymentResult = null;

        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('order payment is unavailable'),
                $this->callback(static fn (array $context): bool => $context['payment_id'] === self::PAYMENT_ID
                    && $context['sale_type_id'] === self::SALE_TYPE_ID)
            );

        $response = $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());

        $this->assertSame(['error' => OrderToolMessages::ORDERING_UNAVAILABLE], $response);
        $this->assertStringNotContainsString('payment_id', $response['error']);
        $this->assertStringNotContainsString('Cash', $response['error']);
        $this->assertStringNotContainsString('dtb_', $response['error']);
    }

    public function testRejectsWhenTotalExceedsThePaymentRule(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->configurePayment($this->payment(self::PAYMENT_ID, '銀行振込', ruleMax: 3000));
        $this->givenOrderAmounts(total: 3001);

        $this->assertSame(
            ['error' => OrderToolMessages::PAYMENT_LIMIT],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
        $this->assertSame([], $this->persisted);
    }

    public function testRejectsWhenTotalIsBelowThePaymentMinimum(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->configurePayment($this->payment(self::PAYMENT_ID, '銀行振込', ruleMin: 5000));
        $this->givenOrderAmounts(total: 4999);

        $this->assertSame(
            ['error' => OrderToolMessages::PAYMENT_MINIMUM],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
    }

    public function testAcceptsTotalEqualToThePaymentRuleMax(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->configurePayment($this->payment(self::PAYMENT_ID, '銀行振込', ruleMax: 3000));
        $this->givenOrderAmounts(total: 3000);

        $response = $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());

        $this->assertArrayNotHasKey('error', $response);
    }

    // ================================================================
    //  T-04 異常系（合計上限）
    // ================================================================

    public function testRejectsTotalOverFiftyThousandYen(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts(total: OrderAmounts::MAX_TOTAL + 1);

        $this->assertSame(
            ['error' => OrderToolMessages::TOTAL_LIMIT],
            $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs())
        );
        $this->assertSame([], $this->persisted, '上限超過ならドラフトを作らない');
    }

    public function testAcceptsTotalOfExactlyFiftyThousandYen(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenOrderAmounts(total: OrderAmounts::MAX_TOTAL);

        $this->assertArrayNotHasKey('error', $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs()));
    }

    // ================================================================
    //  検証順
    // ================================================================

    public function testDoesNotCallThePurchaseFlowWhenThePaymentIsUnavailable(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->configResult = new Config();
        $this->orderFlow->expects($this->never())->method('apply');

        $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());
    }

    public function testDoesNotCallThePurchaseFlowWhenAProductIsRejected(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000, stock: 0);
        $this->orderFlow->expects($this->never())->method('apply');

        $this->service->prepare(self::CUSTOMER_ID, $this->singleItemArgs());
    }

    // ================================================================
    //  Helper
    // ================================================================

    /**
     * @return array<string, mixed>
     */
    private function singleItemArgs(): array
    {
        return ['items' => [['product_class_id' => 1, 'quantity' => 1]]];
    }

    private function givenNoWrites(): void
    {
        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->never())->method('flush');
    }

    private function givenProduct(
        int $id,
        string $name,
        int $price,
        int $stock = 10,
        bool $unlimited = false,
        ?int $saleLimit = null,
        bool $visible = true,
        int $status = ProductStatus::DISPLAY_SHOW,
        int $saleTypeId = self::SALE_TYPE_ID
    ): void {
        $product = $this->createMock(Product::class);
        $product->method('getName')->willReturn($name);
        $product->method('getStatus')->willReturn($this->master(ProductStatus::class, $status));

        $productClass = $this->createMock(ProductClass::class);
        $productClass->method('getId')->willReturn($id);
        $productClass->method('getCode')->willReturn('SKU-' . $id);
        $productClass->method('getStock')->willReturn($stock);
        $productClass->method('isStockUnlimited')->willReturn($unlimited);
        $productClass->method('getSaleLimit')->willReturn($saleLimit);
        $productClass->method('getPrice02')->willReturn($price);
        $productClass->method('isVisible')->willReturn($visible);
        $productClass->method('getProduct')->willReturn($product);
        $productClass->method('getSaleType')->willReturn($this->master(SaleType::class, $saleTypeId));

        $this->productClasses[$id] = $productClass;
    }

    /**
     * 支払方法の設定と、その支払方法が配送に紐づいている状態を作る。
     */
    private function configurePayment(Payment $payment, bool $allowed = true): void
    {
        $this->paymentResult = $payment;
        $this->paymentAllowed = $allowed;
    }

    private function configWithPayment(int $paymentId): Config
    {
        return (new Config())->setMcpOrderPaymentId($paymentId);
    }

    private function payment(
        int $id,
        string $method,
        bool $visible = true,
        string $methodClass = OrderPaymentResolver::CASH_METHOD_CLASS,
        ?int $ruleMin = null,
        ?int $ruleMax = null,
        int $charge = 0
    ): Payment {
        $payment = $this->createMock(Payment::class);
        $payment->method('getId')->willReturn($id);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('isVisible')->willReturn($visible);
        $payment->method('getMethodClass')->willReturn($methodClass);
        $payment->method('getRuleMin')->willReturn($ruleMin);
        $payment->method('getRuleMax')->willReturn($ruleMax);
        $payment->method('getCharge')->willReturn($charge);

        return $payment;
    }

    private function customer(?int $prefId = self::PREF_ID, ?string $addr01 = '千代田区丸の内'): Customer
    {
        $customer = $this->createMock(Customer::class);
        $customer->method('getId')->willReturn(self::CUSTOMER_ID);
        $pref = $prefId === null ? null : $this->master(Pref::class, '東京都', $prefId);
        $customer->method('getPref')->willReturn($pref);
        $customer->method('getAddr01')->willReturn($addr01);
        $customer->method('getAddr02')->willReturn('丸の内ビル');
        $customer->method('getName01')->willReturn('山田');
        $customer->method('getName02')->willReturn('太郎');

        return $customer;
    }

    /**
     * 購入フローが返す受注（金額だけを持つ）。
     */
    private function givenOrderAmounts(
        int $subtotal = 1000,
        int $deliveryFee = 500,
        int $charge = 0,
        int $tax = 100,
        int $total = 1600
    ): void {
        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(null);
        $order->method('getSubtotal')->willReturn((string) $subtotal);
        $order->method('getDeliveryFeeTotal')->willReturn((string) $deliveryFee);
        $order->method('getCharge')->willReturn((string) $charge);
        $order->method('getTax')->willReturn((string) $tax);
        $order->method('getTotal')->willReturn((string) $total);

        $this->orderFlow->method('apply')->willReturnCallback(
            function (OrderDraft $draft) use ($order): Order {
                $this->applyCount++;
                $this->appliedDraft = $draft;
                $this->appliedDraftId = $draft->getId();
                $this->appliedOrder = $order;

                return $order;
            }
        );
    }

    /**
     * @return OrderDraftItem[]
     */
    private function persistedItems(): array
    {
        return $this->persistedItems;
    }

    private function master(string $class, mixed $value, ?int $id = null): object
    {
        $master = $this->createMock($class);
        if (method_exists($master, 'getId')) {
            $master->method('getId')->willReturn($id ?? $value);
        }
        if (method_exists($master, 'getName')) {
            $master->method('getName')->willReturn(is_string($value) ? $value : null);
        }

        return $master;
    }
}
