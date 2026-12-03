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

namespace Plugin\AiChatAssistant42\Tests\Unit\Controller;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Controller\McpOAuthRegisterController;
use Plugin\AiChatAssistant42\Repository\McpOAuthClientRepository;
use Plugin\AiChatAssistant42\Service\McpOAuthClientRegistrationService;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * POST /register の HTTP 接着（ステータス・エラー形式・レート制限）。
 *
 * 入力検証の中身は McpOAuthClientRegistrationServiceTest が見る。ここは
 * RFC 7591 の応答（201）と、RFC 7591 3.2.2 のエラー形式・429 の形を固定する。
 */
class McpOAuthRegisterControllerTest extends TestCase
{
    private const DDL = <<<'SQL'
CREATE TABLE plg_ai_chat_assistant_mcp_oauth_client (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  client_id VARCHAR(255) NOT NULL,
  redirect_uris TEXT NOT NULL,
  client_name VARCHAR(255) NULL,
  created_at VARCHAR(19) NOT NULL,
  UNIQUE (client_id)
)
SQL;

    private Connection $connection;
    private ArrayAdapter $cache;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $this->connection->executeStatement(self::DDL);
        $this->cache = new ArrayAdapter();
    }

    private function controller(): McpOAuthRegisterController
    {
        return new McpOAuthRegisterController(
            new McpOAuthClientRegistrationService(new McpOAuthClientRepository($this->connection)),
            new RateLimitService($this->cache)
        );
    }

    /**
     * @param array<string, mixed>|string $body
     */
    private function post(array|string $body, string $ip = '203.0.113.10'): JsonResponse
    {
        $content = is_string($body) ? $body : (string) json_encode($body);

        return $this->controller()->register(new Request([], [], [], [], [], ['REMOTE_ADDR' => $ip], $content));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(JsonResponse $response): array
    {
        return json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testRegistrationReturns201WithPublicClientMetadata(): void
    {
        $response = $this->post(['redirect_uris' => ['https://client.example.com/callback']]);
        $body = $this->payload($response);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertStringStartsWith('mcp_', $body['client_id']);
        $this->assertIsInt($body['client_id_issued_at']);
        $this->assertSame(['https://client.example.com/callback'], $body['redirect_uris']);
        $this->assertSame('none', $body['token_endpoint_auth_method']);
        $this->assertSame(['authorization_code', 'refresh_token'], $body['grant_types']);
        $this->assertSame(['code'], $body['response_types']);
        $this->assertArrayNotHasKey('client_secret', $body);
        // Symfony は private を補う（'no-store, private'）。禁止指示が入っていることを見る。
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function testInvalidJsonBodyIsAnInvalidClientMetadataError(): void
    {
        $response = $this->post('not json');
        $body = $this->payload($response);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('invalid_client_metadata', $body['error']);
        $this->assertNotSame('', $body['error_description']);
    }

    public function testInvalidRedirectUriIsReportedWithTheRfc7591Error(): void
    {
        $response = $this->post(['redirect_uris' => ['http://client.example.com/callback']]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('invalid_redirect_uri', $this->payload($response)['error']);
        $this->assertSame(0, $this->clientCount());
    }

    public function testConfidentialClientIsReportedWithTheRfc7591Error(): void
    {
        $response = $this->post([
            'redirect_uris' => ['https://client.example.com/callback'],
            'token_endpoint_auth_method' => 'client_secret_post',
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('invalid_client_metadata', $this->payload($response)['error']);
        $this->assertSame(0, $this->clientCount());
    }

    public function testRateLimitReturns429WithRetryAfter(): void
    {
        // register は 10/hour/IP。11 回目で 429。
        for ($i = 0; $i < RateLimitService::LIMITS['register']; $i++) {
            $this->assertSame(201, $this->post(
                ['redirect_uris' => ['https://client.example.com/callback/' . $i]]
            )->getStatusCode());
        }

        $response = $this->post(['redirect_uris' => ['https://client.example.com/callback/last']]);

        $this->assertSame(429, $response->getStatusCode());
        $this->assertSame('temporarily_unavailable', $this->payload($response)['error']);
        $this->assertSame('3600', $response->headers->get('Retry-After'));
    }

    public function testRateLimitDoesNotAffectOtherIps(): void
    {
        for ($i = 0; $i < RateLimitService::LIMITS['register']; $i++) {
            $this->post(['redirect_uris' => ['https://client.example.com/callback/' . $i]]);
        }

        $this->assertSame(429, $this->post(
            ['redirect_uris' => ['https://client.example.com/callback']],
            '203.0.113.10'
        )->getStatusCode());

        $this->assertSame(201, $this->post(
            ['redirect_uris' => ['https://client.example.com/callback']],
            '198.51.100.20'
        )->getStatusCode());
    }

    private function clientCount(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM plg_ai_chat_assistant_mcp_oauth_client'
        );
    }
}
