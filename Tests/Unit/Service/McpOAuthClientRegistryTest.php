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

use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Repository\McpOAuthClientRepository;
use Plugin\AiChatAssistant42\Service\McpAuthorizeValidator;
use Plugin\AiChatAssistant42\Service\McpClientMetadataFetcherInterface;
use Plugin\AiChatAssistant42\Service\McpOAuthClientRegistry;
use Plugin\AiChatAssistant42\Service\McpOAuthException;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\McpPkce;

/**
 * クライアントの正本の優先順位（コード内既定 → DCR → CIMD）を 1 箇所に固定する。
 *
 * 優先順位が逆になると、登録済みの値を CIMD が上書きできてしまう（またはその逆）。
 * ここでは「どの層が勝つか」と「どの層にもないときに拒否されるか」だけを見る。
 */
class McpOAuthClientRegistryTest extends TestCase
{
    private const CLIENT_ID = 'https://chatgpt.com/oauth/client.json';
    private const DCR_CLIENT_ID = 'mcp_0123456789abcdef0123456789abcdef';
    private const CIMD_CLIENT_ID = 'https://cimd.example.com/client.json';

    /**
     * @param array<int, string> $redirectUris
     */
    private function repositoryWith(string $clientId, array $redirectUris, ?string $name = null): McpOAuthClientRepository
    {
        $repository = $this->createMock(McpOAuthClientRepository::class);
        $repository->method('find')->willReturnCallback(
            static fn (string $requested): ?array => $requested === $clientId
                ? ['client_name' => $name, 'redirect_uris' => array_values($redirectUris)]
                : null
        );

        return $repository;
    }

    /**
     * @param array{name: string, redirect_uris: array<int, string>}|null $result
     */
    private function fetcherReturning(?array $result): McpClientMetadataFetcherInterface
    {
        return new class ($result) implements McpClientMetadataFetcherInterface {
            public int $calls = 0;

            /**
             * @param array{name: string, redirect_uris: array<int, string>}|null $result
             */
            public function __construct(private ?array $result)
            {
            }

            public function fetch(string $clientId): ?array
            {
                $this->calls++;

                return $this->result;
            }
        };
    }

    public function testCodeDefaultWinsOverRegistrationAndCimd(): void
    {
        $registry = new McpOAuthClientRegistry(
            null,
            $this->repositoryWith(self::CLIENT_ID, ['https://db.example.com/callback'], 'DB Client'),
            $this->fetcherReturning(['name' => 'CIMD Client', 'redirect_uris' => ['https://cimd.example.com/cb']]),
        );

        $client = $registry->find(self::CLIENT_ID);

        $this->assertSame('ChatGPT', $client['name']);
        $this->assertSame(['https://chatgpt.com/connector_platform_oauth_redirect'], $client['redirect_uris']);
    }

    public function testRegistrationWinsOverCimd(): void
    {
        $registry = new McpOAuthClientRegistry(
            null,
            $this->repositoryWith(self::CIMD_CLIENT_ID, ['https://db.example.com/callback']),
            $this->fetcherReturning(['name' => 'CIMD Client', 'redirect_uris' => ['https://cimd.example.com/cb']]),
        );

        $client = $registry->find(self::CIMD_CLIENT_ID);

        $this->assertSame('OAuth クライアント', $client['name']);
        $this->assertSame(['https://db.example.com/callback'], $client['redirect_uris']);
    }

    public function testRegistrationUsesStoredClientName(): void
    {
        $registry = new McpOAuthClientRegistry(
            null,
            $this->repositoryWith(self::DCR_CLIENT_ID, ['https://db.example.com/callback'], 'Claude')
        );

        $this->assertSame('Claude', $registry->find(self::DCR_CLIENT_ID)['name']);
    }

