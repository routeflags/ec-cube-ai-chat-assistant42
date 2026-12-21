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
use Doctrine\DBAL\DriverManager;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Repository\McpOAuthRepository;
use Plugin\AiChatAssistant42\Service\McpOAuthException;
use Plugin\AiChatAssistant42\Service\McpOAuthService;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\McpPkce;

/**
 * 認可コードとトークンのライフサイクルを SQLite 上で検証する。
 *
 * 認可コードの単回使用・PKCE・期限・リフレッシュのローテーションは、
 * Unit で押さえないと事故になる部分。DB はインメモリで閉じる。
 */
class McpOAuthServiceTest extends TestCase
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

    private Connection $connection;
    private McpOAuthService $service;
    private DateTimeImmutable $now;

    private const CLIENT_ID = 'https://chatgpt.com/oauth/client.json';
    private const REDIRECT_URI = 'https://chatgpt.com/connector_platform_oauth_redirect';
    private const RESOURCE = 'https://shop.example.com/mcp';

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $this->connection->executeStatement(self::DDL);

        $this->now = new DateTimeImmutable('2026-09-10 10:00:00');
        $repository = new McpOAuthRepository($this->connection);
        $this->service = new McpOAuthService($repository, fn (): DateTimeImmutable => $this->now);
    }

    private function verifier(): string
    {
        return str_repeat('a', 43);
    }

    private function issueCode(string $scopes = McpOAuthScopes::ORDERS_READ): string
    {
        return $this->service->issueCode(
            self::CLIENT_ID,
            self::REDIRECT_URI,
            $scopes,
            McpPkce::challenge($this->verifier()),
            McpPkce::METHOD,
            self::RESOURCE,
            42
        );
    }

    public function testExchangeIssuesUsableTokens(): void
    {
        $tokens = $this->service->exchangeCode(
            $this->issueCode(),
            $this->verifier(),
            self::CLIENT_ID,
            self::REDIRECT_URI,
            self::RESOURCE
        );

        $this->assertSame('Bearer', $tokens['token_type']);
        $this->assertSame(McpOAuthService::ACCESS_TTL_SECONDS, $tokens['expires_in']);
        $this->assertSame(McpOAuthScopes::ORDERS_READ, $tokens['scope']);

        $auth = $this->service->authenticate($tokens['access_token']);
        $this->assertNotNull($auth);
        $this->assertSame([McpOAuthScopes::ORDERS_READ], $auth['scopes']);
        $this->assertSame(42, $auth['customer_id']);
        // resource は呼び出し側が自店舗の /mcp URL と照合するために必要
        $this->assertSame(self::RESOURCE, $auth['resource']);
    }

    public function testCodeCannotBeReusedAndIssuedTokensAreRevoked(): void
    {
        $code = $this->issueCode();
        $tokens = $this->service->exchangeCode($code, $this->verifier(), self::CLIENT_ID, self::REDIRECT_URI);

        try {
            $this->service->exchangeCode($code, $this->verifier(), self::CLIENT_ID, self::REDIRECT_URI);
            $this->fail('reused code was accepted');
        } catch (McpOAuthException $e) {
            $this->assertSame('invalid_grant', $e->getError());
        }

        $this->assertNull($this->service->authenticate($tokens['access_token']), 'reuse must invalidate issued tokens');
    }

    public function testExpiredCodeIsRejected(): void
    {
        $code = $this->issueCode();
        $this->now = $this->now->modify('+' . (McpOAuthService::CODE_TTL_SECONDS + 1) . ' seconds');

        $this->expectException(McpOAuthException::class);
        $this->service->exchangeCode($code, $this->verifier(), self::CLIENT_ID, self::REDIRECT_URI);
    }

    public function testPkceMismatchIsRejected(): void
    {
        $code = $this->issueCode();

        $this->expectException(McpOAuthException::class);
        $this->service->exchangeCode($code, str_repeat('b', 43), self::CLIENT_ID, self::REDIRECT_URI);
    }

    public function testPlainPkceIsRejectedAtIssueTime(): void
    {
        $this->expectException(McpOAuthException::class);
        $this->expectExceptionMessage('PKCE S256 is required');

        $this->service->issueCode(
            self::CLIENT_ID,
            self::REDIRECT_URI,
            McpOAuthScopes::ORDERS_READ,
            $this->verifier(),
            'plain',
            self::RESOURCE,
            42
        );
    }

    public function testRedirectMismatchIsRejected(): void
    {
        $code = $this->issueCode();

        $this->expectException(McpOAuthException::class);
        $this->service->exchangeCode($code, $this->verifier(), self::CLIENT_ID, 'https://evil.example/callback');
    }

    public function testResourceMismatchIsRejected(): void
    {
        $code = $this->issueCode();

        $this->expectException(McpOAuthException::class);
        $this->service->exchangeCode(
            $code,
            $this->verifier(),
            self::CLIENT_ID,
            self::REDIRECT_URI,
            'https://other-shop.example/mcp'
        );
    }

    public function testUnknownScopeIsRejected(): void
    {
        $this->expectException(McpOAuthException::class);
        $this->expectExceptionMessage('Unknown scope');

        $this->issueCode('orders.admin');
    }

    public function testAccessTokenExpires(): void
    {
        $tokens = $this->service->exchangeCode(
            $this->issueCode(),
            $this->verifier(),
            self::CLIENT_ID,
            self::REDIRECT_URI
        );

        $this->now = $this->now->modify('+' . (McpOAuthService::ACCESS_TTL_SECONDS + 1) . ' seconds');

        $this->assertNull($this->service->authenticate($tokens['access_token']));
    }

    public function testRefreshRotatesTokens(): void
    {
        $tokens = $this->service->exchangeCode(
            $this->issueCode(implode(' ', [McpOAuthScopes::ORDERS_READ, McpOAuthScopes::CATALOG_READ])),
            $this->verifier(),
            self::CLIENT_ID,
            self::REDIRECT_URI
        );

        $rotated = $this->service->refresh($tokens['refresh_token'], self::CLIENT_ID);

        $this->assertNotSame($tokens['access_token'], $rotated['access_token']);
        $this->assertNotSame($tokens['refresh_token'], $rotated['refresh_token']);
        $this->assertSame(
            [McpOAuthScopes::ORDERS_READ, McpOAuthScopes::CATALOG_READ],
            $this->service->authenticate($rotated['access_token'])['scopes']
        );

        // ローテーション後、古いリフレッシュトークンは使えない
        $this->expectException(McpOAuthException::class);
        $this->service->refresh($tokens['refresh_token'], self::CLIENT_ID);
    }

    public function testRevokedTokenIsRejected(): void
    {
        $tokens = $this->service->exchangeCode(
            $this->issueCode(),
            $this->verifier(),
            self::CLIENT_ID,
            self::REDIRECT_URI
        );

        $this->service->revoke($tokens['refresh_token']);

        $this->assertNull($this->service->authenticate($tokens['access_token']));
    }

    public function testPlainHttpRedirectIsRejectedUnlessLoopback(): void
    {
        $this->expectException(McpOAuthException::class);

        $this->service->issueCode(
            self::CLIENT_ID,
            'http://shop.example.com/callback',
            McpOAuthScopes::ORDERS_READ,
            McpPkce::challenge($this->verifier()),
            McpPkce::METHOD,
            self::RESOURCE,
            42
        );
    }

    // ------------------------------------------------------------------
    //  原子性（#38）
    // ------------------------------------------------------------------

    private function serviceWith(McpOAuthRepository $repository): McpOAuthService
    {
        return new McpOAuthService($repository, fn (): DateTimeImmutable => $this->now);
    }

    private function issueCodeOn(McpOAuthService $service, string $scopes = McpOAuthScopes::ORDERS_READ): string
    {
        return $service->issueCode(
            self::CLIENT_ID,
            self::REDIRECT_URI,
            $scopes,
            McpPkce::challenge($this->verifier()),
            McpPkce::METHOD,
            self::RESOURCE,
            42
        );
    }

    /**
     * 同時に同じ認可コードが交換されても、成功するのは片方だけ（条件付き UPDATE の 0 行分岐）。
     */
    public function testConcurrentExchangeOfSameCodeSucceedsOnlyOnce(): void
    {
        $repository = new StaleReadMcpOAuthRepository($this->connection);
        $service = $this->serviceWith($repository);
        $code = $this->issueCodeOn($service);

        // 別のリクエストが「まだ未使用」の行を読んだ時点のスナップショット
        $repository->staleCodeRow = $repository->findCode(hash('sha256', $code));
        $this->assertNotNull($repository->staleCodeRow);
        $this->assertNull($repository->staleCodeRow['code_used_at']);

        // 勝者
        $tokens = $service->exchangeCode($code, $this->verifier(), self::CLIENT_ID, self::REDIRECT_URI);

        // 敗者: 古い行を見て検証は通るが、条件付き UPDATE が 0 行で負ける
        $repository->returnStaleCode = true;
        try {
            $service->exchangeCode($code, $this->verifier(), self::CLIENT_ID, self::REDIRECT_URI);
            $this->fail('concurrent exchange must be rejected');
        } catch (McpOAuthException $e) {
            $this->assertSame('invalid_grant', $e->getError());
            $this->assertSame('Code already used', $e->getMessage());
        }

        // 再利用検知で発行済みトークンも失効する
        $this->assertNull($service->authenticate($tokens['access_token']));
    }

    /**
     * トークン保存に失敗したらコード消費もロールバックされ、同じコードで再試行できる。
     */
    public function testCodeConsumptionIsRolledBackWhenTokenStorageFails(): void
    {
        $repository = new StaleReadMcpOAuthRepository($this->connection);
        $service = $this->serviceWith($repository);
        $code = $this->issueCodeOn($service);

        $repository->failStoreTokens = true;
        try {
            $service->exchangeCode($code, $this->verifier(), self::CLIENT_ID, self::REDIRECT_URI);
            $this->fail('storage failure must propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('storeTokens failed', $e->getMessage());
        }

        $row = $repository->findCode(hash('sha256', $code));
        $this->assertNull($row['code_used_at'], '失敗時はコードを未使用のまま戻す');
        $this->assertSame(0, $this->connection->getTransactionNestingLevel());

        // 再試行できる
        $repository->failStoreTokens = false;
        $tokens = $service->exchangeCode($code, $this->verifier(), self::CLIENT_ID, self::REDIRECT_URI);
        $this->assertNotNull($service->authenticate($tokens['access_token']));
    }

    /**
     * 同時に同じリフレッシュトークンが使われても、回転に成功するのは 1 件だけ。
     */
    public function testConcurrentRefreshRotatesOnlyOnce(): void
    {
        $repository = new StaleReadMcpOAuthRepository($this->connection);
        $service = $this->serviceWith($repository);
        $tokens = $service->exchangeCode(
            $this->issueCodeOn($service),
            $this->verifier(),
            self::CLIENT_ID,
            self::REDIRECT_URI
        );

        $oldRefreshHash = hash('sha256', $tokens['refresh_token']);
        $repository->staleRefreshRow = $repository->findByRefreshHash($oldRefreshHash);
        $this->assertNotNull($repository->staleRefreshRow);

        // 勝者
        $rotated = $service->refresh($tokens['refresh_token'], self::CLIENT_ID);
        $this->assertNotSame($tokens['refresh_token'], $rotated['refresh_token']);

        // 敗者: 古い行を見て検証は通るが、条件付き UPDATE が 0 行で負ける
        $repository->returnStaleRefresh = true;
        try {
            $service->refresh($tokens['refresh_token'], self::CLIENT_ID);
            $this->fail('concurrent refresh must be rejected');
        } catch (McpOAuthException $e) {
            $this->assertSame('invalid_grant', $e->getError());
        }

        // 勝者が発行したトークンは有効なまま
        $auth = $service->authenticate($rotated['access_token']);
        $this->assertNotNull($auth);
        $this->assertSame(42, $auth['customer_id']);
    }
}

