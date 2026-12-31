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
use Plugin\AiChatAssistant42\Service\AiAgent\AnthropicAgent;

/**
 * AnthropicAgent のリクエスト形式テスト。
 *
 * Claude 5.5/5.6 系（Issue #43）でも既存のペイロードで通ること、
 * temperature を送らないこと、anthopic-version を固定していることを固定する。
 */
class AnthropicAgentTest extends TestCase
{
    /**
     * @param array<int, array{role: string, content: string|array}> $messages
     * @param array<int, array<string, mixed>>                        $tools
     * @return array<string, mixed>
     */
    private function invokeBuildPayload(AnthropicAgent $agent, array $messages, array $tools): array
    {
        $ref = new \ReflectionMethod($agent, 'buildRequestPayload');
        $ref->setAccessible(true);

        return $ref->invoke($agent, $messages, $tools);
    }

    public function testDefaultModelIsCurrentGeneration(): void
    {
        $agent = new AnthropicAgent('test-key');
        $payload = $this->invokeBuildPayload(
            $agent,
            [['role' => 'user', 'content' => 'hi']],
            []
        );

        self::assertSame('claude-sonnet-5-6', $payload['model']);
    }

    public function testBuildRequestPayloadOmitsTemperatureAndSendsTools(): void
    {
        $agent = new AnthropicAgent('test-key', 'claude-sonnet-5-6', 2048, 'システム', 'https://api.anthropic.com/v1');
        $tools = [[
            'name' => 'search_products',
            'description' => '検索',
            'input_schema' => ['type' => 'object', 'properties' => new \stdClass()],
        ]];

        $payload = $this->invokeBuildPayload(
            $agent,
            [['role' => 'user', 'content' => 'hi']],
            $tools
        );

        self::assertSame('claude-sonnet-5-6', $payload['model']);
        self::assertSame(2048, $payload['max_tokens']);
        self::assertSame('システム', $payload['system']);
        self::assertSame($tools, $payload['tools']);
        self::assertArrayNotHasKey('temperature', $payload, '新しめの Claude モデルは temperature を拒否する');
        self::assertArrayNotHasKey('max_completion_tokens', $payload);
    }

    public function testChatSendsAnthropicVersionHeaderAndNoTemperature(): void
    {
        $firstParts = [
            ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'search_products', 'input' => ['keyword' => 'a']],
        ];
        $first = new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'content' => $firstParts,
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ]));
        $second = new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 12, 'output_tokens' => 3],
        ]));

        $history = [];
        $stack = HandlerStack::create(new MockHandler([$first, $second]));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack, 'base_uri' => 'https://api.anthropic.com/v1']);

        $agent = new AnthropicAgent('test-key', 'claude-opus-5-6');
        $prop = new \ReflectionProperty($agent, 'httpClient');
        $prop->setAccessible(true);
        $prop->setValue($agent, $client);

        $tools = [[
            'name' => 'search_products',
            'description' => '検索',
            'inputSchema' => ['type' => 'object', 'properties' => ['keyword' => ['type' => 'string']]],
        ]];

        $result = $agent->chat('探す', $tools, static fn (string $name, array $args): array => [['id' => 1]]);

        self::assertSame('ok', $result['reply']);
        self::assertSame(['search_products'], $result['tools_used']);
        self::assertCount(2, $history);

        $request = $history[0]['request'];
        self::assertSame('2023-06-01', $request->getHeaderLine('anthropic-version'));
        $body = json_decode((string) $request->getBody(), true);
        self::assertSame('claude-opus-5-6', $body['model']);
        self::assertArrayNotHasKey('temperature', $body);
        self::assertArrayHasKey('max_tokens', $body);
        self::assertArrayHasKey('tools', $body);
    }
}