    public function testCimdIsUsedWhenNeitherDefaultNorRegistrationMatches(): void
    {
        $fetcher = $this->fetcherReturning([
            'name' => 'CIMD Client',
            'redirect_uris' => ['https://cimd.example.com/cb'],
        ]);
        $registry = new McpOAuthClientRegistry(null, $this->repositoryWith(self::DCR_CLIENT_ID, []), $fetcher);

        $client = $registry->find(self::CIMD_CLIENT_ID);

        $this->assertSame('CIMD Client', $client['name']);
        $this->assertSame(['https://cimd.example.com/cb'], $client['redirect_uris']);
        $this->assertSame(1, $fetcher->calls);
    }

    // ------------------------------------------------------------------
    //  CIMD の無効化設定（#34）
    // ------------------------------------------------------------------

    private function configRepositoryWithCimd(bool $enabled): \Plugin\AiChatAssistant42\Repository\ConfigRepository
    {
        $config = (new \Plugin\AiChatAssistant42\Entity\Config())->setMcpOAuthCimdEnabled($enabled ? 1 : 0);
        $repository = $this->createMock(\Plugin\AiChatAssistant42\Repository\ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return $repository;
    }

    public function testCimdIsSkippedWhenDisabledInConfig(): void
    {
        $fetcher = $this->fetcherReturning([
            'name' => 'CIMD Client',
            'redirect_uris' => ['https://cimd.example.com/cb'],
        ]);
        $registry = new McpOAuthClientRegistry(null, null, $fetcher, $this->configRepositoryWithCimd(false));

        $this->assertNull($registry->find(self::CIMD_CLIENT_ID), 'CIMD が無効なら未登録扱い');
        $this->assertSame(0, $fetcher->calls, 'CIMD の取得自体を呼ばない');
    }

    public function testCimdIsUsedWhenEnabledInConfig(): void
    {
        $fetcher = $this->fetcherReturning([
            'name' => 'CIMD Client',
            'redirect_uris' => ['https://cimd.example.com/cb'],
        ]);
        $registry = new McpOAuthClientRegistry(null, null, $fetcher, $this->configRepositoryWithCimd(true));

        $this->assertSame('CIMD Client', $registry->find(self::CIMD_CLIENT_ID)['name']);
        $this->assertSame(1, $fetcher->calls);
    }

    public function testDefaultClientStillWorksWhenCimdIsDisabled(): void
    {
        $fetcher = $this->fetcherReturning(null);
        $registry = new McpOAuthClientRegistry(null, null, $fetcher, $this->configRepositoryWithCimd(false));

        $client = $registry->find(self::CLIENT_ID);
        $this->assertSame('ChatGPT', $client['name']);
        $this->assertTrue(
            $registry->isRedirectUriRegistered(self::CLIENT_ID, 'https://chatgpt.com/connector_platform_oauth_redirect')
        );
        $this->assertSame(0, $fetcher->calls);
    }

    public function testDcrClientStillWorksWhenCimdIsDisabled(): void
    {
        $fetcher = $this->fetcherReturning(null);
        $registry = new McpOAuthClientRegistry(
            null,
            $this->repositoryWith(self::DCR_CLIENT_ID, ['https://db.example.com/callback'], 'Claude'),
            $fetcher,
            $this->configRepositoryWithCimd(false)
        );

        $this->assertSame('Claude', $registry->find(self::DCR_CLIENT_ID)['name']);
        $this->assertSame(0, $fetcher->calls);
    }

    public function testUnknownClientIdIsRejectedByEveryLayer(): void
    {
        $registry = new McpOAuthClientRegistry(
            null,
            $this->repositoryWith(self::DCR_CLIENT_ID, []),
            $this->fetcherReturning(null)
        );

        $this->assertNull($registry->find('mcp_unknown'));
        $this->assertNull($registry->find(''));
    }

    public function testResolvedClientIsMemoizedWithinTheInstance(): void
    {
        $fetcher = $this->fetcherReturning([
            'name' => 'CIMD Client',
            'redirect_uris' => ['https://cimd.example.com/cb'],
        ]);
        $registry = new McpOAuthClientRegistry(null, null, $fetcher);

        $registry->find(self::CIMD_CLIENT_ID);
        $registry->isRedirectUriRegistered(self::CIMD_CLIENT_ID, 'https://cimd.example.com/cb');

        // /authorize は同じ client_id を 2 回引く。取得は 1 回だけ。
        $this->assertSame(1, $fetcher->calls);
    }

    public function testRegisteredRedirectUriRequiresExactMatch(): void
    {
        $registry = new McpOAuthClientRegistry(
            null,
            $this->repositoryWith(self::DCR_CLIENT_ID, ['https://db.example.com/callback'])
        );

        $this->assertTrue($registry->isRedirectUriRegistered(
            self::DCR_CLIENT_ID,
            'https://db.example.com/callback'
        ));
        $this->assertFalse($registry->isRedirectUriRegistered(
            self::DCR_CLIENT_ID,
            'https://db.example.com/callback/extra'
        ));
        $this->assertFalse($registry->isRedirectUriRegistered(
            self::DCR_CLIENT_ID,
            'https://db.example.com'
        ));
    }

    public function testAuthorizeValidatorStillRejectsUnknownClientId(): void
    {
        $registry = new McpOAuthClientRegistry(
            null,
            $this->repositoryWith(self::DCR_CLIENT_ID, []),
            $this->fetcherReturning(null)
        );
        $validator = new McpAuthorizeValidator($registry);

        try {
            $validator->validate([
                'client_id' => 'mcp_unknown',
                'redirect_uri' => 'https://db.example.com/callback',
                'response_type' => 'code',
                'code_challenge' => McpPkce::challenge(str_repeat('a', 43)),
                'code_challenge_method' => McpPkce::METHOD,
                'scope' => McpOAuthScopes::ORDERS_READ,
            ], 'https://shop.example.com/mcp');
            $this->fail('McpOAuthException が投げられませんでした');
        } catch (McpOAuthException $e) {
            $this->assertSame('invalid_request', $e->getError());
            $this->assertFalse($e->isRedirectable());
        }
    }

    // ------------------------------------------------------------------
    //  同意画面の「未確認」表示と登録元情報（#29）
    // ------------------------------------------------------------------

    public function testOnlyTheBuiltInClientsCountAsVerified(): void
    {
        $registry = new McpOAuthClientRegistry(
            null,
            $this->repositoryWith(self::DCR_CLIENT_ID, ['https://db.example.com/callback'], 'Claude'),
            $this->fetcherReturning([
                'name' => 'CIMD Client',
                'redirect_uris' => ['https://cimd.example.com/cb'],
            ])
        );

        $this->assertTrue($registry->isBuiltIn(self::CLIENT_ID), '組み込み既定クライアントは確認済み');
        $this->assertFalse($registry->isBuiltIn(self::DCR_CLIENT_ID), 'DCR 登録は自称名なので未確認');
        $this->assertFalse($registry->isBuiltIn(self::CIMD_CLIENT_ID), 'CIMD も自称名なので未確認');
        $this->assertFalse($registry->isBuiltIn('mcp_unknown'));
    }

    public function testRegisteredClientCarriesRegistrationInfoForTheConsentScreen(): void
    {
        $hash = str_repeat('a', 64);
        $repository = $this->createMock(McpOAuthClientRepository::class);
        $repository->method('find')->willReturn([
            'client_name' => 'Claude',
            'redirect_uris' => ['https://db.example.com/callback'],
            'registered_at' => '2026-12-22 10:00:00',
            'registered_ip_hash' => $hash,
        ]);
        $registry = new McpOAuthClientRegistry(null, $repository);

        $client = $registry->find(self::DCR_CLIENT_ID);
        $this->assertIsArray($client);
        $this->assertSame('2026-12-22 10:00:00', $client['registered_at']);
        $this->assertSame($hash, $client['registered_ip_hash']);
    }
}
