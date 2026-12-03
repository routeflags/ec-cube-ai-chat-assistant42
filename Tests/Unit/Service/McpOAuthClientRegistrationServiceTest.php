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
use Plugin\AiChatAssistant42\Repository\McpOAuthClientRepository;
use Plugin\AiChatAssistant42\Service\McpOAuthClientRegistrationService;
use Plugin\AiChatAssistant42\Service\McpOAuthClientRegistry;
use Plugin\AiChatAssistant42\Service\McpOAuthRegistrationException;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;

/**
 * 動的クライアント登録（RFC 7591）の入力検証と応答を SQLite 上で固定する。
 *
 * 「どの URI を登録できるか」は /authorize の redirect_uri 検証の前提になるため、
 * http（ループバック以外） ・ fragment 付き・相対 URI を黙って受け入れないことを確かめる。
 */
class McpOAuthClientRegistrationServiceTest extends TestCase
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
    private McpOAuthClientRegistrationService $service;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['url' => 'sqlite:///:memory:']);
        $this->connection->executeStatement(self::DDL);

        $this->now = new DateTimeImmutable('2026-09-11 10:00:00');
        $this->service = new McpOAuthClientRegistrationService(
            new McpOAuthClientRepository($this->connection),
            fn (): DateTimeImmutable => $this->now
        );
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function metadata(array $overrides = []): array
    {
        return $overrides + [
            'redirect_uris' => ['https://client.example.com/callback'],
        ];
    }

    private function assertRejected(string $expectedError, array $metadata): McpOAuthRegistrationException
    {
        try {
            $this->service->register($metadata);
            $this->fail('McpOAuthRegistrationException が投げられませんでした');
        } catch (McpOAuthRegistrationException $e) {
            $this->assertSame($expectedError, $e->getError());

            return $e;
        }
    }

    public function testRegistersPublicClientAndReturnsRfc7591Response(): void
    {
        $response = $this->service->register($this->metadata([
            'client_name' => 'Example OAuth Client',
        ]));

        $this->assertMatchesRegularExpression('/^mcp_[0-9a-f]{32}$/', $response['client_id']);
        $this->assertSame($this->now->getTimestamp(), $response['client_id_issued_at']);
        $this->assertSame(['https://client.example.com/callback'], $response['redirect_uris']);
        $this->assertSame('none', $response['token_endpoint_auth_method']);
        $this->assertSame(['authorization_code', 'refresh_token'], $response['grant_types']);
        $this->assertSame(['code'], $response['response_types']);
        $this->assertSame(implode(' ', McpOAuthScopes::ALL), $response['scope']);
        $this->assertSame('Example OAuth Client', $response['client_name']);
        // 公開クライアントのみ。秘密情報は発行しない。
        $this->assertArrayNotHasKey('client_secret', $response);

        $row = $this->connection->fetchAssociative(
            'SELECT * FROM plg_ai_chat_assistant_mcp_oauth_client WHERE client_id = ?',
            [$response['client_id']]
        );
        $this->assertIsArray($row);
        $this->assertSame('["https://client.example.com/callback"]', $row['redirect_uris']);
        $this->assertSame('Example OAuth Client', $row['client_name']);
        $this->assertSame('2026-09-11 10:00:00', $row['created_at']);
    }

    public function testAcceptsHttpsAndLoopbackHttpRedirectUris(): void
    {
        $uris = [
            'https://client.example.com/callback',
            'http://localhost:8080/callback',
            'http://127.0.0.1/callback',
        ];

        $response = $this->service->register($this->metadata(['redirect_uris' => $uris]));

        $this->assertSame($uris, $response['redirect_uris']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public function provideInvalidRedirectUris(): array
    {
        return [
            'plain http' => [['http://client.example.com/callback']],
            'fragment' => [['https://client.example.com/callback#fragment']],
            'relative' => [['/callback']],
            'no host' => [['https:///callback']],
            'other scheme' => [['ftp://client.example.com/callback']],
            'userinfo' => [['https://user:pass@client.example.com/callback']],
            'empty string' => [['']],
            'not a string' => [[42]],
            'empty list' => [[]],
            'string instead of list' => ['https://client.example.com/callback'],
            'nested array' => [[['https://client.example.com/callback']]],
        ];
    }

    /**
     * @dataProvider provideInvalidRedirectUris
     */
    public function testRejectsInvalidRedirectUris(mixed $redirectUris): void
    {
        $e = $this->assertRejected(
            McpOAuthRegistrationException::INVALID_REDIRECT_URI,
            $this->metadata(['redirect_uris' => $redirectUris])
        );

        $this->assertNotSame('', $e->getErrorDescription());
        $this->assertSame(0, $this->clientCount());
    }

    public function testRejectsMissingRedirectUris(): void
    {
        $this->assertRejected(
            McpOAuthRegistrationException::INVALID_REDIRECT_URI,
            ['client_name' => 'No redirect uri']
        );
    }

    public function testRejectsTooManyRedirectUris(): void
    {
        $uris = [];
        for ($i = 0; $i <= McpOAuthClientRegistrationService::MAX_REDIRECT_URIS; $i++) {
            $uris[] = 'https://client.example.com/callback/' . $i;
        }

        $this->assertRejected(
            McpOAuthRegistrationException::INVALID_REDIRECT_URI,
            $this->metadata(['redirect_uris' => $uris])
        );
    }

    public function testRejectsRedirectUriThatIsTooLong(): void
    {
        $long = 'https://client.example.com/' . str_repeat('a', McpOAuthClientRegistrationService::MAX_REDIRECT_URI_LENGTH);

        $this->assertRejected(
            McpOAuthRegistrationException::INVALID_REDIRECT_URI,
            $this->metadata(['redirect_uris' => [$long]])
        );
    }

    public function testRejectsConfidentialClient(): void
    {
        $this->assertRejected(
            McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
            $this->metadata(['token_endpoint_auth_method' => 'client_secret_basic'])
        );
        $this->assertSame(0, $this->clientCount());
    }

    public function testAcceptsExplicitNoneAuthMethod(): void
    {
        $response = $this->service->register($this->metadata(['token_endpoint_auth_method' => 'none']));

        $this->assertSame('none', $response['token_endpoint_auth_method']);
    }

    public function testRejectsUnsupportedResponseTypes(): void
    {
        $this->assertRejected(
            McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
            $this->metadata(['response_types' => ['token']])
        );
    }

    public function testRejectsUnsupportedGrantTypes(): void
    {
        $this->assertRejected(
            McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
            $this->metadata(['grant_types' => ['authorization_code', 'client_credentials']])
        );
    }

    public function testAcceptsFixedValuesInAnyOrderAndReturnsCanonicalOrder(): void
    {
        $response = $this->service->register($this->metadata([
            'grant_types' => ['refresh_token', 'authorization_code'],
            'response_types' => ['code'],
        ]));

        $this->assertSame(['authorization_code', 'refresh_token'], $response['grant_types']);
        $this->assertSame(['code'], $response['response_types']);
    }

    public function testScopeDefaultsToAllSupportedScopes(): void
    {
        $response = $this->service->register($this->metadata());

        $this->assertSame(implode(' ', McpOAuthScopes::ALL), $response['scope']);
    }

    public function testScopeIsNarrowedToRequestedKnownScopes(): void
    {
        $response = $this->service->register($this->metadata([
            'scope' => McpOAuthScopes::ORDERS_READ . ' ' . McpOAuthScopes::CATALOG_READ,
        ]));

        $this->assertSame(
            McpOAuthScopes::ORDERS_READ . ' ' . McpOAuthScopes::CATALOG_READ,
            $response['scope']
        );
    }

    public function testUnknownScopeIsRejected(): void
    {
        $this->assertRejected(
            McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
            $this->metadata(['scope' => 'orders.read unknown.scope'])
        );
    }

    public function testBlankScopeFallsBackToDefault(): void
    {
        $response = $this->service->register($this->metadata(['scope' => '']));

        $this->assertSame(implode(' ', McpOAuthScopes::ALL), $response['scope']);
    }

    public function testRejectsClientNameThatIsNotAString(): void
    {
        $this->assertRejected(
            McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
            $this->metadata(['client_name' => ['Example']])
        );
    }

    public function testRejectsTooLongClientName(): void
    {
        $this->assertRejected(
            McpOAuthRegistrationException::INVALID_CLIENT_METADATA,
            $this->metadata(['client_name' => str_repeat('a', 101)])
        );
    }

    public function testEachRegistrationGetsADistinctClientId(): void
    {
        $first = $this->service->register($this->metadata());
        $second = $this->service->register($this->metadata());

        $this->assertNotSame($first['client_id'], $second['client_id']);
        $this->assertSame(2, $this->clientCount());
    }

    public function testRegisteredClientIsResolvableThroughRegistry(): void
    {
        $repository = new McpOAuthClientRepository($this->connection);
        $registry = new McpOAuthClientRegistry(null, $repository);

        $this->assertNull($registry->find('mcp_unknown'));

        $clientId = $this->service->register($this->metadata([
            'client_name' => 'Registered Client',
        ]))['client_id'];

        $client = $registry->find($clientId);
        $this->assertSame('Registered Client', $client['name']);
        $this->assertSame(['https://client.example.com/callback'], $client['redirect_uris']);

        $this->assertTrue($registry->isRedirectUriRegistered($clientId, 'https://client.example.com/callback'));
        $this->assertFalse($registry->isRedirectUriRegistered($clientId, 'https://client.example.com/callback/evil'));
    }

    private function clientCount(): int
    {
        return (int) $this->connection->fetchOne(
            'SELECT COUNT(*) FROM plg_ai_chat_assistant_mcp_oauth_client'
        );
    }
}
