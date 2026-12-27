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

namespace Plugin\AiChatAssistant42\Tests\Unit\Controller\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Result;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Eccube\Entity\Delivery;
use Eccube\Entity\Payment;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Controller\Admin\DashboardController;
use Plugin\AiChatAssistant42\Entity\Config;
use Doctrine\DBAL\DriverManager;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\McpOAuthRepository;
use Plugin\AiChatAssistant42\Service\ProductExclusionPolicy;
use Eccube\Repository\DeliveryRepository;
use Eccube\Repository\PaymentRepository;
use Plugin\AiChatAssistant42\Service\OrderPaymentResolver;
use Plugin\AiChatAssistant42\Service\OrderPaymentSettings;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * DashboardController のユニットテスト。
 *
 * settings() の正常系・異常系・エッジケースを検証する。
 * EntityManager はモックし、DB 実行せずにコントローラロジックのみを検証する。
 */
class DashboardControllerTest extends TestCase
{
    /** @var EntityManagerInterface&MockObject */
    private EntityManagerInterface $entityManager;

    /** @var EntityRepository&MockObject */
    private EntityRepository $configRepository;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->configRepository = $this->createMock(EntityRepository::class);

        $this->entityManager
            ->method('getRepository')
            ->with(Config::class)
            ->willReturn($this->configRepository);
    }

    private function createController(array $mockMethods = []): DashboardController
    {
        $needsGetParameter = !in_array('getParameter', $mockMethods, true);
        $methods = array_unique(array_merge(
            ['isTokenValid', 'addSuccess', 'addError', 'redirectToRoute', 'render', 'getParameter'],
            $mockMethods
        ));

        /** @var DashboardController&MockObject $controller */
        $controller = $this->getMockBuilder(DashboardController::class)
            ->onlyMethods($methods)
            ->getMock();

        $controller->setEntityManager($this->entityManager);

        // loadAiModels() が getParameter('kernel.project_dir') を呼ぶためスタブする
        if ($needsGetParameter) {
            $controller->method('getParameter')
                ->willReturnCallback(function (string $name) {
                    if ($name === 'kernel.project_dir') {
                        // EC-CUBE ルート (tests/Plugin/.../Admin → 7) とプラグイン単体 (Tests/Unit/Controller/Admin → 4) の両対応
                        $candidates = [
                            dirname(__DIR__, 7),
                            dirname(__DIR__, 4),
                            dirname(__DIR__, 5),
                        ];
                        foreach ($candidates as $candidate) {
                            if (
                                is_file($candidate . '/app/Plugin/AiChatAssistant42/Resource/config/ai_models.json')
                                || is_file($candidate . '/Resource/config/ai_models.json')
                            ) {
                                return $candidate;
                            }
                        }
                        return $candidates[0];
                    }

                    throw new \InvalidArgumentException(sprintf('Unknown parameter "%s"', $name));
                });
        }

        return $controller;
    }

    // ================================================================
    //  GET: 設定が存在しない場合のデフォルト生成
    // ================================================================

    public function testSettingsGetCreatesDefaultConfigWhenNotFound(): void
    {
        $this->configRepository
            ->method('findOneBy')
            ->with([], ['id' => 'ASC'])
            ->willReturn(null);

        $persistedConfig = null;
        $this->entityManager->expects($this->once())
            ->method('persist')
            ->willReturnCallback(function (Config $config) use (&$persistedConfig) {
                $persistedConfig = $config;
            });
        $this->entityManager->expects($this->once())
            ->method('flush');

        $controller = $this->createController();
        $controller->method('render')
            ->willReturnCallback(function (string $template, array $params) use (&$persistedConfig) {
                $this->assertEquals('@AiChatAssistant42/admin/settings.twig', $template);
                $this->assertArrayHasKey('config', $params);
                $this->assertInstanceOf(Config::class, $params['config']);
                $this->assertEquals('openai', $params['config']->getProvider());
                $this->assertEquals('gpt-4o', $params['config']->getModel());
                $this->assertEquals(4096, $params['config']->getMaxTokens());
                $this->assertEquals(0, $params['config']->getIsEnabled());
                // ai_models.json の 6モデルが select に渡されることを検証
                $this->assertArrayHasKey('modelsByProvider', $params);
                $this->assertArrayHasKey('allModelIds', $params);
                $this->assertIsArray($params['modelsByProvider']);
                $this->assertIsArray($params['allModelIds']);
                $this->assertGreaterThanOrEqual(6, count($params['allModelIds']));
                $this->assertArrayHasKey('openai', $params['modelsByProvider']);
                $this->assertArrayHasKey('anthropic', $params['modelsByProvider']);
                $this->assertArrayHasKey('gemini', $params['modelsByProvider']);

                return new Response('rendered');
            });

        $request = Request::create('/admin-dev/ai-chat-assistant/settings', 'GET');

        $response = $controller->settings($request);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertNotNull($persistedConfig);
    }

    // ================================================================
    //  GET: 既存設定がある場合はそのまま render
    // ================================================================

    public function testSettingsGetRendersWithExistingConfig(): void
    {
        $existingConfig = (new Config())
            ->setProvider('anthropic')
            ->setModel('claude-3-5-sonnet-20241022')
            ->setMaxTokens(8192)
            ->setIsEnabled(1);

        $this->configRepository
            ->method('findOneBy')
            ->willReturn($existingConfig);

        $this->entityManager->expects($this->never())->method('persist');
        $this->entityManager->expects($this->never())->method('flush');

        $controller = $this->createController();
        $controller->method('render')
            ->willReturnCallback(function (string $template, array $params) use ($existingConfig) {
                $this->assertEquals('@AiChatAssistant42/admin/settings.twig', $template);
                $this->assertSame($existingConfig, $params['config']);
                // 6モデルが渡されること（ai_models.json 由来）
                $this->assertArrayHasKey('modelsByProvider', $params);
                $this->assertArrayHasKey('allModelIds', $params);
                $this->assertGreaterThanOrEqual(6, count($params['allModelIds']));

                return new Response('rendered');
            });

        $request = Request::create('/admin-dev/ai-chat-assistant/settings', 'GET');

        $response = $controller->settings($request);

        $this->assertEquals(200, $response->getStatusCode());
    }

    // ================================================================
    //  POST: 有効な CSRF トークンで設定を更新
    // ================================================================

    public function testSettingsPostUpdatesConfigAndRedirectsWhenTokenValid(): void
    {
        $existingConfig = (new Config())
            ->setProvider('openai')
            ->setModel('gpt-4o')
            ->setMaxTokens(4096)
            ->setIsEnabled(0)
            ->setResponseMode('hybrid');

        $this->configRepository
            ->method('findOneBy')
            ->willReturn($existingConfig);

        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->expects($this->once())->method('addSuccess')->with('設定を保存しました。', 'admin');
        $controller->method('redirectToRoute')
            ->with('admin_ai_chat_assistant_settings')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $request = Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'is_enabled' => '1',
            'provider' => 'anthropic',
            'model' => 'claude-sonnet-5',
            'response_mode' => 'knowledge_only',
        ]);

        $response = $controller->settings($request);

        $this->assertEquals(302, $response->getStatusCode());
        $this->assertEquals(1, $existingConfig->getIsEnabled());
        $this->assertEquals('anthropic', $existingConfig->getProvider());
        $this->assertEquals('claude-sonnet-5', $existingConfig->getModel());
        // max_tokens は設定画面から削除されたため変更されないことを検証
        $this->assertEquals(4096, $existingConfig->getMaxTokens());
        $this->assertEquals('knowledge_only', $existingConfig->getResponseMode());
    }

    // ================================================================
    //  POST: API キーが空文字の場合は上書きしない
    // ================================================================

    public function testSettingsPostDoesNotOverwriteApiKeysWhenEmpty(): void
    {
        $existingConfig = (new Config())
            ->setApiKeyOpenai('sk-existing-openai')
            ->setApiKeyAnthropic('sk-existing-anthropic')
            ->setApiKeyGemini('sk-existing-gemini');

        $this->configRepository->method('findOneBy')->willReturn($existingConfig);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $request = Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'api_key_openai' => '',
            'api_key_anthropic' => '',
            'api_key_gemini' => '',
        ]);

        $controller->settings($request);

        $this->assertEquals('sk-existing-openai', $existingConfig->getApiKeyOpenai());
        $this->assertEquals('sk-existing-anthropic', $existingConfig->getApiKeyAnthropic());
        $this->assertEquals('sk-existing-gemini', $existingConfig->getApiKeyGemini());
    }

    // ================================================================
    //  POST: API キーが非空の場合は上書きする
    // ================================================================

    public function testSettingsPostOverwritesApiKeysWhenNonEmpty(): void
    {
        $existingConfig = new Config();
        $this->configRepository->method('findOneBy')->willReturn($existingConfig);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $request = Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'api_key_openai' => 'sk-new-openai-key',
            'api_key_anthropic' => 'sk-new-anthropic-key',
            'api_key_gemini' => 'sk-new-gemini-key',
            'system_prompt' => 'You are a helpful assistant.',
        ]);

        $controller->settings($request);

        $this->assertEquals('sk-new-openai-key', $existingConfig->getApiKeyOpenai());
        $this->assertEquals('sk-new-anthropic-key', $existingConfig->getApiKeyAnthropic());
        $this->assertEquals('sk-new-gemini-key', $existingConfig->getApiKeyGemini());
        $this->assertEquals('You are a helpful assistant.', $existingConfig->getSystemPrompt());
    }

    // ================================================================
    //  POST: system_prompt が空の場合は上書きしない
    // ================================================================

    public function testSettingsPostDoesNotOverwriteSystemPromptWhenEmpty(): void
    {
        $existingConfig = (new Config())->setSystemPrompt('Existing prompt');
        $this->configRepository->method('findOneBy')->willReturn($existingConfig);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $request = Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'system_prompt' => '',
        ]);

        $controller->settings($request);

        $this->assertEquals('Existing prompt', $existingConfig->getSystemPrompt());
    }

    // ================================================================
    //  POST: CSRF トークン無効時はエラー表示してリダイレクト（例外を捕捉）
    // ================================================================

    public function testSettingsPostWithInvalidTokenRedirectsWithError(): void
    {
        $existingConfig = new Config();
        $this->configRepository->method('findOneBy')->willReturn($existingConfig);

        $controller = $this->createController();
        $controller->method('isTokenValid')
            ->willThrowException(new AccessDeniedHttpException('CSRF token is invalid.'));
        $controller->expects($this->once())->method('addError')->with('CSRFトークンが無効です。', 'admin');
        $controller->method('redirectToRoute')
            ->with('admin_ai_chat_assistant_settings')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));
        $this->entityManager->expects($this->never())->method('flush');

        $request = Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'provider' => 'openai',
        ]);

        $response = $controller->settings($request);

        $this->assertEquals(302, $response->getStatusCode());
    }

    // ================================================================
    //  型キャスト: int 変換が正しく行われる
    // ================================================================

    public function testSettingsPostCastsTypesCorrectly(): void
    {
        $existingConfig = new Config();
        // デフォルトは maxTokens 4096
        $this->configRepository->method('findOneBy')->willReturn($existingConfig);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $request = Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'is_enabled' => '1',
            // max_tokens は DB で管理し保存されることを検証
            'max_tokens' => '2048',
        ]);

        $controller->settings($request);

        $this->assertIsInt($existingConfig->getIsEnabled());
        $this->assertIsInt($existingConfig->getMaxTokens());
        $this->assertEquals(1, $existingConfig->getIsEnabled());
        // max_tokens は保存される（2048 に更新）
        $this->assertEquals(2048, $existingConfig->getMaxTokens());
    }

    // ================================================================
    //  POST: 外部AI接続トークン（MCP）
    // ================================================================

    public function testSettingsPostSavesMcpAccessToken(): void
    {
        $config = new Config();
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        // 生成ボタン（JS）と同じく 16 バイトの暗号論的乱数 → 32 文字 hex
        $token = bin2hex(random_bytes(16));
        $this->assertGreaterThanOrEqual(16, strlen($token));

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_access_token' => $token,
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame($token, $config->getMcpAccessToken());
    }

    public function testSettingsPostRejectsShortMcpAccessToken(): void
    {
        $config = (new Config())->setMcpAccessToken('existing-token-123456');
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->never())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->expects($this->once())
            ->method('addError')
            ->with(
                '外部AI接続トークンは32文字以上で入力してください。「トークンを生成」ボタンで生成した値をご利用ください。',
                'admin'
            );
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_access_token' => 'too-short',
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('existing-token-123456', $config->getMcpAccessToken(), '短いトークンでは既存値を保つ');
    }

    /**
     * 32 文字未満（境界の 31 文字）は拒否し、保存済みの短いトークンは消さない（#31）。
     */
    public function testSettingsPostRejectsTokenAt31Characters(): void
    {
        $config = (new Config())->setMcpAccessToken('existing-short-token');
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->never())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->expects($this->once())
            ->method('addError')
            ->with($this->stringContains('32文字以上'), 'admin');
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_access_token' => str_repeat('a', 31),
        ]));

        $this->assertSame('existing-short-token', $config->getMcpAccessToken());
    }

    public function testSettingsPostAccepts32CharacterToken(): void
    {
        $config = new Config();
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->expects($this->never())->method('addError');
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $token = str_repeat('b', 32);
        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_access_token' => $token,
        ]));

        $this->assertSame($token, $config->getMcpAccessToken());
    }

    public function testSettingsPostKeepsExistingMcpAccessTokenWhenBlank(): void
    {
        $config = (new Config())->setMcpAccessToken('existing-token-123456');
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_access_token' => '',
        ]));

        $this->assertSame('existing-token-123456', $config->getMcpAccessToken());
    }

    public function testSettingsPostClearsMcpAccessTokenWhenCheckboxChecked(): void
    {
        $config = (new Config())->setMcpAccessToken('existing-token-123456');
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_access_token' => '',
            'mcp_access_token_clear' => '1',
        ]));

        $this->assertNull($config->getMcpAccessToken());
    }

    public function testSettingsGetPassesMaskedMcpTokenToTemplate(): void
    {
        $config = (new Config())->setMcpAccessToken('abcdefghijklmnopqrstuvwx1234');
        $this->configRepository->method('findOneBy')->willReturn($config);

        $controller = $this->createController();
        $controller->method('render')->willReturnCallback(function (string $template, array $params) use ($config) {
            $this->assertSame('@AiChatAssistant42/admin/settings.twig', $template);
            $this->assertSame($config, $params['config']);
            $this->assertSame('••••1234', $params['maskedMcpToken']);
            $this->assertStringNotContainsString('abcdefghijklmnop', $params['maskedMcpToken']);

            return new Response('rendered');
        });

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * 接続トークンは暗号文で保存し、画面では復号後の末尾 4 文字を出す（#32）。
     */
    public function testSettingsPostEncryptsMcpAccessToken(): void
    {
        $config = new Config();
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $encryptor = new \Plugin\AiChatAssistant42\Service\ApiKeyEncryptor('test-secret-for-mcp-token');
        $controller = $this->createController();
        (new \ReflectionProperty(DashboardController::class, 'apiKeyEncryptor'))->setValue($controller, $encryptor);
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $token = bin2hex(random_bytes(16));
        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_access_token' => $token,
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $stored = (string) $config->getMcpAccessToken();
        $this->assertNotSame($token, $stored, '平文では保存しない');
        $this->assertTrue($encryptor->isEncrypted($stored));
        $this->assertSame($token, $encryptor->decrypt($stored));
    }

    public function testSettingsGetMasksDecryptedMcpToken(): void
    {
        $encryptor = new \Plugin\AiChatAssistant42\Service\ApiKeyEncryptor('test-secret-for-mcp-token');
        $config = (new Config())->setMcpAccessToken($encryptor->encrypt('abcdefghijklmnopqrstuvwxyz012345'));
        $this->configRepository->method('findOneBy')->willReturn($config);

        $controller = $this->createController();
        (new \ReflectionProperty(DashboardController::class, 'apiKeyEncryptor'))->setValue($controller, $encryptor);
        $controller->method('render')->willReturnCallback(function (string $template, array $params) {
            $this->assertSame('••••2345', $params['maskedMcpToken']);
            $this->assertStringNotContainsString(
                substr((string) $params['config']->getMcpAccessToken(), 0, 12),
                (string) $params['maskedMcpToken']
            );

            return new Response('rendered');
        });

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));

        $this->assertSame(200, $response->getStatusCode());
    }

    /**
     * CIMD の有効/無効を設定画面から保存できる（#34）。
     */
    public function testSettingsPostSavesCimdFlag(): void
    {
        $config = new Config();
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects(self::exactly(2))->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_oauth_cimd_enabled' => '1',
        ]));
        $this->assertSame(1, $config->getMcpOAuthCimdEnabled());

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', []));
        $this->assertSame(0, $config->getMcpOAuthCimdEnabled(), 'チェックを外すと 0');
    }

    /**
     * DCR の有効/無効を設定画面から保存できる（#29）。
     */
    public function testSettingsPostSavesDcrFlag(): void
    {
        $config = new Config();
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects(self::exactly(2))->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_oauth_dcr_enabled' => '1',
        ]));
        $this->assertSame(1, $config->getMcpOAuthDcrEnabled());

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', []));
        $this->assertSame(0, $config->getMcpOAuthDcrEnabled(), 'チェックを外すと 0');
    }

    /**
     * DCR と CIMD の設定は互いに独立して保存される（#29 / #34）。
     */
    public function testSettingsPostSavesDcrAndCimdIndependently(): void
    {
        $config = new Config();
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_oauth_cimd_enabled' => '1',
        ]));
        $this->assertSame(0, $config->getMcpOAuthDcrEnabled(), 'DCR はチェックが無いので 0');
        $this->assertSame(1, $config->getMcpOAuthCimdEnabled());
    }

    // ================================================================
    //  Entity: getMaskedApiKey
    // ================================================================

    public function testGetMaskedApiKeyReturnsMaskedValue(): void
    {
        $config = (new Config())->setApiKeyOpenai('sk-1234567890abcdef');

        $masked = $config->getMaskedApiKey('openai');

        $this->assertStringEndsWith('cdef', $masked);
        $this->assertStringStartsWith('***', $masked);
        $this->assertEquals(strlen('sk-1234567890abcdef'), strlen($masked));
    }

    public function testGetMaskedApiKeyReturnsEmptyWhenNotSet(): void
    {
        $config = new Config();

        $this->assertEquals('', $config->getMaskedApiKey('openai'));
        $this->assertEquals('', $config->getMaskedApiKey('anthropic'));
        $this->assertEquals('', $config->getMaskedApiKey('gemini'));
    }

    public function testGetMaskedApiKeyReturnsAllStarsForShortKey(): void
    {
        $config = (new Config())->setApiKeyOpenai('abc');

        $this->assertEquals('***', $config->getMaskedApiKey('openai'));
    }

    // ================================================================
    //  Dashboard index — AiModelSyncService 連携（MJ02 6c）
    // ================================================================

    public function testIndexCallsTrySyncIfStaleOnce(): void
    {
        $syncService = $this->createMock(\Plugin\AiChatAssistant42\Service\AiModelSyncService::class);
        $syncService->expects($this->once())->method('trySyncIfStale')->willReturn(true);

        $chatLogRepo = $this->createStubChatLogRepository();
        $this->configRepository->method('findOneBy')->willReturn(null);

        $controllerMock = $this->buildDashboardControllerMock($chatLogRepo, $syncService, null);
        $this->injectSyncService($controllerMock, $syncService);

        $response = $controllerMock->index();

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testIndexSwallowsSyncExceptionAndStillRenders(): void
    {
        $syncService = $this->createMock(\Plugin\AiChatAssistant42\Service\AiModelSyncService::class);
        $syncService->expects($this->once())->method('trySyncIfStale')->willThrowException(new \RuntimeException('network down'));

        $chatLogRepo = $this->createStubChatLogRepository();
        $this->configRepository->method('findOneBy')->willReturn(null);

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with('AI model sync failed, keeping local', $this->anything());

        $controllerMock = $this->buildDashboardControllerMock($chatLogRepo, $syncService, $logger);

        $response = $controllerMock->index();

        $this->assertEquals(200, $response->getStatusCode());
    }

    private function createStubChatLogRepository(): \Plugin\AiChatAssistant42\Repository\ChatLogRepository
    {
        $repo = $this->createMock(\Plugin\AiChatAssistant42\Repository\ChatLogRepository::class);
        $repo->method('fetchKpi')->willReturn(['total' => 0, 'resolved' => 0, 'errors' => 0, 'avg_response_ms' => 0, 'resolution_rate' => 0, 'error_rate' => 0]);
        $repo->method('fetchRecentLogs')->willReturn([]);
        $repo->method('fetchProviderStats')->willReturn([]);
        $repo->method('fetchModelStats')->willReturn([]);
        $repo->method('fetchErrorBreakdown')->willReturn([]);
        $repo->method('countPendingEmailReplies')->willReturn(0);
        $repo->method('fetchHourlyDistribution')->willReturn([]);

        return $repo;
    }

    // ================================================================
    //  接続中のアプリ（OAuth トークン）
    // ================================================================

    public function testSettingsPassesActiveOAuthConnectionsToTemplate(): void
    {
        $this->configRepository->method('findOneBy')->willReturn((new Config())->setProvider('openai'));

        $repository = $this->createMock(McpOAuthRepository::class);
        $repository->method('listActive')->willReturn([
            [
                'id' => 7,
                'client_id' => 'https://chatgpt.com/oauth/client.json',
                'scopes' => 'catalog.read',
                'customer_id' => 42,
                'resource' => 'https://shop.example.com/mcp',
                'created_at' => '2026-09-10 10:00:00',
                'refresh_expires_at' => '2026-10-10 10:00:00',
            ],
        ]);

        $result = $this->createMock(Result::class);
        $result->method('fetchAllKeyValue')->willReturn([42 => 'taro@example.com']);

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('executeQuery')
            ->with(
                $this->stringContains('FROM dtb_customer'),
                [42]
            )
            ->willReturn($result);
        $this->entityManager->method('getConnection')->willReturn($connection);

        $controller = $this->createController();
        $this->injectOAuthRepository($controller, $repository);
        $controller->method('render')->willReturnCallback(function (string $template, array $params) {
            $this->assertSame('@AiChatAssistant42/admin/settings.twig', $template);
            $this->assertSame([
                [
                    'id' => 7,
                    'client_id' => 'https://chatgpt.com/oauth/client.json',
                    'scopes' => 'catalog.read',
                    'customer_email' => 'taro@example.com',
                    'created_at' => '2026-09-10 10:00:00',
                    'expires_at' => '2026-10-10 10:00:00',
                ],
            ], $params['oauth_connections']);

            return new Response('rendered');
        });

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSettingsSurvivesWhenConnectionLookupFails(): void
    {
        $this->configRepository->method('findOneBy')->willReturn((new Config())->setProvider('openai'));

        $repository = $this->createMock(McpOAuthRepository::class);
        $repository->method('listActive')->willThrowException(new \RuntimeException('table missing'));

        $controller = $this->createController();
        $this->injectOAuthRepository($controller, $repository);
        $controller->method('render')->willReturnCallback(function (string $template, array $params) {
            $this->assertSame([], $params['oauth_connections']);

            return new Response('rendered');
        });

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testRevokeOAuthConnectionRevokesAndRedirects(): void
    {
        $repository = $this->createMock(McpOAuthRepository::class);
        $repository->expects($this->once())
            ->method('revokeById')
            ->with(7, $this->isInstanceOf(\DateTimeImmutable::class))
            ->willReturn(1);

        $controller = $this->createController();
        $this->injectOAuthRepository($controller, $repository);
        $controller->method('isTokenValid')->willReturn(true);
        $controller->expects($this->once())->method('addSuccess')->with('接続を解除しました。', 'admin');
        $controller->method('redirectToRoute')
            ->with('admin_ai_chat_assistant_settings')
            ->willReturn(new RedirectResponse('/admin-dev/ai-chat-assistant/settings', 302));

        $response = $controller->revokeOAuthConnection(Request::create(
            '/admin-dev/ai-chat-assistant/oauth/revoke',
            'POST',
            ['id' => '7']
        ));

        $this->assertSame(302, $response->getStatusCode());
    }

    public function testRevokeOAuthConnectionRejectsInvalidCsrf(): void
    {
        $repository = $this->createMock(McpOAuthRepository::class);
        $repository->expects($this->never())->method('revokeById');

        $controller = $this->createController();
        $this->injectOAuthRepository($controller, $repository);
        $controller->method('isTokenValid')
            ->willThrowException(new AccessDeniedHttpException('invalid token'));
        $controller->expects($this->once())->method('addError')->with('CSRFトークンが無効です。', 'admin');
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $response = $controller->revokeOAuthConnection(Request::create(
            '/admin-dev/ai-chat-assistant/oauth/revoke',
            'POST',
            ['id' => '7']
        ));

        $this->assertSame(302, $response->getStatusCode());
    }

    public function testRevokeOAuthConnectionReportsUnknownId(): void
    {
        $repository = $this->createMock(McpOAuthRepository::class);
        $repository->method('revokeById')->willReturn(0);

        $controller = $this->createController();
        $this->injectOAuthRepository($controller, $repository);
        $controller->method('isTokenValid')->willReturn(true);
        $controller->expects($this->once())->method('addError')->with('接続が見つかりませんでした。', 'admin');
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $response = $controller->revokeOAuthConnection(Request::create(
            '/admin-dev/ai-chat-assistant/oauth/revoke',
            'POST',
            ['id' => '999']
        ));

        $this->assertSame(302, $response->getStatusCode());
    }

    private function injectOAuthRepository(DashboardController $controller, McpOAuthRepository $repository): void
    {
        $ref = new \ReflectionProperty(DashboardController::class, 'mcpOAuthRepository');
        $ref->setAccessible(true);
        $ref->setValue($controller, $repository);
    }

    // ================================================================
    //  注文ツールの支払方法（計画 T-04b の 3・4）
    // ================================================================

    public function testSettingsPassesOrderPaymentChoicesAndSavedId(): void
    {
        $config = (new Config())->setMcpOrderPaymentId(4);
        $this->configRepository->method('findOneBy')->willReturn($config);

        $controller = $this->createController();
        $this->injectOrderPaymentSettings($controller, $this->orderPaymentSettings([
            3 => '銀行振込',
            4 => '代金引換',
        ]));
        $controller->method('render')->willReturnCallback(function (string $template, array $params) {
            $this->assertSame(
                [['id' => 3, 'label' => '銀行振込'], ['id' => 4, 'label' => '代金引換']],
                $params['order_payment_options']['choices']
            );
            $this->assertSame(4, $params['order_payment_selected'], '保存済みの ID を選択状態にする');

            return new Response('rendered');
        });

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSettingsSelectsDefaultOnlyWhenNothingIsSaved(): void
    {
        $this->configRepository->method('findOneBy')->willReturn(new Config());

        $controller = $this->createController();
        $this->injectOrderPaymentSettings($controller, $this->orderPaymentSettings([
            3 => '銀行振込',
            4 => '代金引換',
        ]));
        $controller->method('render')->willReturnCallback(function (string $template, array $params) {
            $this->assertSame(3, $params['order_payment_options']['default']);
            // 未設定のあいだは「未選択」で描く。候補はヒント文だけに出す
            // （保存していない値を選択済みに見せると、外したつもりが戻る）。
            $this->assertNull($params['order_payment_selected'], '未設定は未選択で描く');
            $this->assertSame('銀行振込', $params['order_payment_suggestion'], '候補はヒントとして出す');

            return new Response('rendered');
        });

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));
    }

    public function testSettingsSelectsNothingWhenBankTransferIsAmbiguous(): void
    {
        $this->configRepository->method('findOneBy')->willReturn(new Config());

        $controller = $this->createController();
        $this->injectOrderPaymentSettings($controller, $this->orderPaymentSettings([
            1 => '郵便振替',
            4 => '代金引換',
        ]));
        $controller->method('render')->willReturnCallback(function (string $template, array $params) {
            $this->assertNull($params['order_payment_options']['default'], '該当 0 件なら未選択');
            $this->assertNull($params['order_payment_selected']);
            $this->assertNull($params['order_payment_suggestion']);

            return new Response('rendered');
        });

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));
    }

    public function testSettingsKeepsChoicesEmptyWhenPaymentsCannotBeLoaded(): void
    {
        $this->configRepository->method('findOneBy')->willReturn(new Config());

        $deliveryRepository = $this->createMock(DeliveryRepository::class);
        $deliveryRepository->method('findBy')->willThrowException(new \RuntimeException('table missing'));
        $settings = new OrderPaymentSettings(
            $this->createMock(PaymentRepository::class),
            $deliveryRepository
        );

        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('warning');

        $controller = $this->createController();
        $this->injectOrderPaymentSettings($controller, $settings);
        $this->injectLogger($controller, $logger);
        $controller->method('render')->willReturnCallback(function (string $template, array $params) {
            $this->assertSame([], $params['order_payment_options']['choices']);
            $this->assertNull($params['order_payment_selected']);

            return new Response('rendered');
        });

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));

        $this->assertSame(200, $response->getStatusCode(), '支払方法が引けなくても画面は出す');
    }

    public function testSettingsPostSavesAllowedOrderPaymentId(): void
    {
        $config = new Config();
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $this->injectOrderPaymentSettings($controller, $this->orderPaymentSettings([
            3 => '銀行振込',
            4 => '代金引換',
        ]));
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_order_payment_id' => '4',
        ]));

        $this->assertSame(4, $config->getMcpOrderPaymentId());
    }

    public function testSettingsPostRejectsOrderPaymentIdOutsideTheChoices(): void
    {
        $config = (new Config())->setMcpOrderPaymentId(3);
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->never())->method('flush');

        $controller = $this->createController();
        $this->injectOrderPaymentSettings($controller, $this->orderPaymentSettings([3 => '銀行振込']));
        $controller->method('isTokenValid')->willReturn(true);
        $controller->expects($this->once())
            ->method('addError')
            ->with('注文ツールの支払方法の選択が不正です。', 'admin');
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_order_payment_id' => '999',
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame(3, $config->getMcpOrderPaymentId(), '不正な値では既存値を保つ');
    }

    public function testSettingsPostRejectsNonNumericOrderPaymentId(): void
    {
        $config = (new Config())->setMcpOrderPaymentId(3);
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->never())->method('flush');

        $controller = $this->createController();
        $this->injectOrderPaymentSettings($controller, $this->orderPaymentSettings([3 => '銀行振込']));
        $controller->method('isTokenValid')->willReturn(true);
        $controller->expects($this->once())->method('addError');
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_order_payment_id' => '3 OR 1=1',
        ]));

        $this->assertSame(3, $config->getMcpOrderPaymentId());
    }

    public function testSettingsPostClearsOrderPaymentId(): void
    {
        $config = (new Config())->setMcpOrderPaymentId(3);
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $this->injectOrderPaymentSettings($controller, $this->orderPaymentSettings([3 => '銀行振込']));
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_order_payment_id' => '',
        ]));

        $this->assertNull($config->getMcpOrderPaymentId(), '空文字は未設定（注文ツールを閉じる）');
    }

    // ================================================================
    //  MCP の商品除外設定（#41・G11）
    // ================================================================

    public function testSettingsPassesExcludedCategoryOptionsAndSelection(): void
    {
        $config = (new Config())->setMcpExcludedCategoryIds([2]);
        $this->configRepository->method('findOneBy')->willReturn($config);

        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $connection->executeStatement('CREATE TABLE dtb_category (id INTEGER PRIMARY KEY, category_name VARCHAR(255) NOT NULL, sort_no INTEGER NOT NULL DEFAULT 0)');
        $connection->insert('dtb_category', ['id' => 1, 'category_name' => '食品', 'sort_no' => 1]);
        $connection->insert('dtb_category', ['id' => 2, 'category_name' => '飲料', 'sort_no' => 2]);
        $this->entityManager->method('getConnection')->willReturn($connection);

        $controller = $this->createController();
        $this->injectProductExclusionPolicy(
            $controller,
            new ProductExclusionPolicy($this->createMock(ConfigRepository::class))
        );
        $controller->method('render')->willReturnCallback(function (string $template, array $params) {
            $this->assertSame([
                ['id' => 1, 'name' => '食品'],
                ['id' => 2, 'name' => '飲料'],
            ], $params['excluded_category_options']);
            $this->assertSame([2], $params['excluded_category_selected']);

            return new Response('rendered');
        });

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSettingsKeepsExcludedCategoryOptionsEmptyWhenDatabaseUnavailable(): void
    {
        $this->configRepository->method('findOneBy')->willReturn(new Config());
        $this->entityManager->method('getConnection')->willThrowException(new \RuntimeException('table missing'));

        $controller = $this->createController();
        $this->injectProductExclusionPolicy(
            $controller,
            new ProductExclusionPolicy($this->createMock(ConfigRepository::class))
        );
        $logger = $this->createMock(\Psr\Log\LoggerInterface::class);
        $logger->expects($this->once())->method('warning');
        $this->injectLogger($controller, $logger);
        $controller->method('render')->willReturnCallback(function (string $template, array $params) {
            $this->assertSame([], $params['excluded_category_options']);
            $this->assertSame([], $params['excluded_category_selected']);

            return new Response('rendered');
        });

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'GET'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testSettingsPostSavesExcludedCategoriesAndDownloadFlag(): void
    {
        $config = new Config();
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_excluded_category_ids' => ['3', '2', '2', 'bad'],
            'mcp_exclude_download_products' => '1',
        ]));

        $this->assertSame([2, 3], $config->getMcpExcludedCategoryIds());
        $this->assertSame(1, $config->getMcpExcludeDownloadProducts());
    }

    public function testSettingsPostClearsExcludedCategoriesAndUnchecksDownloadFlag(): void
    {
        $config = (new Config())
            ->setMcpExcludedCategoryIds([2])
            ->setMcpExcludeDownloadProducts(1);
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', []));

        $this->assertSame([], $config->getMcpExcludedCategoryIds());
        $this->assertSame(0, $config->getMcpExcludeDownloadProducts());
    }

    public function testSettingsPostRejectsNonScalarExcludedCategory(): void
    {
        $config = (new Config())->setMcpExcludedCategoryIds([2]);
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->never())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->expects($this->once())
            ->method('addError')
            ->with('除外カテゴリの指定が不正です。', 'admin');
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $response = $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_excluded_category_ids' => [['nested']],
        ]));

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame([2], $config->getMcpExcludedCategoryIds(), '不正な値では既存値を保つ');
    }

    // ================================================================
    //  MCP の公開設定と規約確認
    // ================================================================

    /**
     * チェックありは 1。停止中／未確認の店舗はここで 0 になり、
     * McpAvailability と Discovery の termsAcknowledged に反映される。
     */
    public function testSettingsPostSavesMcpEnabledAndTermsAcknowledged(): void
    {
        // 既定は「有効・未確認」。チェックで確認済みになることを確かめる。
        $config = new Config();
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'mcp_enabled' => '1',
            'mcp_terms_acknowledged' => '1',
        ]));

        $this->assertSame(1, $config->getMcpEnabled());
        $this->assertSame(1, $config->getMcpTermsAcknowledged());
    }

    /**
     * チェックが外れていれば 0。フォーム送信の有無だけで決まり、
     * 「未送信だから維持」のような暗黙の保持はしない（外したのに有効のままを防ぐ）。
     */
    public function testSettingsPostUnchecksMcpEnabledAndTermsAcknowledged(): void
    {
        $config = (new Config())
            ->setMcpEnabled(1)
            ->setMcpTermsAcknowledged(1);
        $this->configRepository->method('findOneBy')->willReturn($config);
        $this->entityManager->expects($this->once())->method('flush');

        $controller = $this->createController();
        $controller->method('isTokenValid')->willReturn(true);
        $controller->method('addSuccess')->willReturn(null);
        $controller->method('redirectToRoute')->willReturn(new RedirectResponse('/settings', 302));

        $controller->settings(Request::create('/admin-dev/ai-chat-assistant/settings', 'POST', [
            'is_enabled' => '1',
        ]));

        $this->assertSame(0, $config->getMcpEnabled());
        $this->assertSame(0, $config->getMcpTermsAcknowledged());
    }

    private function injectProductExclusionPolicy(
        DashboardController $controller,
        ProductExclusionPolicy $policy
    ): void {
        $ref = new \ReflectionProperty(DashboardController::class, 'productExclusionPolicy');
        $ref->setAccessible(true);
        $ref->setValue($controller, $policy);
    }

    /**
     * 実際の OrderPaymentSettings に、スタブのリポジトリを組み合わせる。
     *
     * サービスは final なのでモックできない。振る舞いをモックすると
     * 「候補が Cash だけか」「初期選択の条件」を検証できなくなるため、本物を使う。
     *
     * @param array<int, string> $payments 支払方法 ID => 表示名
     */
    private function orderPaymentSettings(array $payments): OrderPaymentSettings
    {
        $allowed = [];
        foreach ($payments as $id => $label) {
            $payment = $this->createMock(Payment::class);
            $payment->method('getId')->willReturn($id);
            $payment->method('getMethod')->willReturn($label);
            $payment->method('isVisible')->willReturn(true);
            $payment->method('getMethodClass')->willReturn(OrderPaymentResolver::CASH_METHOD_CLASS);
            $allowed[] = $payment;
        }

        $paymentRepository = $this->createMock(PaymentRepository::class);
        $paymentRepository->method('findPayments')->willReturn($allowed);

        $deliveryRepository = $this->createMock(DeliveryRepository::class);
        $deliveryRepository->method('findBy')->willReturn([$this->createMock(Delivery::class)]);

        return new OrderPaymentSettings($paymentRepository, $deliveryRepository);
    }

    private function injectOrderPaymentSettings(DashboardController $controller, OrderPaymentSettings $settings): void
    {
        $ref = new \ReflectionProperty(DashboardController::class, 'orderPaymentSettings');
        $ref->setAccessible(true);
        $ref->setValue($controller, $settings);
    }

    private function injectLogger(DashboardController $controller, \Psr\Log\LoggerInterface $logger): void
    {
        $ref = new \ReflectionProperty(DashboardController::class, 'logger');
        $ref->setAccessible(true);
        $ref->setValue($controller, $logger);
    }

    private function buildDashboardControllerMock($chatLogRepo, $syncService, $logger): DashboardController
    {
        $mock = $this->getMockBuilder(DashboardController::class)
            ->setConstructorArgs([null, null, $chatLogRepo, $syncService, $logger])
            ->onlyMethods(['render'])
            ->getMock();
        $mock->setEntityManager($this->entityManager);
        $mock->method('render')->willReturn(new Response('ok'));

        return $mock;
    }

    private function injectSyncService(DashboardController $controller, $syncService): void
    {
        $ref = new \ReflectionProperty(DashboardController::class, 'syncService');
        $ref->setAccessible(true);
        $ref->setValue($controller, $syncService);
    }
}
