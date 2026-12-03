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

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\AiAgent\OpenAiAgent;
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;
use Plugin\AiChatAssistant42\Service\ProductToolExecutor;
use Psr\Http\Message\RequestInterface;

/**
 * OpenAiAgent のツール呼び出しループと文脈引き継ぎを検証する。
 *
 * Guzzle の MockHandler でプロバイダ応答を差し替え、Middleware::mapRequest で
 * 実際に送信された payload を捕獲する（外部ネットワークへは一切出ない）。
 * 検証対象は「AI に何が届き、何が返るか」: tool_call の実行結果が role=tool で
 * 再送されること、規格・画像・タグが欠損せず渡ること、history が新規メッセージの
 * 前に並ぶこと、ツール失敗でターンが死なないこと。
 */
class AiAgentToolLoopTest extends TestCase
{
    private const API_KEY = 'sk-test-dummy';

    /** @var array<int, array<string, mixed>> 送信された payload の記録 */
    private array $capturedPayloads = [];

    protected function setUp(): void
    {
        $this->capturedPayloads = [];
    }

    // ================================================================
    //  Helper
    // ================================================================

    /**
     * MockHandler + リクエスト捕獲付きで OpenAiAgent を組み立てる。
     *
     * private $httpClient は Reflection で差し替える。AiModelRegistry は
     * 注入せず（既定の null）、ai_models.json の有無で結果が変わらないようにする。
     *
     * @param array<int, Response> $responses プロバイダの応答キュー
     */
    private function createAgent(array $responses): OpenAiAgent
    {
        $agent = new OpenAiAgent(self::API_KEY, 'gpt-4o', 1024, 'テスト用システムプロンプト');
        $agent->setModelRegistry(null);

        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::mapRequest(function (RequestInterface $request): RequestInterface {
            $decoded = json_decode((string) $request->getBody(), true);
            $this->capturedPayloads[] = is_array($decoded) ? $decoded : [];

            return $request;
        }));

        $property = new \ReflectionProperty(OpenAiAgent::class, 'httpClient');
        $property->setAccessible(true);
        $property->setValue($agent, new Client(['handler' => $stack]));

