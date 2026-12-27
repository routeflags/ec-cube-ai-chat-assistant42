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
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Eccube\Entity\Delivery;
use Eccube\Entity\Order;
use Eccube\Entity\Payment;
use Eccube\Entity\Product;
use Eccube\Entity\ProductClass;
use Eccube\Entity\Master\ProductStatus;
use Eccube\Entity\Master\SaleType;
use Eccube\Repository\DeliveryRepository;
use Eccube\Repository\PaymentRepository;
use Eccube\Repository\ProductClassRepository;
use Eccube\Service\MailService;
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
use Plugin\AiChatAssistant42\Service\OrderPlacementService;
use Plugin\AiChatAssistant42\Service\OrderToolMessages;
use Psr\Log\LoggerInterface;

/**
 * place_order（注文の確定）のユニットテスト。
 *
 * ここで固定するのは「注文を作ってよい条件」と「失敗したときに何も残さないこと」。
 * 本物の PurchaseFlow が受注番号を採番するか、金額をどう計算するかは Docker で見る
 * （スタブの受注を確かめても意味がないため。`Eccube\Entity\Order` はスタブ）。
 */
class OrderPlacementTest extends TestCase
{
    private const CUSTOMER_ID = 42;
    private const PAYMENT_ID = 5;
    private const DRAFT_ID = 7;
    private const TOKEN = 'test-token-value-aaaaaaaaaaaaaaaaaaaaaaaaa';

    /** @var OrderDraftRepository&MockObject */
    private OrderDraftRepository $orderDraftRepository;

    /** @var ProductClassRepository&MockObject */
    private ProductClassRepository $productClassRepository;

    /** @var ConfigRepository&MockObject */
    private ConfigRepository $configRepository;

    /** @var PaymentRepository&MockObject */
    private PaymentRepository $paymentRepository;

    /** @var DeliveryRepository&MockObject */
    private DeliveryRepository $deliveryRepository;

    /** @var EntityManagerInterface&MockObject */
    private EntityManagerInterface $entityManager;

    /** @var Connection&MockObject */
    private Connection $connection;

    /** @var LoggerInterface&MockObject */
    private LoggerInterface $logger;

    /** @var MailService&MockObject */
    private MailService $mailService;

    /** @var OrderFlowInterface&MockObject */
    private OrderFlowInterface $orderFlow;

    private OrderCatalogService $catalogService;
    private OrderPlacementService $service;

    /** @var array<int, ProductClass> */
    private array $productClasses = [];

    private ?Config $configResult = null;
    private ?Payment $paymentResult = null;
    private int $nestingLevel = 1;

