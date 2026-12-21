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
use Plugin\AiChatAssistant42\Service\McpAccessPolicy;
use Plugin\AiChatAssistant42\Service\McpAuthenticationResult;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\McpOAuthService;

/**
 * MCP 公開ポリシーの検証。
 *
 * トークン未設定時は従来動作（無認証・全オリジン許可）のままであることを含めて確認する。
 * OAuth のアクセストークン部分は、resource の照合と scope の適用をここで固定する
 * （DB を伴うトークン検証は McpOAuthServiceTest / McpHttpControllerTest 側）。
 */
class McpAccessPolicyTest extends TestCase
{
    private const MCP_URL = 'https://shop.example.com/mcp';

    public function testRequiresTokenIsFalseWhenUnset(): void
    {
        $policy = new McpAccessPolicy(null, null, null);

        $this->assertFalse($policy->requiresToken());
    }

    public function testRequiresTokenIsFalseWhenBlank(): void
    {
        $policy = new McpAccessPolicy(null, '   ', null);

        $this->assertFalse($policy->requiresToken());
    }

    public function testRequiresTokenIsTrueWhenConfigured(): void
    {
        $policy = new McpAccessPolicy(null, 'abcdefghijklmnop', null);

        $this->assertTrue($policy->requiresToken());
    }

    public function testAuthenticatesBearerToken(): void
    {
        $policy = new McpAccessPolicy(null, 'abcdefghijklmnop', null);

        $this->assertTrue($policy->authenticate('Bearer abcdefghijklmnop', null, self::MCP_URL)->isAllowed());
        $this->assertTrue($policy->authenticate('bearer abcdefghijklmnop', null, self::MCP_URL)->isAllowed());
        $this->assertFalse($policy->authenticate('Bearer wrong-token-value', null, self::MCP_URL)->isAllowed());
    }

    public function testAuthenticatesCustomHeaderToken(): void
    {
        $policy = new McpAccessPolicy(null, 'abcdefghijklmnop', null);

        $this->assertTrue($policy->authenticate(null, 'abcdefghijklmnop', self::MCP_URL)->isAllowed());
        $this->assertFalse($policy->authenticate(null, 'abcdefghijklmnoX', self::MCP_URL)->isAllowed());
    }

    public function testRateLimitKeyUsesTokenWhenPresent(): void
    {
        $policy = new McpAccessPolicy(null, 'abcdefghijklmnop', null);

        $withToken = $policy->rateLimitKey('203.0.113.9', 'Bearer abcdefghijklmnop', null);
        $otherIp = $policy->rateLimitKey('198.51.100.7', 'Bearer abcdefghijklmnop', null);
        $otherToken = $policy->rateLimitKey('203.0.113.9', 'Bearer zzzzzzzzzzzzzzzz', null);

        $this->assertStringStartsWith('tok.', $withToken);
        $this->assertSame($withToken, $otherIp, 'same token should share one bucket regardless of IP');
        $this->assertNotSame($withToken, $otherToken);
    }

    public function testRateLimitKeyFallsBackToIp(): void
    {
        $policy = new McpAccessPolicy(null, 'abcdefghijklmnop', null);

        $this->assertSame('ip.203.0.113.9', $policy->rateLimitKey('203.0.113.9', null, null));
    }

    /**
     * IP 固定キーはトークンを引数に取らず、同じ IP なら必ず同じ値を返す（#35）。
     */
    public function testIpRateLimitKeyIsFixedPerIp(): void
    {
        $policy = new McpAccessPolicy(null, 'abcdefghijklmnop', null);

        $this->assertSame('ip.203.0.113.9', $policy->ipRateLimitKey('203.0.113.9'));
        $this->assertSame('ip.203.0.113.9', $policy->ipRateLimitKey('203.0.113.9'));
        $this->assertNotSame($policy->ipRateLimitKey('203.0.113.9'), $policy->ipRateLimitKey('198.51.100.7'));
    }

    public function testRateLimitKeyUsesCustomerWhenKnown(): void
    {
        $policy = new McpAccessPolicy(null, 'abcdefghijklmnop', null);

        $withToken = $policy->rateLimitKey('203.0.113.9', 'Bearer oauth-access-token', null, 42);
        $otherIp = $policy->rateLimitKey('198.51.100.7', 'Bearer another-token', null, 42);
        $otherCustomer = $policy->rateLimitKey('203.0.113.9', 'Bearer oauth-access-token', null, 43);

        $this->assertSame('cust.42', $withToken);
        $this->assertSame($withToken, $otherIp, 'OAuth の同一会員は IP・トークンが変わっても同じバケット');
        $this->assertNotSame($withToken, $otherCustomer);
    }

    public function testAllowedOriginDefaultsToWildcard(): void
    {
        $policy = new McpAccessPolicy(null, null, null);

        $this->assertSame('*', $policy->allowedOrigin('https://anything.example'));
        $this->assertSame('*', $policy->allowedOrigin(null));
    }

