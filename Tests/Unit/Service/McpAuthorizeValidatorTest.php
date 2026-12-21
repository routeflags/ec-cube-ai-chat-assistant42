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
use Plugin\AiChatAssistant42\Service\McpOAuthClientRegistry;
use Plugin\AiChatAssistant42\Service\McpOAuthException;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;
use Plugin\AiChatAssistant42\Service\McpPkce;

/**
 * 認可リクエストの検証（設計書 5 章のチェックリスト）。
 *
 * `/authorize` の検証は HTTP・セッションから切り離してあるため、ここで直接固定できる。
 * ログイン誘導・CSRF・同意画面の描画は実カーネルが必要で、ここでは検証しない
 * （Documents/MCP_OAUTH_DESIGN.md 11 章）。
 */
class McpAuthorizeValidatorTest extends TestCase
{
    private const CLIENT_ID = 'https://chatgpt.com/oauth/client.json';
    private const REDIRECT_URI = 'https://chatgpt.com/connector_platform_oauth_redirect';
    private const RESOURCE = 'https://shop.example.com/mcp';

    private McpAuthorizeValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new McpAuthorizeValidator(new McpOAuthClientRegistry());
    }

    private function verifier(): string
    {
        return str_repeat('a', 43);
    }

    /**
     * @param array<string, string> $overrides
     *
     * @return array<string, string>
     */
    private function params(array $overrides = []): array
    {
        return array_merge([
            'response_type' => 'code',
            'client_id' => self::CLIENT_ID,
            'redirect_uri' => self::REDIRECT_URI,
            'code_challenge' => McpPkce::challenge($this->verifier()),
            'code_challenge_method' => McpPkce::METHOD,
            'scope' => McpOAuthScopes::ORDERS_READ . ' ' . McpOAuthScopes::CATALOG_READ,
            'state' => 'state-abc',
            'resource' => self::RESOURCE,
        ], $overrides);
    }

    /**
     * @param array<string, string> $params
     */
    private function assertRejected(array $params, string $error): McpOAuthException
    {
        try {
            $this->validator->validate($params, self::RESOURCE);
        } catch (McpOAuthException $e) {
            $this->assertSame($error, $e->getError());

            return $e;
        }

        $this->fail('McpOAuthException が投げられませんでした');
    }

    public function testValidRequestIsAccepted(): void
    {
        $request = $this->validator->validate($this->params(), self::RESOURCE);

        $this->assertSame(self::CLIENT_ID, $request->getClientId());
        $this->assertSame('ChatGPT', $request->getClientName());
        $this->assertSame(self::REDIRECT_URI, $request->getRedirectUri());
        $this->assertSame([McpOAuthScopes::ORDERS_READ, McpOAuthScopes::CATALOG_READ], $request->getScopes());
        $this->assertSame('orders.read catalog.read', $request->getScopeParameter());
        $this->assertSame('state-abc', $request->getState());
        $this->assertSame(self::RESOURCE, $request->getResource());
        $this->assertSame(McpPkce::challenge($this->verifier()), $request->getCodeChallenge());
    }

    public function testStateIsCarriedIntoCodeRedirect(): void
    {
        $request = $this->validator->validate($this->params(), self::RESOURCE);

        $this->assertSame(
            self::REDIRECT_URI . '?code=the-code&state=state-abc',
            $request->codeRedirect('the-code')
        );
    }

    public function testStateIsOmittedWhenNotRequested(): void
    {
        $params = $this->params();
        unset($params['state']);

        $request = $this->validator->validate($params, self::RESOURCE);

        $this->assertSame(self::REDIRECT_URI . '?code=the-code', $request->codeRedirect('the-code'));
    }

    public function testUnknownClientIsRejectedWithoutRedirect(): void
    {
        $e = $this->assertRejected(
            $this->params(['client_id' => 'https://evil.example.com/client.json']),
            'invalid_request'
        );

        $this->assertFalse($e->isRedirectable());
        $this->assertNull($e->buildRedirectUrl());
    }

    public function testRedirectUriMismatchIsRejectedWithoutRedirect(): void
    {
        $e = $this->assertRejected(
            $this->params(['redirect_uri' => 'https://evil.example.com/callback']),
            'invalid_request'
        );

        $this->assertFalse($e->isRedirectable());
    }

    public function testRedirectUriPrefixIsNotAccepted(): void
    {
        $this->assertRejected(
            $this->params(['redirect_uri' => self::REDIRECT_URI . '.evil.example.com']),
            'invalid_request'
        );
    }

    public function testRedirectUriOnAnotherClientIsRejected(): void
    {
        $registry = new McpOAuthClientRegistry([
            self::CLIENT_ID => [
                'name' => 'ChatGPT',
                'redirect_uris' => [self::REDIRECT_URI],
            ],
            'https://claude.example.com/client.json' => [
                'name' => 'Claude',
                'redirect_uris' => ['https://claude.example.com/callback'],
            ],
        ]);
        $validator = new McpAuthorizeValidator($registry);

        try {
            $validator->validate(
                $this->params(['redirect_uri' => 'https://claude.example.com/callback']),
                self::RESOURCE
            );
            $this->fail('McpOAuthException が投げられませんでした');
        } catch (McpOAuthException $e) {
            $this->assertSame('invalid_request', $e->getError());
            $this->assertFalse($e->isRedirectable());
        }
    }

    public function testUnsupportedResponseTypeRedirectsWithError(): void
    {
        $e = $this->assertRejected($this->params(['response_type' => 'token']), 'unsupported_response_type');

        $this->assertTrue($e->isRedirectable());
        $url = (string) $e->buildRedirectUrl();
        $this->assertStringStartsWith(self::REDIRECT_URI . '?', $url);
        $this->assertStringContainsString('error=unsupported_response_type', $url);
        $this->assertStringContainsString('state=state-abc', $url);
    }

    public function testPlainChallengeMethodIsRejected(): void
    {
        $e = $this->assertRejected($this->params(['code_challenge_method' => 'plain']), 'invalid_request');

        $this->assertTrue($e->isRedirectable());
        $this->assertStringContainsString('error=invalid_request', (string) $e->buildRedirectUrl());
    }

    public function testMissingChallengeIsRejected(): void
    {
        $this->assertRejected($this->params(['code_challenge' => '']), 'invalid_request');
    }

    public function testShortChallengeIsRejected(): void
    {
        $this->assertRejected($this->params(['code_challenge' => 'too-short']), 'invalid_request');
    }

    public function testUnknownScopeRedirectsWithInvalidScope(): void
    {
        $e = $this->assertRejected($this->params(['scope' => 'orders.admin']), 'invalid_scope');

        $this->assertTrue($e->isRedirectable());
        $url = (string) $e->buildRedirectUrl();
        $this->assertStringContainsString('error=invalid_scope', $url);
        $this->assertStringContainsString('state=state-abc', $url);
    }

    public function testMissingScopeIsRejected(): void
    {
        $this->assertRejected($this->params(['scope' => '']), 'invalid_scope');
    }

    public function testForeignResourceIsRejected(): void
    {
        $e = $this->assertRejected(
            $this->params(['resource' => 'https://other-shop.example.com/mcp']),
            'invalid_target'
        );

        $this->assertTrue($e->isRedirectable());
    }

    public function testResourceDefaultsToThisShop(): void
    {
        $params = $this->params();
        unset($params['resource']);

        $request = $this->validator->validate($params, self::RESOURCE);

        $this->assertSame(self::RESOURCE, $request->getResource());
    }

    public function testResourceWithTrailingSlashIsAccepted(): void
    {
        $request = $this->validator->validate(
            $this->params(['resource' => self::RESOURCE . '/']),
            self::RESOURCE
        );

        $this->assertSame(self::RESOURCE . '/', $request->getResource());
    }

    public function testArrayParameterIsTreatedAsMissing(): void
    {
        // ?client_id[]=x のような配列送信で TypeError を起こさない
        $this->assertRejected($this->params(['client_id' => ['x']]), 'invalid_request');
    }

    public function testTooLongStateIsRejectedWithoutEchoingIt(): void
    {
        $longState = str_repeat('s', 513);
        $e = $this->assertRejected($this->params(['state' => $longState]), 'invalid_request');

        $this->assertTrue($e->isRedirectable());
        $this->assertStringNotContainsString($longState, (string) $e->buildRedirectUrl());
    }

    public function testExistingRedirectQueryIsPreserved(): void
    {
        // 登録済み redirect_uri に既存のクエリがあっても壊さない
        $registered = self::REDIRECT_URI . '?tenant=1';
        $registry = new McpOAuthClientRegistry([
            self::CLIENT_ID => [
                'name' => 'ChatGPT',
                'redirect_uris' => [$registered],
            ],
        ]);
        $validator = new McpAuthorizeValidator($registry);

        $request = $validator->validate($this->params(['redirect_uri' => $registered]), self::RESOURCE);

        $this->assertSame(
            $registered . '&code=the-code&state=state-abc',
            $request->codeRedirect('the-code')
        );
    }

    public function testQueryRoundTripsBackToTheSameRequest(): void
    {
        $request = $this->validator->validate($this->params(), self::RESOURCE);

        // 同意画面の hidden → POST で戻ってきても同じ結果になる（再検証が安定）
        $roundTripped = $this->validator->validate($request->toQuery(), self::RESOURCE);

        $this->assertSame($request->getClientId(), $roundTripped->getClientId());
        $this->assertSame($request->getRedirectUri(), $roundTripped->getRedirectUri());
        $this->assertSame($request->getScopes(), $roundTripped->getScopes());
        $this->assertSame($request->getState(), $roundTripped->getState());
        $this->assertSame($request->getResource(), $roundTripped->getResource());
        $this->assertSame($request->getCodeChallenge(), $roundTripped->getCodeChallenge());
    }

    // ------------------------------------------------------------------
    //  同意画面向けの表示情報（#29）
    // ------------------------------------------------------------------

    public function testBuiltInClientIsVerifiedAndOriginComesFromTheRedirectUri(): void
    {
        $request = $this->validator->validate($this->params(), self::RESOURCE);

        $this->assertTrue($request->isClientVerified());
        $this->assertSame('https://chatgpt.com', $request->getRedirectOrigin());
        $this->assertFalse($request->isOrderWriteRequested());
        $this->assertNull($request->getClientRegisteredAt());
        $this->assertNull($request->getClientRegisteredIpHash());
    }

    public function testOrdersWriteScopeIsFlaggedForTheConsentWarning(): void
    {
        $request = $this->validator->validate($this->params([
            'scope' => McpOAuthScopes::ORDERS_READ . ' ' . McpOAuthScopes::ORDERS_WRITE,
        ]), self::RESOURCE);

        $this->assertTrue($request->isOrderWriteRequested());
    }

    /**
     * DCR のクライアントは名前を自称できるので未確認。登録元情報を持たせる。
     * origin は実際に使う redirect_uri（1 本）から計算し、ポートも保つ。
     */
    public function testDcrClientIsUnverifiedAndCarriesRegistrationInfo(): void
    {
        $clientId = 'mcp_0123456789abcdef0123456789abcdef';
        $redirectUri = 'https://client.example.com:8443/callback?tenant=1';
        $hash = str_repeat('b', 64);
        $repository = $this->createMock(McpOAuthClientRepository::class);
        $repository->method('find')->willReturn([
            'client_name' => 'ChatGPT',
            'redirect_uris' => [$redirectUri, 'https://other.example.com/callback'],
            'registered_at' => '2026-12-22 10:00:00',
            'registered_ip_hash' => $hash,
        ]);
        $validator = new McpAuthorizeValidator(new McpOAuthClientRegistry(null, $repository));

        $request = $validator->validate($this->params([
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'scope' => McpOAuthScopes::ORDERS_WRITE,
        ]), self::RESOURCE);

        $this->assertFalse($request->isClientVerified());
        $this->assertSame('https://client.example.com:8443', $request->getRedirectOrigin());
        $this->assertSame('2026-12-22 10:00:00', $request->getClientRegisteredAt());
        $this->assertSame($hash, $request->getClientRegisteredIpHash());
        $this->assertTrue($request->isOrderWriteRequested());
    }
}