    protected function setUp(): void
    {
        $this->orderDraftRepository = $this->createMock(OrderDraftRepository::class);
        $this->productClassRepository = $this->createMock(ProductClassRepository::class);
        $this->configRepository = $this->createMock(ConfigRepository::class);
        $this->paymentRepository = $this->createMock(PaymentRepository::class);
        $this->deliveryRepository = $this->createMock(DeliveryRepository::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->mailService = $this->createMock(MailService::class);
        $this->orderFlow = $this->createMock(OrderFlowInterface::class);

        $this->connection = $this->createMock(Connection::class);
        $this->connection->method('getTransactionNestingLevel')
            ->willReturnCallback(fn (): int => $this->nestingLevel);
        $this->connection->method('isTransactionActive')->willReturn(true);
        $this->entityManager->method('getConnection')->willReturn($this->connection);

        $this->productClassRepository->method('find')
            ->willReturnCallback(fn (int $id) => $this->productClasses[$id] ?? null);
        $this->deliveryRepository->method('getDeliveries')
            ->willReturn([$this->createMock(Delivery::class)]);

        $this->paymentResult = $this->payment(self::PAYMENT_ID, '銀行振込');
        $this->configRepository->method('get')->willReturnCallback(
            fn (): ?Config => $this->configResult ?? (new Config())->setMcpOrderPaymentId(self::PAYMENT_ID)
        );
        $this->paymentRepository->method('find')->willReturnCallback(
            fn (): ?Payment => $this->paymentResult
        );
        $this->paymentRepository->method('findAllowedPayments')->willReturnCallback(
            function (): array {
                if ($this->paymentResult === null) {
                    return [];
                }

                return [$this->paymentResult->getId() => $this->paymentResult];
            }
        );

        $this->catalogService = new OrderCatalogService($this->productClassRepository);
        $this->service = new OrderPlacementService(
            $this->orderDraftRepository,
            $this->catalogService,
            new OrderDeliveryResolver($this->deliveryRepository),
            new OrderPaymentResolver(
                $this->configRepository,
                $this->paymentRepository,
                $this->logger
            ),
            $this->orderFlow,
            $this->entityManager,
            $this->logger,
            $this->mailService
        );
    }

    // ================================================================
    //  T-06 正常系
    // ================================================================

    public function testPlacesOrderAndReturnsOrderNumber(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000, stock: 5);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(
            orderNo: '1000-1',
            orderDate: new DateTimeImmutable('2026-12-05 10:00:00'),
            amounts: $this->draftAmounts()
        );

        $this->orderDraftRepository->expects($this->once())
            ->method('markPlaced')
            ->with(
                self::DRAFT_ID,
                $this->isInstanceOf(DateTimeImmutable::class),
                '1000-1',
                'mcp_direct'
            );
        // 既定の nestingLevel=1（EC-CUBE のリクエストトランザクションの中）
        $this->connection->expects($this->once())
            ->method('createSavepoint')
            ->with($this->isType('string'));
        $this->connection->expects($this->once())
            ->method('releaseSavepoint')
            ->with($this->isType('string'));
        $this->connection->expects($this->never())->method('commit');
        $this->connection->expects($this->never())->method('rollBack');
        $this->mailService->expects($this->once())->method('sendOrderMail');

        $response = $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN]);

        $this->assertTrue($response['placed']);
        $this->assertSame('1000-1', $response['order_no']);
        $this->assertSame('2026-12-05 10:00:00', $response['order_date']);
        $this->assertSame($this->draftAmounts()->toArray(), $response['amounts']);
        $this->assertSame([[
            'product_class_id' => 1,
            'name' => 'テスト商品A',
            'code' => 'SKU-1',
            'quantity' => 2,
            'unit_price' => 1000,
            'total' => 2000,
        ]], $response['items']);
        $this->assertSame(['method' => '銀行振込'], $response['payment']);
        $this->assertSame(OrderToolMessages::PLACED_NOTE, $response['note']);
    }

    public function testRecordsOrderNumberAndChannelOnPlacement(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000, stock: 5);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(orderNo: '2000-9', amounts: $this->draftAmounts());

        $this->orderDraftRepository->expects($this->once())
            ->method('markPlaced')
            ->with(
                self::DRAFT_ID,
                $this->isInstanceOf(DateTimeImmutable::class),
                '2000-9',
                'mcp_gateway'
            );

        $response = $this->service->place(
            self::CUSTOMER_ID,
            ['token' => self::TOKEN],
            'mcp_gateway'
        );

        $this->assertTrue($response['placed']);
    }

    public function testUnknownChannelFallsBackToDirectConnection(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000, stock: 5);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(orderNo: '2000-10', amounts: $this->draftAmounts());

        $this->orderDraftRepository->expects($this->once())
            ->method('markPlaced')
            ->with(
                self::DRAFT_ID,
                $this->isInstanceOf(DateTimeImmutable::class),
                '2000-10',
                'mcp_direct'
            );

        $response = $this->service->place(
            self::CUSTOMER_ID,
            ['token' => self::TOKEN],
            'unknown_channel'
        );

        $this->assertTrue($response['placed']);
    }

    public function testResponseNeverContainsTokenOrHash(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(orderNo: '1000-1', amounts: $this->draftAmounts());

        $response = $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN]);
        $payload = (string) json_encode($response, JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString(self::TOKEN, $payload, '生 token を返さない');
        $this->assertStringNotContainsString(hash('sha256', self::TOKEN), $payload, 'ハッシュも返さない');
        $this->assertArrayNotHasKey('token', $response);
        $this->assertArrayNotHasKey('token_hash', $response);
    }

    public function testTokenIsLookedUpByItsSha256AndTheMember(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(amounts: $this->draftAmounts());

        $this->orderDraftRepository->expects($this->once())
            ->method('findByTokenHashForCustomer')
            ->with(hash('sha256', self::TOKEN), self::CUSTOMER_ID)
            ->willReturn($this->draft);

        $this->service->place(self::CUSTOMER_ID, ['token' => ' ' . self::TOKEN . ' ']);
    }

    // ================================================================
    //  T-07 異常系（ドラフト不在・期限切れ・二重実行）
    // ================================================================

    public function testRejectsUnknownToken(): void
    {
        $this->orderDraftRepository->method('findByTokenHashForCustomer')->willReturn(null);
        $this->orderDraftRepository->expects($this->never())->method('claimForPlacement');
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::DRAFT_NOT_FOUND],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testRejectsExpiredDraftWithTheSameMessageAsUnknownToken(): void
    {
        $this->givenDraft(expiresAt: new DateTimeImmutable('-1 minute'));
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::DRAFT_NOT_FOUND],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testRejectsDraftThatIsAlreadyPlaced(): void
    {
        $this->givenDraft(status: OrderDraft::STATUS_PLACED);
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::DRAFT_NOT_FOUND],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    /**
     * 二重実行の排他（R-03）。
     *
     * 同じ token で 2 本目が来たら、条件付き UPDATE が 0 件を返す。
     * 2 本目は「見つからない」になり、受注は 1 件しか作られない。
     */
    public function testSecondExecutionIsRejectedByTheConditionalUpdate(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000, stock: 5);
        $this->givenDraft();
        $this->givenOrder(amounts: $this->draftAmounts());

        $claims = [true, false];
        $this->orderDraftRepository->method('claimForPlacement')
            ->willReturnCallback(function () use (&$claims): bool {
                return array_shift($claims) ?? false;
            });
        $this->orderDraftRepository->expects($this->once())->method('markPlaced');
        $this->orderFlow->expects($this->once())->method('apply');

        $first = $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN]);
        $second = $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN]);

        $this->assertTrue($first['placed']);
        $this->assertSame(['error' => OrderToolMessages::DRAFT_NOT_FOUND], $second);
    }

    public function testClaimIsMadeWithTheDraftIdAndCurrentTime(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenOrder(amounts: $this->draftAmounts());

        $this->orderDraftRepository->expects($this->once())
            ->method('claimForPlacement')
            ->with(self::DRAFT_ID, $this->isInstanceOf(DateTimeImmutable::class))
            ->willReturn(true);

        $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN]);
    }

    // ================================================================
    //  T-07 異常系（金額・在庫・支払方法）
    // ================================================================

    /**
     * 金額が 1 つでも違えば注文しない（5 つの金額すべてを突き合わせる）。
     *
     * @return iterable<string, array{0: OrderAmounts}>
     */
    public function provideChangedAmounts(): iterable
    {
        yield '小計' => [new OrderAmounts(2001, 500, 0, 100, 2601)];
        yield '送料' => [new OrderAmounts(2000, 501, 0, 100, 2601)];
        yield '手数料' => [new OrderAmounts(2000, 500, 1, 100, 2601)];
        yield '税' => [new OrderAmounts(2000, 500, 0, 101, 2601)];
        yield '合計' => [new OrderAmounts(2000, 500, 0, 100, 2602)];
    }

    /**
     * @dataProvider provideChangedAmounts
     */
    public function testRejectsWhenTheRecomputedAmountsDiffer(OrderAmounts $changed): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(amounts: $changed);

        $this->orderDraftRepository->expects($this->never())->method('markPlaced');
        $this->connection->expects($this->once())
            ->method('rollbackSavepoint')
            ->with($this->isType('string'));
        $this->connection->expects($this->never())->method('rollBack');

        $this->assertSame(
            ['error' => OrderToolMessages::PRICES_CHANGED],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testReleasesTheDraftWhenPlacementFails(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(amounts: new OrderAmounts(1, 0, 0, 0, 1));

        $this->orderDraftRepository->expects($this->once())
            ->method('release')
            ->with(self::DRAFT_ID);

        $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN]);
    }

    public function testRejectsStockShortageDiscoveredAfterPrepare(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000, stock: 1);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => 'Not enough stock for "テスト商品A". Available: 1.'],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testRejectsPriceRiseOverThePluginCap(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $overCap = new OrderAmounts(50001, 0, 0, 0, 50001);
        $this->givenDraft($overCap);
        $this->givenClaim(true);
        // 上限は apply() の前（draft の金額）で確かめるので購入フローは呼ばない。
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::TOTAL_LIMIT],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testRejectsWhenDraftItemUnitPriceDiffersFromCurrentPrice(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        // prepare 時は 1000 円。その後、商品の税抜単価が 1001 円に上がった。
        $this->givenProduct(1, 'テスト商品A', 1001);
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::PRICES_CHANGED],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testRejectsWhenDraftHasDuplicateItemsForTheSameProductClass(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        // 本来 prepare は規格ごとに 1 行へまとめる。重複行があれば数量が合わない。
        $this->givenDraft(items: [
            ['product_class_id' => 1, 'quantity' => 1, 'unit_price' => 1000],
            ['product_class_id' => 1, 'quantity' => 1, 'unit_price' => 1000],
        ]);
        $this->givenClaim(true);
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::PRICES_CHANGED],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testRejectsWhenThePaymentSettingChangedAfterPrepare(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->configResult = (new Config())->setMcpOrderPaymentId(6);
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::ORDERING_UNAVAILABLE],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testRejectsWhenThePaymentBecameUnavailable(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->paymentResult = $this->payment(self::PAYMENT_ID, '銀行振込', visible: false);
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::ORDERING_UNAVAILABLE],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testRejectsWhenTheTotalExceedsThePaymentRule(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $amounts = new OrderAmounts(2000, 500, 0, 100, 2601);
        $this->givenDraft($amounts);
        $this->givenClaim(true);
        $this->paymentResult = $this->payment(self::PAYMENT_ID, '銀行振込', ruleMax: 2600);
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::PAYMENT_LIMIT],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testRejectsWhenTheTotalIsBelowThePaymentMinimum(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $amounts = new OrderAmounts(2000, 500, 0, 100, 2600);
        $this->givenDraft($amounts);
        $this->givenClaim(true);
        $this->paymentResult = $this->payment(self::PAYMENT_ID, '銀行振込', ruleMin: 2601);
        $this->orderFlow->expects($this->never())->method('apply');

        $this->assertSame(
            ['error' => OrderToolMessages::PAYMENT_MINIMUM],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    // ================================================================
    //  トランザクションと想定外の例外
    // ================================================================

    public function testUnexpectedExceptionIsSanitizedAndRolledBack(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->orderFlow->method('apply')->willThrowException(
            new \RuntimeException('SQLSTATE[HY000] secret table dtb_order')
        );

        $this->connection->expects($this->once())
            ->method('rollbackSavepoint')
            ->with($this->isType('string'));
        $this->connection->expects($this->never())->method('rollBack');
        $this->logger->expects($this->once())
            ->method('error')
            ->with('AiChatAssistant42: place_order failed', $this->anything());

        $response = $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN]);

        $this->assertSame(['error' => OrderToolMessages::UNEXPECTED_ERROR], $response);
        $this->assertStringNotContainsString('SQLSTATE', $response['error']);
        $this->assertStringNotContainsString('dtb_', $response['error']);
    }

    /**
     * EC-CUBE はリクエストをトランザクションで括る（入れ子）。
     *
     * 失敗時は自分の savepoint まで巻き戻し、外側のトランザクションは生かす。
     * rollback-only を立てて外側ごと巻き戻すと、失敗応答を返した後の監査ログの
     * flush まで失敗する（DBAL 3.5 の入れ子 rollBack は SQL を発行しない）。
     */
    public function testNestedTransactionRollsBackToSavepointAndKeepsOuterTransactionAlive(): void
    {
        $this->nestingLevel = 1;
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(amounts: new OrderAmounts(1, 0, 0, 0, 1));

        $this->connection->expects($this->once())
            ->method('createSavepoint')
            ->with($this->isType('string'));
        $this->connection->expects($this->once())
            ->method('rollbackSavepoint')
            ->with($this->isType('string'));
        $this->connection->expects($this->never())->method('setRollbackOnly');
        $this->connection->expects($this->never())->method('rollBack');
        $this->connection->expects($this->never())->method('beginTransaction');
        $this->connection->expects($this->never())->method('commit');

        $this->assertSame(
            ['error' => OrderToolMessages::PRICES_CHANGED],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testStandaloneTransactionCommitsWhenThereIsNoOuterTransaction(): void
    {
        $this->nestingLevel = 0;
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(amounts: $this->draftAmounts());

        $this->connection->expects($this->once())->method('beginTransaction');
        $this->connection->expects($this->once())->method('commit');
        $this->connection->expects($this->never())->method('createSavepoint');
        $this->connection->expects($this->never())->method('rollBack');

        $response = $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN]);

        $this->assertTrue($response['placed']);
    }

    public function testStandaloneTransactionRollsBackOnFailure(): void
    {
        $this->nestingLevel = 0;
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(amounts: new OrderAmounts(1, 0, 0, 0, 1));

        $this->connection->expects($this->once())->method('beginTransaction');
        $this->connection->expects($this->once())->method('rollBack');
        $this->connection->expects($this->never())->method('rollbackSavepoint');

        $this->assertSame(
            ['error' => OrderToolMessages::PRICES_CHANGED],
            $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN])
        );
    }

    public function testMailFailureDoesNotFailThePlacement(): void
    {
        $this->givenProduct(1, 'テスト商品A', 1000);
        $this->givenDraft();
        $this->givenClaim(true);
        $this->givenOrder(orderNo: '1000-9', amounts: $this->draftAmounts());
        $this->mailService->method('sendOrderMail')
            ->willThrowException(new \RuntimeException('MAILER_DSN is invalid'));

        $this->logger->expects($this->once())
            ->method('warning')
            ->with('AiChatAssistant42: order mail could not be sent', $this->anything());

        $response = $this->service->place(self::CUSTOMER_ID, ['token' => self::TOKEN]);

        $this->assertTrue($response['placed']);
        $this->assertSame('1000-9', $response['order_no']);
    }

    public function testEmptyTokenIsRejectedWithoutTouchingTheDatabase(): void
    {
        $this->orderDraftRepository->expects($this->never())->method('findByTokenHashForCustomer');
        $this->connection->expects($this->never())->method('beginTransaction');
        $this->connection->expects($this->never())->method('createSavepoint');

        $this->assertSame(
            ['error' => OrderToolMessages::DRAFT_NOT_FOUND],
            $this->service->place(self::CUSTOMER_ID, ['token' => ''])
        );
    }

    // ================================================================
    //  Helper
    // ================================================================

    private OrderDraft $draft;

    private function draftAmounts(): OrderAmounts
    {
        return new OrderAmounts(2000, 500, 0, 100, 2600);
    }

    /**
     * @param array<int, array{product_class_id: int, quantity: int, unit_price: int}>|null $items
     */
    private function givenDraft(
        ?OrderAmounts $amounts = null,
        int $status = OrderDraft::STATUS_PREPARED,
        ?DateTimeImmutable $expiresAt = null,
        ?array $items = null
    ): void {
        $amounts ??= $this->draftAmounts();

        $draft = (new OrderDraft())
            ->setCustomerId(self::CUSTOMER_ID)
            ->setTokenHash(hash('sha256', self::TOKEN))
            ->setPaymentId(self::PAYMENT_ID)
            ->setPrefId(13)
            ->setAddr01('千代田区丸の内')
            ->setAddr02('丸の内ビル')
            ->setSubtotal($amounts->subtotal())
            ->setDeliveryFeeTotal($amounts->deliveryFeeTotal())
            ->setCharge($amounts->charge())
            ->setTax($amounts->tax())
            ->setTotal($amounts->total())
            ->setStatus($status)
            ->setExpiresAt($expiresAt ?? new DateTimeImmutable('+' . OrderDraft::DRAFT_TTL_MINUTES . ' minutes'));

        $property = new \ReflectionProperty(OrderDraft::class, 'id');
        $property->setAccessible(true);
        $property->setValue($draft, self::DRAFT_ID);

        $this->draft = $draft;

        $items ??= [['product_class_id' => 1, 'quantity' => 2, 'unit_price' => 1000]];
        $draftItems = [];
        foreach ($items as $item) {
            $draftItems[] = (new OrderDraftItem())
                ->setDraft($draft)
                ->setProductClassId($item['product_class_id'])
                ->setQuantity($item['quantity'])
                ->setUnitPrice($item['unit_price']);
        }

        $this->orderDraftRepository->method('findByTokenHashForCustomer')->willReturn($draft);
        $this->orderDraftRepository->method('findItems')->willReturn($draftItems);
    }

    private function givenClaim(bool $claimed): void
    {
        $this->orderDraftRepository->method('claimForPlacement')->willReturn($claimed);
    }

    private function givenOrder(
        string $orderNo = '1000-1',
        ?DateTimeImmutable $orderDate = null,
        ?OrderAmounts $amounts = null
    ): void {
        $amounts ??= $this->draftAmounts();

        $order = $this->createMock(Order::class);
        $order->method('getId')->willReturn(100);
        $order->method('getOrderNo')->willReturn($orderNo);
        $order->method('getOrderDate')->willReturn($orderDate ?? new DateTimeImmutable('2026-12-05 10:00:00'));
        $order->method('getSubtotal')->willReturn((string) $amounts->subtotal());
        $order->method('getDeliveryFeeTotal')->willReturn((string) $amounts->deliveryFeeTotal());
        $order->method('getCharge')->willReturn((string) $amounts->charge());
        $order->method('getTax')->willReturn((string) $amounts->tax());
        $order->method('getTotal')->willReturn((string) $amounts->total());

        $this->orderFlow->method('apply')->willReturn($order);
    }

    private function givenProduct(int $id, string $name, int $price, int $stock = 10): void
    {
        $product = $this->createMock(Product::class);
        $product->method('getName')->willReturn($name);
        $product->method('getStatus')->willReturn($this->master(ProductStatus::class, ProductStatus::DISPLAY_SHOW));

        $productClass = $this->createMock(ProductClass::class);
        $productClass->method('getId')->willReturn($id);
        $productClass->method('getCode')->willReturn('SKU-' . $id);
        $productClass->method('getStock')->willReturn($stock);
        $productClass->method('isStockUnlimited')->willReturn(false);
        $productClass->method('getSaleLimit')->willReturn(null);
        $productClass->method('getPrice02')->willReturn($price);
        $productClass->method('isVisible')->willReturn(true);
        $productClass->method('getProduct')->willReturn($product);
        $productClass->method('getSaleType')->willReturn($this->master(SaleType::class, 1));

        $this->productClasses[$id] = $productClass;
    }

    private function payment(
        int $id,
        string $method,
        bool $visible = true,
        ?int $ruleMax = null,
        ?int $ruleMin = null
    ): Payment {
        $payment = $this->createMock(Payment::class);
        $payment->method('getId')->willReturn($id);
        $payment->method('getMethod')->willReturn($method);
        $payment->method('isVisible')->willReturn($visible);
        $payment->method('getMethodClass')->willReturn(OrderPaymentResolver::CASH_METHOD_CLASS);
        $payment->method('getRuleMin')->willReturn($ruleMin);
        $payment->method('getRuleMax')->willReturn($ruleMax);
        $payment->method('getCharge')->willReturn(0);

        return $payment;
    }

    private function master(string $class, mixed $value): object
    {
        $master = $this->createMock($class);
        if (method_exists($master, 'getId')) {
            $master->method('getId')->willReturn($value);
        }

        return $master;
    }
}
