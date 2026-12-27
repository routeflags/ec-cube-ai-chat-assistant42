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

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\FilterCollection;
use PHPUnit\Framework\TestCase;
use Eccube\Repository\OrderRepository;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\McpAvailability;
use Plugin\AiChatAssistant42\Service\McpHttpService;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;
use Plugin\AiChatAssistant42\Service\ProductToolExecutor;
use Plugin\AiChatAssistant42\Service\ShopContextService;

/**
 * McpHttpService::buildWellKnownPayload() の表示名解決を検証する。
 *
 * DB のショップ名優先、未設定・未注入・DB 不可時は汎用名フォールバック、
 * serverInfo.name（機械向け識別子）は不変であることを確認する。
 */
class McpHttpServiceTest extends TestCase
{
    private ProductRepository $productRepository;

    protected function setUp(): void
    {
        $this->productRepository = $this->createMock(ProductRepository::class);
        $this->productRepository->method('getToolDefinitions')->willReturn([]);
    }

    /**
     * @param array<int, array> $definitions
     */
    private function createService(array $definitions = []): McpHttpService
    {
        $repository = $this->createMock(ProductRepository::class);
        $repository->method('getToolDefinitions')->willReturn($definitions);

        return new McpHttpService($repository);
    }

    public function testDisplayNameUsesConfiguredShopName(): void
    {
        $shopContext = $this->createMock(ShopContextService::class);
        $shopContext->method('getConfiguredShopName')->willReturn('テスト商店');

        $service = new McpHttpService($this->productRepository, null, $shopContext);
        $payload = $service->buildWellKnownPayload('https://example.test');

        $this->assertSame('テスト商店', $payload['name']);
    }

    public function testDisplayNameFallsBackWhenShopNameUnset(): void
    {
        $shopContext = $this->createMock(ShopContextService::class);
        $shopContext->method('getConfiguredShopName')->willReturn(null);

        $service = new McpHttpService($this->productRepository, null, $shopContext);
        $payload = $service->buildWellKnownPayload('https://example.test');

        $this->assertSame(McpHttpService::FALLBACK_DISPLAY_NAME, $payload['name']);
    }

    public function testDisplayNameFallsBackWhenServiceNotInjected(): void
    {
        $service = new McpHttpService($this->productRepository);
        $payload = $service->buildWellKnownPayload('https://example.test');

        $this->assertSame('EC-CUBE MCP', $payload['name']);
    }

    public function testDisplayNameFallsBackWhenDatabaseUnavailable(): void
    {
        $shopContext = $this->createMock(ShopContextService::class);
        $shopContext->method('getConfiguredShopName')->willThrowException(new \RuntimeException('DB down'));

        $service = new McpHttpService($this->productRepository, null, $shopContext);
        $payload = $service->buildWellKnownPayload('https://example.test');

        $this->assertSame(McpHttpService::FALLBACK_DISPLAY_NAME, $payload['name']);
    }

    public function testServerInfoNameStaysMachineIdentifier(): void
    {
        $shopContext = $this->createMock(ShopContextService::class);
        $shopContext->method('getConfiguredShopName')->willReturn('テスト商店');

        $service = new McpHttpService($this->productRepository, null, $shopContext);
        $payload = $service->buildWellKnownPayload('https://example.test');

        $this->assertSame('ec-mcp', $payload['serverInfo']['name']);
    }

    // ------------------------------------------------------------------
    //  ツールメタデータ（ChatGPT / Claude の登録要件）
    // ------------------------------------------------------------------

    public function testToolCatalogExposesTitleAndAnnotations(): void
    {
        $service = $this->createService(ProductToolDefinition::all());
        $catalog = $service->buildToolCatalog();

        $this->assertCount(11, $catalog);
        // 読み取り系は readOnly。注文の書き込み 2 ツールだけが状態を変える。
        $writeTools = ['prepare_order', 'place_order'];

        foreach ($catalog as $tool) {
            $this->assertNotSame('', $tool['title']);
            $this->assertFalse($tool['annotations']['openWorldHint'], $tool['name']);
            $this->assertArrayHasKey('type', $tool['inputSchema']);

            if (in_array($tool['name'], $writeTools, true)) {
                $this->assertFalse($tool['annotations']['readOnlyHint'], $tool['name'] . ' は書き込み');
                continue;
            }

            $this->assertTrue($tool['annotations']['readOnlyHint'], $tool['name']);
            $this->assertFalse($tool['annotations']['destructiveHint'], $tool['name']);
        }

        $destructive = array_values(array_filter(
            $catalog,
            static fn (array $tool): bool => ($tool['annotations']['destructiveHint'] ?? false) === true
        ));
        $this->assertSame(['place_order'], array_column($destructive, 'name'), '取り消せないのは確定だけ');
    }

