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
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\McpOAuthClientRepository;
use Plugin\AiChatAssistant42\Service\McpAvailability;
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
  registered_ip_hash VARCHAR(64) NULL,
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

    private function controller(
        ?ConfigRepository $configRepository = null,
        ?McpAvailability $mcpAvailability = null,
    ): McpOAuthRegisterController {
        return new McpOAuthRegisterController(
            new McpOAuthClientRegistrationService(
                new McpOAuthClientRepository($this->connection),
                null,
                $configRepository
            ),
            new RateLimitService($this->cache),
            $mcpAvailability
        );
    }

    /**
     * テスト用の MCP 公開設定（McpHttpControllerTest と同じ組み立て方）。
     */
    private function mcpAvailability(bool $enabled): McpAvailability
    {
        $config = (new Config())->setMcpEnabled($enabled ? 1 : 0);
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return new McpAvailability($repository);
    }

    private function configRepositoryWithDcr(bool $enabled): ConfigRepository
    {
        $config = (new Config())->setMcpOAuthDcrEnabled($enabled ? 1 : 0);
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return $repository;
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

    /**
     * 管理画面で DCR を無効にすると、登録は既存のエラー形式で拒否される（#29）。
     */
    public function testRegistrationIsRejectedWhenDcrIsDisabled(): void
    {
        $response = $this->controller($this->configRepositoryWithDcr(false))->register(
            new Request([], [], [], [], [], ['REMOTE_ADDR' => '203.0.113.10'], (string) json_encode([
                'redirect_uris' => ['https://client.example.com/callback'],
            ]))
        );

        $body = $this->payload($response);
        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('invalid_client_metadata', $body['error']);
        $this->assertNotSame('', $body['error_description']);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(0, $this->clientCount(), '無効時は登録しない');
    }

    public function testRegistrationIsAllowedWhenDcrIsEnabled(): void
    {
        $response = $this->controller($this->configRepositoryWithDcr(true))->register(
            new Request([], [], [], [], [], ['REMOTE_ADDR' => '203.0.113.10'], (string) json_encode([
                'redirect_uris' => ['https://client.example.com/callback'],
            ]))
        );

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(1, $this->clientCount());
    }

    /**
     * 設定行がまだ無い（既存環境）場合は既定の有効として扱う。
     */
    public function testRegistrationIsAllowedWhenConfigRowIsMissing(): void
    {
        $configRepository = $this->createMock(ConfigRepository::class);
        $configRepository->method('get')->willReturn(null);

        $response = $this->controller($configRepository)->register(
            new Request([], [], [], [], [], ['REMOTE_ADDR' => '203.0.113.10'], (string) json_encode([
                'redirect_uris' => ['https://client.example.com/callback'],
            ]))
        );

        $this->assertSame(201, $response->getStatusCode());
    }

    /**
     * 登録元 IP は平文で残さず SHA-256 ハッシュで保存する（#29）。
     */
    public function testRegistrationStoresHashedClientIp(): void
    {
        $response = $this->post(['redirect_uris' => ['https://client.example.com/callback']], '203.0.113.10');
        $this->assertSame(201, $response->getStatusCode());

        $row = $this->connection->fetchAssociative(
            'SELECT registered_ip_hash FROM plg_ai_chat_assistant_mcp_oauth_client'
        );
        $this->assertIsArray($row);
        $this->assertSame(hash('sha256', '203.0.113.10'), $row['registered_ip_hash']);
    }

    /**
     * MCP を停止している店舗ではクライアント登録も 404（入口ごと閉じる）。
     *
     * 停止中は登録も受け付けないことを、行が増えないことで確かめる。
     */
    public function testRegistrationIs404WhenMcpIsDisabled(): void
    {
        $response = $this->controller(null, $this->mcpAvailability(false))->register(
            new Request([], [], [], [], [], ['REMOTE_ADDR' => '203.0.113.10'], (string) json_encode([
                'redirect_uris' => ['https://client.example.com/callback'],
            ]))
        );

        $body = $this->payload($response);
        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame('mcp_disabled', $body['error']);
        $this->assertNotSame('', $body['error_description']);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(0, $this->clientCount(), '停止中は登録しない');
    }

    private function clientCount(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM plg_ai_chat_assistant_mcp_oauth_client'
        );
    }
}