        return $agent;
    }

    /**
     * ツール実体を ProductToolExecutor に委譲する executor を返す。
     */
    private function createExecutor(ProductRepository $repository): callable
    {
        return function (string $name, array $args) use ($repository): array {
            return (new ProductToolExecutor($repository))->execute($name, $args);
        };
    }

    /**
     * tool_calls だけを返すプロバイダ応答を組み立てる。
     *
     * @param array<int, array{name: string, args: array<string, mixed>, id: string}> $calls
     */
    private function toolCallsResponse(array $calls): Response
    {
        $toolCalls = [];
        foreach ($calls as $call) {
            $toolCalls[] = [
                'id' => $call['id'],
                'type' => 'function',
                'function' => [
                    'name' => $call['name'],
                    'arguments' => json_encode($call['args'], JSON_UNESCAPED_UNICODE),
                ],
            ];
        }

        return $this->jsonResponse([
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => $toolCalls,
                ],
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5],
        ]);
    }

    /**
     * 単一の tool_call を返す応答（典型ケース用）。
     *
     * @param array<string, mixed> $args
     */
    private function toolCallResponse(string $name, array $args, string $id = 'call_1'): Response
    {
        return $this->toolCallsResponse([['name' => $name, 'args' => $args, 'id' => $id]]);
    }

    /**
     * ツール呼び出しを伴わない最終回答の応答を組み立てる。
     */
    private function finalResponse(string $text): Response
    {
        return $this->jsonResponse([
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => $text],
            ]],
            'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 8],
        ]);
    }

    private function jsonResponse(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 捕獲した送信 payload の一覧。
     *
     * @return array<int, array<string, mixed>>
     */
    private function capturedRequests(): array
    {
        return $this->capturedPayloads;
    }

    /**
     * 指定回目の送信に含まれる role=tool メッセージ。
     *
     * @return array<int, array<string, mixed>>
     */
    private function toolMessages(int $requestIndex): array
    {
        $messages = $this->capturedPayloads[$requestIndex]['messages'] ?? [];

        return array_values(array_filter(
            $messages,
            static fn (array $message): bool => ($message['role'] ?? '') === 'tool'
        ));
    }

    // ================================================================
    //  S1 検索 → tool 結果 → 最終回答
    // ================================================================

    public function testSearchToolResultReachesFinalReply(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $repository->expects(self::once())
            ->method('search')
            ->with('初心者向け', null, 5, 0)
            ->willReturn([['id' => 1, 'name' => '初心者向けスターターキット', 'price' => '1980']]);

        $agent = $this->createAgent([
            $this->toolCallResponse('search_products', ['keyword' => '初心者向け', 'limit' => 5]),
            $this->finalResponse('「初心者向けスターターキット」がおすすめです。'),
        ]);

        $result = $agent->chat(
            '初心者向けの商品は？',
            ProductToolDefinition::all(),
            $this->createExecutor($repository)
        );

        self::assertSame(['search_products'], $result['tools_used']);
        self::assertStringContainsString('初心者向けスターターキット', $result['reply']);

        $requests = $this->capturedRequests();
        self::assertCount(2, $requests, 'ツール結果を含めて 2 回送信される');
        $toolMessages = $this->toolMessages(1);
        self::assertCount(1, $toolMessages);
        self::assertStringContainsString('初心者向けスターターキット', $toolMessages[0]['content']);
    }

    // ================================================================
    //  S3 商品詳細（規格・画像・タグ）
    // ================================================================

    public function testProductDetailToolExposesClassesImagesTags(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $repository->expects(self::once())
            ->method('getDetail')
            ->with(12)
            ->willReturn([
                'id' => 12,
                'name' => 'テスト商品',
                'classes' => [['class_id' => 101, 'class_name1' => '味', 'class_name2' => 'レギュラー']],
                'images' => ['sample-detail.jpg'],
                'tags' => [['id' => 3, 'name' => '人気']],
            ]);

        $agent = $this->createAgent([
            $this->toolCallResponse('get_product_detail', ['product_id' => 12]),
            $this->finalResponse('規格・画像・タグを確認しました。'),
        ]);

        $agent->chat('この商品の詳細は？', ProductToolDefinition::all(), $this->createExecutor($repository));

        $toolMessages = $this->toolMessages(1);
        self::assertCount(1, $toolMessages);
        self::assertStringContainsString('レギュラー', $toolMessages[0]['content']);
        self::assertStringContainsString('sample-detail.jpg', $toolMessages[0]['content']);
        self::assertStringContainsString('人気', $toolMessages[0]['content']);
    }

    // ================================================================
    //  S4 比較（実データ形: 空のコレクションをそのまま渡す）
    // ================================================================

    /**
     * 同一レスポンス内の 2 つの tool_call がそれぞれ正しい商品を返し、
     * 空の classes/stock/tags が推測値で埋められないことを固定する。
     */
    public function testComparisonPreservesEmptyCollectionsInToolResult(): void
    {
        $productA = [
            'id' => 11,
            'name' => 'マイルドブレンド',
            'description_list' => 'まろやかな味わい',
            'url' => 'https://example.test/products/detail/11',
            'classes' => [['class_id' => 201, 'class_name1' => '味']],
            'stock' => [['class_id' => 201, 'code' => 'SKU-11-1', 'stock' => '4', 'stock_unlimited' => false]],
            'categories' => [['id' => 2, 'name' => 'テストカテゴリ']],
            'images' => ['sample-11.jpg'],
            'tags' => [['id' => 3, 'name' => '人気']],
        ];
        $productB = [
            'id' => 12,
            'name' => 'ハードコアブレンド',
            'description_list' => '',
            'url' => 'https://example.test/products/detail/12',
            'classes' => [],
            'stock' => [],
            'categories' => [],
            'images' => [],
            'tags' => [],
        ];

        $repository = $this->createMock(ProductRepository::class);
        $repository->expects(self::exactly(2))
            ->method('getDetail')
            ->willReturnCallback(
                static fn (int $productId): ?array => match ($productId) {
                    11 => $productA,
                    12 => $productB,
                    default => null,
                }
            );

        $agent = $this->createAgent([
            $this->toolCallsResponse([
                ['name' => 'get_product_detail', 'args' => ['product_id' => 11], 'id' => 'call_1'],
                ['name' => 'get_product_detail', 'args' => ['product_id' => 12], 'id' => 'call_2'],
            ]),
            $this->finalResponse('2 商品を比較しました。'),
        ]);

        $result = $agent->chat('この2つを比較して', ProductToolDefinition::all(), $this->createExecutor($repository));

        self::assertSame(['get_product_detail', 'get_product_detail'], $result['tools_used']);
        $toolMessages = $this->toolMessages(1);
        self::assertCount(2, $toolMessages);

        $first = json_decode($toolMessages[0]['content'], true);
        $second = json_decode($toolMessages[1]['content'], true);
        self::assertIsArray($first);
        self::assertIsArray($second);

        // 取り違えが無いこと（1 通目が 11、2 通目が 12）
        self::assertSame(11, $first['id']);
        self::assertSame('マイルドブレンド', $first['name']);
        self::assertSame(12, $second['id']);
        self::assertSame('ハードコアブレンド', $second['name']);

        // 空のコレクションは空のまま（null でも推測文字列でもない）
        self::assertSame([], $second['tags']);
        self::assertSame([], $second['classes']);
        self::assertSame([], $second['stock']);
        self::assertSame(array_keys($productB), array_keys($second));
        self::assertStringContainsString('"tags":[]', $toolMessages[1]['content']);
    }

    // ================================================================
    //  S5 ツール定義の税抜注記がプロバイダへ送られる
    // ================================================================

    public function testToolDefinitionsSentToProviderCarryTaxExcludedNote(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $agent = $this->createAgent([$this->finalResponse('こんにちは')]);

        $agent->chat('こんにちは', ProductToolDefinition::all(), $this->createExecutor($repository));

        $requests = $this->capturedRequests();
        self::assertCount(1, $requests);

        $definitions = [];
        foreach ($requests[0]['tools'] as $tool) {
            $definitions[$tool['function']['name']] = $tool['function']['description'];
        }

        self::assertArrayHasKey('search_products', $definitions);
        self::assertStringContainsString('税抜', $definitions['search_products']);
    }

    // ================================================================
    //  S6 在庫（規格単位）
    // ================================================================

    public function testStockToolResultListsVariants(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $repository->expects(self::once())
            ->method('getStock')
            ->with(12)
            ->willReturn([
                [
                    'class_id' => 11,
                    'code' => 'SKU-RED-M',
                    'stock' => '5',
                    'stock_unlimited' => false,
                ],
                [
                    'class_id' => 12,
                    'code' => 'SKU-BLUE-L',
                    'stock' => null,
                    'stock_unlimited' => true,
                ],
            ]);

        $agent = $this->createAgent([
            $this->toolCallResponse('get_stock', ['product_id' => 12]),
            $this->finalResponse('在庫をご案内します。'),
        ]);

        $agent->chat('在庫はありますか？', ProductToolDefinition::all(), $this->createExecutor($repository));

        $toolMessages = $this->toolMessages(1);
        self::assertCount(1, $toolMessages);
        self::assertStringContainsString('SKU-RED-M', $toolMessages[0]['content']);
        self::assertStringContainsString('stock_unlimited', $toolMessages[0]['content']);
    }

    // ================================================================
    //  S7 履歴の前置（複数ターン文脈）
    // ================================================================

    public function testHistoryIsPrependedBeforeNewMessage(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $agent = $this->createAgent([$this->finalResponse('一番安いのは A です。')]);

        $history = [
            ['role' => 'user', 'content' => '初心者向けの商品は？'],
            ['role' => 'assistant', 'content' => 'A と B がおすすめです'],
        ];

        $agent->chat('その中で一番安いのは？', ProductToolDefinition::all(), $this->createExecutor($repository), $history);

        $messages = $this->capturedRequests()[0]['messages'];
        self::assertCount(4, $messages);
        self::assertSame(
            ['system', 'user', 'assistant', 'user'],
            array_column($messages, 'role'),
            'system → 履歴 → 今回メッセージ の順に並ぶ'
        );
        self::assertSame('初心者向けの商品は？', $messages[1]['content']);
        self::assertSame('A と B がおすすめです', $messages[2]['content']);
        self::assertSame('その中で一番安いのは？', $messages[3]['content']);
    }

    // ================================================================
    //  S8 タグ検索
    // ================================================================

    public function testTagSearchToolIsCalledWithTagId(): void
    {
        $repository = $this->createMock(ProductRepository::class);
        $repository->expects(self::once())
            ->method('searchByTag')
            ->with(3, 20, 0)
            ->willReturn([['id' => 5, 'name' => 'タグ付き商品A', 'price' => '3300']]);

        $agent = $this->createAgent([
            $this->toolCallResponse('search_by_tag', ['tag_id' => 3]),
            $this->finalResponse('タグ付き商品A はいかがですか。'),
        ]);

        $result = $agent->chat('人気のタグの商品は？', ProductToolDefinition::all(), $this->createExecutor($repository));

        self::assertSame(['search_by_tag'], $result['tools_used']);

        $toolNames = array_map(
            static fn (array $tool): string => $tool['function']['name'],
            $this->capturedRequests()[0]['tools']
        );
        self::assertContains('search_by_tag', $toolNames);

        $toolMessages = $this->toolMessages(1);
        self::assertCount(1, $toolMessages);
        self::assertStringContainsString('タグ付き商品A', $toolMessages[0]['content']);
    }

    // ================================================================
    //  異常系: ツール実行失敗でもターンは継続する
    // ================================================================

    public function testToolExecutionFailureKeepsTurnAlive(): void
    {
        $agent = $this->createAgent([
            $this->toolCallResponse('search_products', ['keyword' => '在庫切れ']),
            $this->finalResponse('お探しの商品は見つかりませんでした。'),
        ]);

        $failingExecutor = static function (string $name, array $args): array {
            throw new \RuntimeException('DB connection lost');
        };

        $result = $agent->chat('在庫切れの商品は？', ProductToolDefinition::all(), $failingExecutor);

        self::assertStringContainsString('見つかりませんでした', $result['reply'], '例外が外へ漏れず最終回答が返る');
        self::assertSame(['search_products'], $result['tools_used']);

        $toolMessages = $this->toolMessages(1);
        self::assertCount(1, $toolMessages);
        self::assertStringContainsString('ツール実行中にエラー', $toolMessages[0]['content']);
    }
}