    public function testAllowedOriginEchoesConfiguredMatch(): void
    {
        $policy = new McpAccessPolicy(null, null, 'https://shop.example.com,https://admin.example.com');

        $this->assertSame('https://shop.example.com', $policy->allowedOrigin('https://shop.example.com'));
        // CORS は要求された Origin をそのまま返す必要がある（正規化するとブラウザが拒否する）
        $this->assertSame('https://admin.example.com/', $policy->allowedOrigin('https://admin.example.com/'));
    }

    public function testAllowedOriginRejectsUnknownOrigin(): void
    {
        $policy = new McpAccessPolicy(null, null, 'https://shop.example.com');

        $this->assertNull($policy->allowedOrigin('https://evil.example'));
        $this->assertNull($policy->allowedOrigin(null));
    }

    public function testAllowedOriginSupportsWildcardEntry(): void
    {
        $policy = new McpAccessPolicy(null, null, 'https://shop.example.com,*');

        $this->assertSame('*', $policy->allowedOrigin('https://evil.example'));
    }

    // ------------------------------------------------------------------
    //  authenticate() — 静的トークンまたは OAuth アクセストークン
    // ------------------------------------------------------------------

    /**
     * OAuth トークン検証を差し替えたポリシーを作る（DB を使わず resource / scope の規則だけを見る）。
     *
     * @param array<int, string> $scopes
     */
    private function oauthServiceFor(array $scopes, string $resource, ?int $customerId = 7): McpOAuthService
    {
        $oauth = $this->createMock(McpOAuthService::class);
        $oauth->method('authenticate')->willReturn([
            'scopes' => $scopes,
            'customer_id' => $customerId,
            'resource' => $resource,
        ]);

        return $oauth;
    }

    public function testAuthenticateStaysPublicWhenNothingIsConfigured(): void
    {
        $result = (new McpAccessPolicy(null, null, null))->authenticate(null, null, self::MCP_URL);

        $this->assertTrue($result->isAllowed());
        $this->assertFalse($result->isTokenPresented());
        $this->assertSame(McpAuthenticationResult::MODE_PUBLIC, $result->mode());
    }

    public function testAuthenticateAsksForTokenWithoutInvalidTokenWhenNonePresented(): void
    {
        $result = (new McpAccessPolicy(null, 'abcdefghijklmnop', null))->authenticate(null, null, self::MCP_URL);

        $this->assertFalse($result->isAllowed());
        $this->assertFalse($result->isTokenPresented(), '未提示は error="invalid_token" を付けない');
    }

    public function testAuthenticateAcceptsStaticTokenWithoutScopeLimit(): void
    {
        $result = (new McpAccessPolicy(null, 'abcdefghijklmnop', null))
            ->authenticate('Bearer abcdefghijklmnop', null, self::MCP_URL);

        $this->assertTrue($result->isAllowed());
        $this->assertSame(McpAuthenticationResult::MODE_STATIC, $result->mode());
        $this->assertTrue($result->satisfies(McpOAuthScopes::ORDERS_WRITE), '管理用トークンは scope 制限なし');
    }

    public function testAuthenticateAcceptsOAuthTokenBoundToThisResource(): void
    {
        $policy = new McpAccessPolicy(
            null,
            null,
            null,
            $this->oauthServiceFor([McpOAuthScopes::ORDERS_READ], self::MCP_URL . '/')
        );

        $result = $policy->authenticate('Bearer oauth-access-token', null, self::MCP_URL);

        $this->assertTrue($result->isAllowed());
        $this->assertSame(McpAuthenticationResult::MODE_OAUTH, $result->mode());
        $this->assertSame(7, $result->customerId());
        $this->assertSame([McpOAuthScopes::ORDERS_READ], $result->scopes());
    }

    public function testAuthenticateRejectsOAuthTokenBoundToAnotherResource(): void
    {
        $policy = new McpAccessPolicy(
            null,
            null,
            null,
            $this->oauthServiceFor([McpOAuthScopes::ORDERS_READ], 'https://other-shop.example/mcp')
        );

        $result = $policy->authenticate('Bearer oauth-access-token', null, self::MCP_URL);

        $this->assertFalse($result->isAllowed());
        $this->assertTrue($result->isTokenPresented());
    }

    public function testAuthenticateRejectsOAuthTokenWhenStoreUrlIsUnknown(): void
    {
        $policy = new McpAccessPolicy(
            null,
            null,
            null,
            $this->oauthServiceFor([McpOAuthScopes::ORDERS_READ], self::MCP_URL)
        );

        $result = $policy->authenticate('Bearer oauth-access-token', null, '');

        $this->assertFalse($result->isAllowed(), '自店舗 URL を特定できない場合は照合できないので拒否する');
    }

