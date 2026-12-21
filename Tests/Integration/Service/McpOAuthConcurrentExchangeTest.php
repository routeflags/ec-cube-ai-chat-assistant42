<?php

declare(strict_types=1);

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

namespace Plugin\AiChatAssistant42\Tests\Integration\Service;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Repository\McpOAuthRepository;
use Plugin\AiChatAssistant42\Service\McpOAuthException;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\McpOAuthService;
use Plugin\AiChatAssistant42\Service\McpPkce;

/**
 * 2 つの DB 接続で「同じ認可コードの同時交換」を再現する（#38）。
 *
 * 両方のリクエストが「未使用」の行を読んだ後、条件付き UPDATE
 * （`code_used_at IS NULL`）で消費できるのは片方だけであることを、
 * 実際の SQLite ファイル上の 2 接続で確かめる。
 */
class McpOAuthConcurrentExchangeTest extends TestCase
{
    private const DDL = <<<'SQL'
CREATE TABLE plg_ai_chat_assistant_mcp_oauth (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  code_hash VARCHAR(64) NULL,
  code_expires_at VARCHAR(19) NULL,
  code_used_at VARCHAR(19) NULL,
  access_hash VARCHAR(64) NULL,
  access_expires_at VARCHAR(19) NULL,
  refresh_hash VARCHAR(64) NULL,
  refresh_expires_at VARCHAR(19) NULL,
  client_id VARCHAR(255) NOT NULL,
  redirect_uri VARCHAR(255) NOT NULL,
  code_challenge VARCHAR(128) NULL,
  code_challenge_method VARCHAR(8) NULL,
  scopes VARCHAR(255) NOT NULL,
  customer_id INTEGER NULL,
  resource VARCHAR(255) NOT NULL,
  revoked_at VARCHAR(19) NULL,
  created_at VARCHAR(19) NOT NULL
)
SQL;

    private const CLIENT_ID = 'https://chatgpt.com/oauth/client.json';
    private const REDIRECT_URI = 'https://chatgpt.com/connector_platform_oauth_redirect';
    private const RESOURCE = 'https://shop.example.com/mcp';

    private string $dbPath;

    /** @var array<int, Connection> */
    private array $connections = [];

    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->dbPath = sys_get_temp_dir() . '/ai_chat_mcp_oauth_' . uniqid('', true) . '.sqlite';
        $this->now = new DateTimeImmutable('2026-09-10 10:00:00');

        $setup = $this->openConnection();
        $setup->executeStatement(self::DDL);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $connection) {
            try {
                $connection->close();
            } catch (\Throwable) {
            }
        }
        $this->connections = [];
        @unlink($this->dbPath);
        parent::tearDown();
    }

    private function openConnection(): Connection
    {
        $connection = DriverManager::getConnection(['url' => 'sqlite:///' . $this->dbPath]);
        $this->connections[] = $connection;

        return $connection;
    }

    private function verifier(): string
    {
        return str_repeat('a', 43);
    }

    public function testOnlyOneOfTwoConnectionsCanConsumeTheSameCode(): void
    {
        // 2 つのリクエスト（別々の DB 接続・別々のサービスインスタンス）
        $connectionA = $this->openConnection();
        $connectionB = $this->openConnection();
        $serviceA = new McpOAuthService(new McpOAuthRepository($connectionA), fn () => $this->now);

        $code = $serviceA->issueCode(
            self::CLIENT_ID,
            self::REDIRECT_URI,
            McpOAuthScopes::ORDERS_READ,
            McpPkce::challenge($this->verifier()),
            McpPkce::METHOD,
            self::RESOURCE,
            42
        );

        // B は「まだ未使用」の行を読んで検証を済ませたところ（同時実行を再現）
        $staleRepository = new StaleCodeRepository($connectionB);
        $staleRepository->staleRow = $staleRepository->findCode(hash('sha256', $code));
        self::assertNotNull($staleRepository->staleRow);
        $serviceB = new McpOAuthService($staleRepository, fn () => $this->now);

        // A が先に交換してコミットする
        $tokens = $serviceA->exchangeCode($code, $this->verifier(), self::CLIENT_ID, self::REDIRECT_URI);
        self::assertNotNull($serviceA->authenticate($tokens['access_token']));

        // B の条件付き UPDATE は 0 行で負ける（成功は 1 件だけ）
        try {
            $serviceB->exchangeCode($code, $this->verifier(), self::CLIENT_ID, self::REDIRECT_URI);
            self::fail('the second exchange must not succeed');
        } catch (McpOAuthException $e) {
            self::assertSame('invalid_grant', $e->getError());
        }

        // 再利用検知により、先に発行されたトークンも失効している
        self::assertNull($serviceA->authenticate($tokens['access_token']));
    }
}

/**
 * 別リクエストが先に読んだ行を返し続けるリポジトリ（同時実行の再現用）。
 */
class StaleCodeRepository extends McpOAuthRepository
{
    /** @var array<string, mixed>|null */
    public ?array $staleRow = null;

    /**
     * @return array<string, mixed>|null
     */
    public function findCode(string $codeHash): ?array
    {
        if ($this->staleRow !== null) {
            return $this->staleRow;
        }

        return parent::findCode($codeHash);
    }
}