/**
 * 並行実行を再現するためのテスト用リポジトリ。
 *
 * 別リクエストが先に読んだ古い行を返すことで「確認と更新の間に割り込まれた」
 * 状態を作る（#38）。
 */
class StaleReadMcpOAuthRepository extends McpOAuthRepository
{
    /** @var array<string, mixed>|null */
    public ?array $staleCodeRow = null;
    public bool $returnStaleCode = false;

    /** @var array<string, mixed>|null */
    public ?array $staleRefreshRow = null;
    public bool $returnStaleRefresh = false;

    public bool $failStoreTokens = false;

    /**
     * @return array<string, mixed>|null
     */
    public function findCode(string $codeHash): ?array
    {
        if ($this->returnStaleCode && $this->staleCodeRow !== null) {
            return $this->staleCodeRow;
        }

        return parent::findCode($codeHash);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByRefreshHash(string $refreshHash): ?array
    {
        if ($this->returnStaleRefresh && $this->staleRefreshRow !== null) {
            return $this->staleRefreshRow;
        }

        return parent::findByRefreshHash($refreshHash);
    }

    public function storeTokens(
        string $codeHash,
        string $accessHash,
        DateTimeImmutable $accessExpiresAt,
        string $refreshHash,
        DateTimeImmutable $refreshExpiresAt,
    ): void {
        if ($this->failStoreTokens) {
            throw new \RuntimeException('storeTokens failed');
        }

        parent::storeTokens($codeHash, $accessHash, $accessExpiresAt, $refreshHash, $refreshExpiresAt);
    }
}