    public function testAuthenticateAppliesScopesOnlyToOAuthTokens(): void
    {
        $policy = new McpAccessPolicy(
            null,
            null,
            null,
            $this->oauthServiceFor([McpOAuthScopes::CATALOG_READ], self::MCP_URL)
        );

        $result = $policy->authenticate('Bearer oauth-access-token', null, self::MCP_URL);

        $this->assertTrue($result->satisfies(McpOAuthScopes::CATALOG_READ));
        $this->assertTrue($result->satisfies(null), 'scope を要求しないメソッドは通す');
        $this->assertFalse($result->satisfies(McpOAuthScopes::ORDERS_READ));
    }

    public function testAuthenticateDoesNotTreatCustomHeaderAsOAuthToken(): void
    {
        $oauth = $this->createMock(McpOAuthService::class);
        $oauth->expects($this->never())->method('authenticate');

        $policy = new McpAccessPolicy(null, null, null, $oauth);
        $result = $policy->authenticate(null, 'custom-header-value', self::MCP_URL);

        $this->assertFalse($result->isAllowed(), 'X-MCP-Token は OAuth の運搬形式ではない');
        $this->assertTrue($result->isTokenPresented());
    }

    // ------------------------------------------------------------------
    //  接続トークンの暗号化保存（#32）
    // ------------------------------------------------------------------

    private function policyForStoredToken(string $storedToken, ?\Plugin\AiChatAssistant42\Service\ApiKeyEncryptor $encryptor): McpAccessPolicy
    {
        $config = (new \Plugin\AiChatAssistant42\Entity\Config())->setMcpAccessToken($storedToken);
        $repository = $this->createMock(\Plugin\AiChatAssistant42\Repository\ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return new McpAccessPolicy($repository, null, null, null, $encryptor);
    }

    public function testAuthenticateDecryptsStoredToken(): void
    {
        $encryptor = new \Plugin\AiChatAssistant42\Service\ApiKeyEncryptor('test-app-secret');
        $plain = 'abcdefghijklmnopqrstuvwxyz012345';
        $stored = $encryptor->encrypt($plain);
        $this->assertNotSame($plain, $stored);

        $policy = $this->policyForStoredToken($stored, $encryptor);

        $this->assertTrue($policy->requiresToken());
        $result = $policy->authenticate('Bearer ' . $plain, null, self::MCP_URL);
        $this->assertTrue($result->isAllowed());
        $this->assertSame(McpAuthenticationResult::MODE_STATIC, $result->mode());
        $this->assertFalse(
            $policy->authenticate('Bearer ' . $stored, null, self::MCP_URL)->isAllowed(),
            '暗号文そのままでは認証できない'
        );
    }

    public function testAuthenticateAcceptsLegacyPlaintextStoredToken(): void
    {
        $encryptor = new \Plugin\AiChatAssistant42\Service\ApiKeyEncryptor('test-app-secret');
        $plain = 'legacy-plain-token-value';

        $policy = $this->policyForStoredToken($plain, $encryptor);

        $this->assertTrue(
            $policy->authenticate('Bearer ' . $plain, null, self::MCP_URL)->isAllowed(),
            '既存の平文保存トークンは後方互換で認証できる'
        );
    }

    /**
     * トークンの長さ検証は保存時のみ。保存済みの短いトークンでも認証は通る（#31）。
     */
    public function testShortStoredTokenStillAuthenticates(): void
    {
        $short = 'short-stored-token';
        $policy = $this->policyForStoredToken($short, new \Plugin\AiChatAssistant42\Service\ApiKeyEncryptor('test-app-secret'));

        $this->assertTrue($policy->authenticate('Bearer ' . $short, null, self::MCP_URL)->isAllowed());
    }

    public function testUndecryptableStoredTokenIsDeniedNotPublic(): void
    {
        $writer = new \Plugin\AiChatAssistant42\Service\ApiKeyEncryptor('old-app-secret');
        $plain = 'abcdefghijklmnopqrstuvwxyz012345';
        $stored = $writer->encrypt($plain);

        // APP_SECRET が変わった想定: 別の鍵で復号しても失敗する
        $policy = $this->policyForStoredToken(
            $stored,
            new \Plugin\AiChatAssistant42\Service\ApiKeyEncryptor('new-app-secret')
        );

        $this->assertTrue($policy->requiresToken());
        $this->assertFalse(
            $policy->authenticate(null, null, self::MCP_URL)->isAllowed(),
            '復号できない設定でも公開モードに戻さない'
        );
        $this->assertFalse(
            $policy->authenticate('Bearer ' . $plain, null, self::MCP_URL)->isAllowed()
        );
        $this->assertFalse(
            $policy->authenticate('Bearer ' . $stored, null, self::MCP_URL)->isAllowed(),
            '暗号文をトークンとして比較しない'
        );
    }
}