    /**
     * ツール単位の認可宣言。
     *
     * 商品カタログ 7 ツールは oauth2 + catalog.read、会員本人の注文を読む 2 ツールは
     * oauth2 + orders.read、注文を書く 2 ツールは oauth2 + orders.write を宣言する。
     * `/mcp` は全リクエストで認証必須なので、商品カタログも oauth2 を宣言する。
     */
    public function testEveryToolDeclaresOAuthScope(): void
    {
        $service = $this->createService(ProductToolDefinition::all());

        $schemes = [];
        foreach ($service->buildToolCatalog() as $tool) {
            $schemes[$tool['name']] = $tool['_meta']['securitySchemes'] ?? [];
        }

        foreach (['get_order_history', 'get_order_detail'] as $name) {
            $this->assertSame([['type' => 'oauth2', 'scopes' => [McpOAuthScopes::ORDERS_READ]]], $schemes[$name], $name);
        }

        foreach (['prepare_order', 'place_order'] as $name) {
            $this->assertSame([['type' => 'oauth2', 'scopes' => [McpOAuthScopes::ORDERS_WRITE]]], $schemes[$name], $name);
        }

        foreach (['search_products', 'get_product_detail', 'get_stock', 'get_categories', 'get_category_products', 'get_tags', 'search_by_tag'] as $name) {
            $this->assertSame([['type' => 'oauth2', 'scopes' => [McpOAuthScopes::CATALOG_READ]]], $schemes[$name], $name . ' は catalog.read を宣言する');
        }

        $this->assertCount(11, $schemes);
    }

    /**
     * tools/list は会員の有無にかかわらず 2 ツールを載せる。
     *
     * 接続時にクライアントが「使えるがログインが必要」と把握できるようにするため
     * （tools/list の時点で絞ると、認証後に一覧が変わって見える）。
     */
    public function testToolsListAdvertisesOrderToolsWithoutMember(): void
    {
        $service = $this->createService(ProductToolDefinition::all());

        $names = array_column($service->handleToolsList(1)['result']['tools'], 'name');

        $this->assertContains('get_order_history', $names);
        $this->assertContains('get_order_detail', $names);
        $this->assertContains('prepare_order', $names);
        $this->assertContains('place_order', $names);
    }

    public function testToolsListAndDiscoveryShareOneCatalog(): void
    {
        $service = $this->createService(ProductToolDefinition::all());

        $list = $service->handleToolsList(1);
        $wellKnown = $service->buildWellKnownPayload('https://example.test');

        $this->assertSame($wellKnown['tools'], $list['result']['tools']);
    }

    public function testToolDescriptionsCarryNoBehaviouralInstructions(): void
    {
        foreach (ProductToolDefinition::all() as $tool) {
            $this->assertStringNotContainsString('してください', $tool['description'], $tool['name']);
            $this->assertStringNotContainsString('example.com', $tool['description'], $tool['name']);
        }
    }

    // ------------------------------------------------------------------
    //  プロトコルバージョン交渉
    // ------------------------------------------------------------------

    public function testInitializeEchoesSupportedProtocolVersion(): void
    {
        $service = $this->createService();
        $result = $service->handleInitialize(1, '2025-06-18');

        $this->assertSame('2025-06-18', $result['result']['protocolVersion']);
        $this->assertNotSame('', $result['result']['instructions']);
    }

    public function testInitializeAcceptsEveryAdvertisedVersion(): void
    {
        $service = $this->createService();

        foreach (McpHttpService::SUPPORTED_PROTOCOL_VERSIONS as $version) {
            $result = $service->handleInitialize(1, $version);
            $this->assertSame($version, $result['result']['protocolVersion']);
        }
    }

    public function testInitializeFallsBackForUnsupportedVersion(): void
    {
        $service = $this->createService();
        $result = $service->handleInitialize(1, '1999-01-01');

        $this->assertSame(McpHttpService::PROTOCOL_VERSION, $result['result']['protocolVersion']);
    }

    public function testInitializeFallsBackWithoutVersion(): void
    {
        $service = $this->createService();
        $result = $service->handleInitialize(1);

        $this->assertSame(McpHttpService::PROTOCOL_VERSION, $result['result']['protocolVersion']);
    }

    // ------------------------------------------------------------------
    //  tools/call のエラー表現（不具合 B: 必須引数欠落は isError で返す）
    // ------------------------------------------------------------------

    /**
     * tools/call を ProductToolExecutor 経由で実行するサービスを作る。
     *
     * 本番では ProductRepository::executeTool() が ProductToolExecutor に委譲するため、
     * その委譲をそのまま再現する。
     */
    private function createServiceWithRealToolExecutor(): McpHttpService
    {
        $repository = $this->createMock(ProductRepository::class);
        $repository->method('executeTool')->willReturnCallback(
            fn (string $name, array $args): array => (new ProductToolExecutor($repository))->execute($name, $args)
        );

        return new McpHttpService($repository);
    }

    public function testMissingRequiredArgumentIsReportedAsMcpError(): void
    {
        $service = $this->createServiceWithRealToolExecutor();

        $response = $service->handleToolsCall(
            ['params' => ['name' => 'get_product_detail', 'arguments' => []]],
            1
        );

        $this->assertTrue($response['result']['isError'], '必須引数欠落は MCP のエラーとして返す');
        $payload = json_decode($response['result']['content'][0]['text'], true);
        $this->assertSame('product_id is required.', $payload['error']);
    }

    public function testSuccessfulToolCallIsNotMarkedAsError(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $repository->method('executeTool')->willReturn([['id' => 3, 'name' => '人気']]);

        $service = new McpHttpService($repository);
        $response = $service->handleToolsCall(
            ['params' => ['name' => 'get_tags', 'arguments' => []]],
            1
        );

        $this->assertArrayNotHasKey('isError', $response['result'], '正常結果に isError を付けない');
        $this->assertSame(
            [['id' => 3, 'name' => '人気']],
            json_decode($response['result']['content'][0]['text'], true)
        );
    }

    public function testThrowingToolCallIsReportedAsMcpError(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $repository->method('executeTool')->willThrowException(new \InvalidArgumentException('Unknown tool: x'));

        $service = new McpHttpService($repository);
        $response = $service->handleToolsCall(['params' => ['name' => 'x', 'arguments' => []]], 1);

        $this->assertTrue($response['result']['isError']);
        $payload = json_decode($response['result']['content'][0]['text'], true);
        $this->assertSame('Unknown tool: x', $payload['error']);
    }

    // ------------------------------------------------------------------
    //  注文ツール（会員 ID の受け渡し）
    // ------------------------------------------------------------------

    /**
     * OrderRepository まで配線したサービスを作る。
     *
     * 注文ツールは購入処理中・決済処理中の受注を隠す Doctrine フィルタを
     * 有効化するため、EntityManager も渡す。
     */
    private function createServiceWithOrderRepository(
        OrderRepository $orderRepository,
        ?EntityManagerInterface $entityManager = null
    ): McpHttpService {
        if ($entityManager === null) {
            $filters = $this->createMock(FilterCollection::class);
            $filters->method('isEnabled')->willReturn(false);

            $entityManager = $this->createMock(EntityManagerInterface::class);
            $entityManager->method('getFilters')->willReturn($filters);
        }

        $repository = $this->createMock(ProductRepository::class);
        $repository->method('getToolDefinitions')->willReturn(ProductToolDefinition::all());

        return new McpHttpService(
            $repository,
            null,
            null,
            new ProductToolExecutor($repository, $orderRepository, $entityManager)
        );
    }

    /**
     * 履歴・詳細の取得中だけ購入処理中（ドラフト）を隠す。
     *
     * 注文番号が未採番のまま残った受注を履歴に並べないこと、および
     * フィルタを呼び出し前の状態へ戻すことの 2 点を固定する。
     */
    public function testOrderLookupHidesIncompleteOrdersOnlyWhileQuerying(): void
    {
        $orderRepository = $this->createMock(OrderRepository::class);
        $orderRepository->method('findBy')->willReturn([]);

        $filters = $this->createMock(FilterCollection::class);
        $filters->method('isEnabled')->willReturn(false);
        $filters->expects(self::exactly(2))
            ->method('enable')
            ->with('incomplete_order_status_hidden');
        $filters->expects(self::exactly(2))
            ->method('disable')
            ->with('incomplete_order_status_hidden');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getFilters')->willReturn($filters);

        $service = $this->createServiceWithOrderRepository($orderRepository, $entityManager);
        $service->handleToolsCall(
            ['params' => ['name' => 'get_order_history', 'arguments' => []]],
            1,
            null,
            42
        );
        $service->handleToolsCall(
            ['params' => ['name' => 'get_order_detail', 'arguments' => ['order_no' => '1000-1']]],
            2,
            null,
            42
        );
    }

    /**
     * 会員 ID はツール引数ではなく handleToolsCall の引数で渡す。
     *
     * AI が返す arguments に会員 ID を入れさせないことが、
     * 「他人の会員 ID を指定して注文を読む」経路をふさぐ要点。
     */
    public function testCustomerIdReachesOrderToolWithoutBeingAToolArgument(): void
    {
        $orderRepository = $this->createMock(OrderRepository::class);
        $orderRepository->expects(self::once())
            ->method('findBy')
            ->with(['Customer' => 42], ['order_date' => 'DESC'], 5)
            ->willReturn([]);

        $service = $this->createServiceWithOrderRepository($orderRepository);
        $response = $service->handleToolsCall(
            ['params' => ['name' => 'get_order_history', 'arguments' => []]],
            1,
            null,
            42
        );

        $this->assertArrayNotHasKey('isError', $response['result']);
        $this->assertSame([], json_decode($response['result']['content'][0]['text'], true));
    }

    public function testOrderToolCallWithoutCustomerIsReportedAsMcpError(): void
    {
        $orderRepository = $this->createMock(OrderRepository::class);
        $orderRepository->expects(self::never())->method('findBy');

        $service = $this->createServiceWithOrderRepository($orderRepository);
        $response = $service->handleToolsCall(
            ['params' => ['name' => 'get_order_history', 'arguments' => []]],
            1
        );

        $this->assertTrue($response['result']['isError'], '会員不明の注文ツールはエラーとして返す');
        $payload = json_decode($response['result']['content'][0]['text'], true);
        $this->assertStringContainsString('OAuth', $payload['error']);
    }

    /**
     * executor 未注入（商品カタログだけの構成）でも例外にせず、注文は読まない。
     *
     * この経路は ProductRepository::executeTool() に委譲され、そこには
     * OrderRepository が無いため、会員 ID があっても注文ツールはエラーになる
     * （読めないものを「全件」で返すより閉じる）。本番の配線は services.yaml が
     * executor を注入し、ServiceWiringTest::testMcpHttpServiceReceivesToolExecutorByName
     * が固定する。
     */
    public function testOrderToolCallWithoutExecutorFailsClosed(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $repository->method('executeTool')->willReturnCallback(
            fn (string $name, array $args): array => (new ProductToolExecutor($repository))->execute($name, $args)
        );

        $service = new McpHttpService($repository);
        $response = $service->handleToolsCall(
            ['params' => ['name' => 'get_order_detail', 'arguments' => ['order_no' => '1000-1']]],
            1,
            null,
            42
        );

        $this->assertTrue($response['result']['isError'], '注文は 1 件も返さない');
        $payload = json_decode($response['result']['content'][0]['text'], true);
        $this->assertArrayHasKey('error', $payload);
    }

    /**
     * 注文の経路（ゲートウェイ経由か直接接続か）が実行層へ渡る。
     */
    public function testOrderChannelReachesToolExecutor(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $executor = $this->createMock(ProductToolExecutor::class);
        $executor->expects(self::once())
            ->method('execute')
            ->with('place_order', ['token' => 'token-value'], 42, 'mcp_gateway')
            ->willReturn(['placed' => true]);

        $service = new McpHttpService($repository, null, null, $executor);
        $response = $service->handleToolsCall(
            ['params' => ['name' => 'place_order', 'arguments' => ['token' => 'token-value']]],
            1,
            null,
            42,
            'mcp_gateway'
        );

        $this->assertArrayNotHasKey('isError', $response['result']);
    }

    public function testWellKnownReportsTermsAcknowledgement(): void
    {
        $acknowledged = $this->availability(true, true);
        $service = new McpHttpService($this->productRepository, null, null, null, $acknowledged);
        $this->assertTrue($service->buildWellKnownPayload('https://example.test')['termsAcknowledged']);

        $notAcknowledged = $this->availability(true, false);
        $service = new McpHttpService($this->productRepository, null, null, null, $notAcknowledged);
        $this->assertFalse($service->buildWellKnownPayload('https://example.test')['termsAcknowledged']);

        $service = new McpHttpService($this->productRepository);
        $this->assertFalse(
            $service->buildWellKnownPayload('https://example.test')['termsAcknowledged'],
            '未注入なら未確認として返す'
        );
    }

    private function availability(bool $enabled, bool $termsAcknowledged): McpAvailability
    {
        $config = (new Config())
            ->setMcpEnabled($enabled ? 1 : 0)
            ->setMcpTermsAcknowledged($termsAcknowledged ? 1 : 0);
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return new McpAvailability($repository);
    }
}
