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

namespace Plugin\AiChatAssistant42\Tests\Unit\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Controller\Api\ChatApiController;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ChatLogRepository;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\AiAgentFactory;
use Plugin\AiChatAssistant42\Service\AiAgentInterface;
use Plugin\AiChatAssistant42\Service\AiModelRegistry;
use Plugin\AiChatAssistant42\Service\ApiKeyEncryptor;
use Plugin\AiChatAssistant42\Service\ChatFlowService;
use Plugin\AiChatAssistant42\Service\ChatLogger;
use Plugin\AiChatAssistant42\Service\EmailHashService;
use Plugin\AiChatAssistant42\Service\EmailReplyService;
use Plugin\AiChatAssistant42\Service\NotificationService;
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;
use Plugin\AiChatAssistant42\Service\ProductToolExecutor;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Psr\Log\LoggerInterface;
use Psr\Log\Test\TestLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * ChatApiController の HTTP 振る舞いを検証する。
 *
 * 判定順（無効 403 → レート制限 429 → アクセス制限 → シナリオ即答 →
 * キー/モデル 400 → プロバイダ 500）を、ステータスコードとエラー種別で固定する。
 * 外部 HTTP は呼ばない（AiAgentFactory はモックで AiAgentInterface を返す）。
 * 併せてメール返信依頼の保存・通知・Mailer 障害時の 200 維持と、
 * 不正 session_id の UUID v4 再発行を確認する。
 */
class ChatApiControllerTest extends TestCase
{
    private const VALID_SESSION_ID = '11111111-1111-4111-8111-111111111111';
    private const VALID_EMAIL = 'user@example.com';
    private const UUID_V4_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    private AiAgentFactory $aiAgentFactory;
    private ProductRepository $productRepository;
    private ConfigRepository $configRepository;
    private ChatLogger $chatLogger;
    private AiModelRegistry $aiModelRegistry;
    private ChatLogRepository $chatLogRepository;
    private ChatFlowService $chatFlowService;
    private EmailReplyService $emailReplyService;
    private NotificationService $notificationService;
    private ApiKeyEncryptor $apiKeyEncryptor;
    private EmailHashService $emailHashService;
    private ProductToolExecutor $productToolExecutor;
    private Config $config;

    /** モデルの有効性（テストごとに差し替える） */
    private bool $modelValid = true;

    /** @var array{matched: bool, response?: string, response_type?: string} */
    private array $scenarioResult = ['matched' => false];

    private RateLimitService $rateLimitService;

    /** @var array{allowed: bool, reason?: string} checkAccessRules の戻り値 */
    private array $accessResult = ['allowed' => true];

    /** @var array<int, array{0: string, 1: string}> checkAccessRules の呼び出し記録 */
    private array $accessRuleCalls = [];

    /** @var array<int, string> matchScenario の呼び出し記録 */
    private array $scenarioCalls = [];

    /** @var array<int, array{0: string, 1: string}> isValidModel の呼び出し記録 */
    private array $modelValidCalls = [];

    /** @var array<int, array{0: string, 1: string, 2: string, 3: int, 4: string}> create の呼び出し記録 */
    private array $factoryCalls = [];

    /** @var array<int, string> EmailHashService::hash の呼び出し記録 */
    private array $hashCalls = [];

    /** @var array<int, string> EmailHashService::encrypt の呼び出し記録 */
    private array $encryptCalls = [];

    protected function setUp(): void
    {
        $this->aiAgentFactory = $this->createMock(AiAgentFactory::class);

        $this->productRepository = $this->createMock(ProductRepository::class);
        $this->productRepository->method('getToolDefinitions')->willReturn(ProductToolDefinition::all());
        // ツール実行は実装クラスを使う（モックにすると不具合 D4 の委譲を検証できない）
        $this->productToolExecutor = new ProductToolExecutor($this->productRepository);

        $this->chatLogger = $this->createMock(ChatLogger::class);
        $this->chatLogger->method('fetchSessionHistory')->willReturn([]);

        $this->aiModelRegistry = $this->createMock(AiModelRegistry::class);
        $this->aiModelRegistry->method('isValidModel')
            ->willReturnCallback(function (string $provider, string $model): bool {
                $this->modelValidCalls[] = [$provider, $model];

                return $this->modelValid;
            });

        $this->chatLogRepository = $this->createMock(ChatLogRepository::class);
        $this->rateLimitService = new RateLimitService(new ArrayAdapter());

        $this->chatFlowService = $this->createMock(ChatFlowService::class);
        $this->chatFlowService->method('checkAccessRules')
            ->willReturnCallback(function (string $sessionId, string $message = ''): array {
                $this->accessRuleCalls[] = [$sessionId, $message];

                return $this->accessResult;
            });
        $this->chatFlowService->method('matchScenario')
            ->willReturnCallback(function (string $message): array {
                $this->scenarioCalls[] = $message;

                return $this->scenarioResult;
            });
        $this->chatFlowService->method('buildSystemPrompt')->willReturn('システムプロンプト');

        $this->emailReplyService = $this->createMock(EmailReplyService::class);
        $this->notificationService = $this->createMock(NotificationService::class);

        $this->apiKeyEncryptor = $this->createMock(ApiKeyEncryptor::class);
        $this->apiKeyEncryptor->method('decrypt')->willReturn('sk-test-dummy');
        $this->apiKeyEncryptor->method('isEncrypted')->willReturn(false);

        $this->emailHashService = $this->createMock(EmailHashService::class);
        $this->emailHashService->method('hash')->willReturnCallback(function (string $email): string {
            $this->hashCalls[] = $email;

            return 'hashed-email';
        });
        $this->emailHashService->method('encrypt')->willReturnCallback(function (string $email): string {
            $this->encryptCalls[] = $email;

            return 'encrypted-email';
        });

        $this->config = new Config();
        $this->config->setIsEnabled(1);
        $this->config->setProvider('openai');
        $this->config->setModel('gpt-4o');
        $this->config->setApiKeyOpenai('sk-test-encrypted');
        $this->config->setRateLimitPerMinute(30);

        $this->configRepository = $this->createMock(ConfigRepository::class);
        $this->configRepository->method('get')->willReturnCallback(fn (): ?Config => $this->config);
    }

    // ================================================================
    //  Helper
    // ================================================================

    private function createController(
        ?LoggerInterface $logger = null,
        ?RateLimitService $rateLimitService = null,
        ?AiModelRegistry $aiModelRegistry = null
    ): ChatApiController {
        return new ChatApiController(
            $this->aiAgentFactory,
            $this->productRepository,
            $this->configRepository,
            $this->chatLogger,
            $aiModelRegistry ?? $this->aiModelRegistry,
            $this->createMock(EntityManagerInterface::class),
            $this->chatFlowService,
            $this->emailReplyService,
            $this->notificationService,
            $this->apiKeyEncryptor,
            $logger ?? $this->createMock(LoggerInterface::class),
            $this->productToolExecutor,
            $this->chatLogRepository,
            $this->emailHashService,
            null,
            $rateLimitService ?? $this->rateLimitService
        );
    }

    /**
     * チャットの session バケットを上限まで使い切る（chat は session N/分）。
     */
    private function exhaustChatSession(int $limit): void
    {
        for ($i = 0; $i < $limit; $i++) {
            $this->rateLimitService->consume('chat.session.' . self::VALID_SESSION_ID, $limit, 60);
        }
    }

    /**
     * チャットの IP バケットを上限まで使い切る（chat は IP 2N/分）。
     */
    private function exhaustChatIp(int $limit): void
    {
        for ($i = 0; $i < $limit; $i++) {
            $this->rateLimitService->consume('chat.ip.127.0.0.1', $limit, 60);
        }
    }

    /**
     * JSON ボディ付きの POST リクエストを組み立てる。
     *
     * @param array<string, mixed> $body
     */
    private function jsonRequest(string $path, array $body): Request
    {
        return Request::create(
            $path,
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($body, JSON_UNESCAPED_UNICODE)
        );
    }

    /** チャット API を呼ぶ。 */
    private function chat(Request $request): JsonResponse
    {
        return $this->createController()->chat($request);
    }

    /** メール返信依頼 API を呼ぶ。 */
    private function emailReply(Request $request): JsonResponse
    {
        return $this->createController()->emailReplyRequest($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(JsonResponse $response): array
    {
        $body = json_decode((string) $response->getContent(), true);
        self::assertIsArray($body);

        return $body;
    }

    /**
     * AI エージェントが正常な結果を返すよう仕組む。
     *
     * create() の引数は $this->factoryCalls に記録し、呼び出し内容をテストで検証できるようにする。
     *
     * @param array{reply: string, tools_used: array<int, string>} $result
     */
    private function stubAgentReply(array $result): void
    {
        $this->stubAgentCallback(static fn (): array => $result);
    }

    /**
     * AI エージェントの chat() の振る舞いをコールバックで差し替える。
     *
     * `chat()` の引数（ツール実行クロージャを含む）を受け取れるため、
     * ツール実行経路の検証に使う。
     *
     * @param callable(array, callable, array): array $chat `chat($message, $tools, $toolExecutor, $history)`
     */
    private function stubAgentCallback(callable $chat): void
    {
        $agent = $this->createMock(AiAgentInterface::class);
        $agent->method('chat')->willReturnCallback(
            static function (string $message, array $tools, callable $toolExecutor, array $history = []) use ($chat): array {
                return $chat($message, $tools, $toolExecutor, $history);
            }
        );
        $this->aiAgentFactory->method('create')->willReturnCallback(
            function (
                string $provider,
                string $apiKey,
                string $model,
                int $maxTokens = 4096,
                string $systemPrompt = ''
            ) use ($agent): AiAgentInterface {
                $this->factoryCalls[] = [$provider, $apiKey, $model, $maxTokens, $systemPrompt];

                return $agent;
            }
        );
    }

    /**
     * AI エージェントの呼び出しが例外になるよう仕組む。
     */
    private function stubAgentFailure(\Throwable $error): void
    {
        $agent = $this->createMock(AiAgentInterface::class);
        $agent->method('chat')->willThrowException($error);
        $this->aiAgentFactory->method('create')->willReturnCallback(
            function (
                string $provider,
                string $apiKey,
                string $model,
                int $maxTokens = 4096,
                string $systemPrompt = ''
            ) use ($agent): AiAgentInterface {
                $this->factoryCalls[] = [$provider, $apiKey, $model, $maxTokens, $systemPrompt];

                return $agent;
            }
        );
    }

    // ================================================================
    //  S13 無効設定・API キー未設定・無効モデル
    // ================================================================

    public function testDisabledConfigReturns403(): void
    {
        $this->config->setIsEnabled(0);

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', ['message' => 'こんにちは']));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('無効', $this->decode($response)['error']);
    }

    public function testMissingApiKeyReturns400(): void
    {
        $this->config->setApiKeyOpenai(null);

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', ['message' => 'こんにちは']));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('API キー', $this->decode($response)['error']);
    }

    public function testInvalidModelReturns400(): void
    {
        $this->modelValid = false;
        $this->aiAgentFactory->expects(self::never())->method('create');

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', ['message' => 'こんにちは']));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('利用できません', $this->decode($response)['error']);
    }

    /**
     * 同梱の ai_models.json を読む実レジストリを返す。
     */
    private function bundledRegistry(): AiModelRegistry
    {
        $candidates = [
            dirname(__DIR__, 6) . '/app/Plugin/AiChatAssistant42/Resource/config/ai_models.json',
            dirname(__DIR__, 4) . '/Resource/config/ai_models.json',
            dirname(__DIR__, 3) . '/Resource/config/ai_models.json',
        ];
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return new AiModelRegistry($candidate);
            }
        }

        self::fail('ai_models.json が見つからない');
    }

    public function testNewGenerationModelsPassRealRegistryValidation(): void
    {
        $registry = $this->bundledRegistry();
        $this->stubAgentReply(['reply' => 'ok', 'tools_used' => []]);
        $this->config->setApiKeyOpenai('sk-test-openai');
        $this->config->setApiKeyAnthropic('sk-test-anthropic');
        $this->config->setApiKeyGemini('sk-test-gemini');

        $cases = [
            'openai' => 'gpt-6-luna',
            'anthropic' => 'claude-sonnet-5-6',
            'gemini' => 'gemini-4-neon',
        ];

        try {
            foreach ($cases as $provider => $model) {
                $this->config->setProvider($provider);
                $this->config->setModel($model);

                $response = $this->createController(null, null, $registry)
                    ->chat($this->jsonRequest('/ai-chat-assistant/chat', ['message' => 'こんにちは']));

                self::assertSame(200, $response->getStatusCode(), "{$provider}/{$model} は 200 であるべき");
                self::assertTrue($this->decode($response)['success']);
            }
        } finally {
            $this->config->setProvider('openai');
            $this->config->setModel('gpt-4o');
        }
    }

    public function testRemovedModelIsRejectedByRealRegistry(): void
    {
        // 廃止（404）の gemini-4-argon は同梱一覧に無いため 400 になる
        $registry = $this->bundledRegistry();
        $this->config->setProvider('gemini');
        $this->config->setModel('gemini-4-argon');
        $this->config->setApiKeyGemini('sk-test-gemini');
        $this->aiAgentFactory->expects(self::never())->method('create');

        $response = $this->createController(null, null, $registry)
            ->chat($this->jsonRequest('/ai-chat-assistant/chat', ['message' => 'こんにちは']));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('利用できません', $this->decode($response)['error']);
    }

    public function testAccessRuleBlockReturns403(): void
    {
        $this->accessResult = ['allowed' => false, 'reason' => 'IP アドレスがブロックされています。'];
        $this->aiAgentFactory->expects(self::never())->method('create');

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(403, $response->getStatusCode());
        self::assertSame('IP アドレスがブロックされています。', $this->decode($response)['error']);
        self::assertSame(
            [[self::VALID_SESSION_ID, 'こんにちは']],
            $this->accessRuleCalls,
            'アクセス判定には正規化済み session_id と本文が渡る'
        );
    }

    // ================================================================
    //  S13 レート制限（session / IP）
    // ================================================================

    public function testSessionRateLimitReturns429(): void
    {
        $this->exhaustChatSession(30);
        $this->aiAgentFactory->expects(self::never())->method('create');

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('リクエスト数が多すぎます', $this->decode($response)['error']);
    }

    public function testSessionRateLimitMessageIsTagged(): void
    {
        $this->exhaustChatSession(30);

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('（session）', $this->decode($response)['error'], 'session 超過は session と分かるようにする');
    }

    public function testIpRateLimitReturns429(): void
    {
        $this->exhaustChatIp(60);
        $this->aiAgentFactory->expects(self::never())->method('create');

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('（ip）', $this->decode($response)['error']);
    }

    /**
     * IP 上限が session 上限の 2 倍（rate_limit_per_minute=30 なら 60）であることを
     * 境界で固定する。59 回消費済みなら 60 回目は通り、61 回目で拒否。
     */
    public function testIpRateLimitIsTwiceSessionLimit(): void
    {
        $this->stubAgentReply(['reply' => 'ok', 'tools_used' => []]);
        $this->exhaustChatIp(59);

        $allowed = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));
        self::assertSame(200, $allowed->getStatusCode(), 'IP 60 回目は通る');

        $blocked = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));
        self::assertSame(429, $blocked->getStatusCode(), 'IP 上限は session の 2 倍（61 回目で拒否）');
        self::assertStringContainsString('（ip）', $this->decode($blocked)['error']);
    }

    /**
     * レート制限は設定 rate_limit_per_minute の値 N を session 上限に使う（#25）。
     */
    public function testChatRateLimitUsesConfiguredLimit(): void
    {
        $this->config->setRateLimitPerMinute(2);
        $this->stubAgentReply(['reply' => 'ok', 'tools_used' => []]);

        for ($i = 0; $i < 2; $i++) {
            $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
                'message' => 'こんにちは',
                'session_id' => self::VALID_SESSION_ID,
            ]));
            self::assertSame(200, $response->getStatusCode(), ($i + 1) . ' 回目は通る');
        }

        $blocked = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));
        self::assertSame(429, $blocked->getStatusCode(), '3 回目は N=2 超過で拒否');
        self::assertStringContainsString('（session）', $this->decode($blocked)['error']);
    }

    /**
     * リミッタ障害時は warning を残してチャットを継続する（旧実装のフェイルセーフ）。
     */
    public function testRateLimitFailureDoesNotBreakChat(): void
    {
        $this->stubAgentReply(['reply' => 'ok', 'tools_used' => []]);
        $rateLimit = $this->createMock(RateLimitService::class);
        $rateLimit->method('consume')->willThrowException(new \RuntimeException('cache backend down'));
        $logger = new TestLogger();

        $response = $this->createController($logger, $rateLimit)->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(200, $response->getStatusCode(), 'リミッタ障害はレート制限スキップとして扱う');
        self::assertSame('ok', $this->decode($response)['reply']);
        $warnings = $logger->recordsByLevel['warning'] ?? [];
        self::assertCount(2, $warnings, 'session と IP の 2 件を warning に残す');
        self::assertStringContainsString('Session rate limit skipped', $warnings[0]['message']);
        self::assertStringContainsString('IP rate limit skipped', $warnings[1]['message']);
    }

    // ================================================================
    //  S13 ボディサイズ上限（#25）
    // ================================================================

    public function testOversizedChatBodyReturns413WithoutCallingAi(): void
    {
        $this->aiAgentFactory->expects(self::never())->method('create');
        $body = json_encode(['message' => 'こんにちは', 'session_id' => self::VALID_SESSION_ID]);
        $oversized = str_pad((string) $body, 32769, ' ');

        $response = $this->chat(Request::create(
            '/ai-chat-assistant/chat',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $oversized
        ));

        self::assertSame(413, $response->getStatusCode());
        self::assertFalse($this->decode($response)['success']);
        self::assertStringContainsString('大きすぎます', $this->decode($response)['error']);
    }

    public function testOversizedEmailReplyBodyReturns413(): void
    {
        $this->chatLogRepository->expects(self::never())->method('updateEmailReplyAddressHashed');
        $body = json_encode(['session_id' => self::VALID_SESSION_ID, 'email' => self::VALID_EMAIL]);
        $oversized = str_pad((string) $body, 32769, ' ');

        $response = $this->emailReply(Request::create(
            '/ai-chat-assistant/email-reply-request',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $oversized
        ));

        self::assertSame(413, $response->getStatusCode());
        self::assertStringContainsString('大きすぎます', $this->decode($response)['error']);
    }

    public function testOversizedFeedbackBodyReturns413(): void
    {
        $body = json_encode(['session_id' => self::VALID_SESSION_ID, 'feedback' => 'positive']);
        $oversized = str_pad((string) $body, 32769, ' ');

        $response = $this->createController()->feedback(Request::create(
            '/ai-chat-assistant/feedback',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $oversized
        ));

        self::assertSame(413, $response->getStatusCode());
        self::assertStringContainsString('大きすぎます', $this->decode($response)['error']);
    }

    /**
     * JSON ボディが上限ちょうど（32 KiB）なら通常の処理へ進む。
     */
    public function testBodyAtSizeLimitIsStillAccepted(): void
    {
        $this->scenarioResult = ['matched' => true, 'response' => '定型応答', 'response_type' => 'text'];
        $body = (string) json_encode(['message' => '返品について', 'session_id' => self::VALID_SESSION_ID]);
        $padded = str_pad($body, 32768, ' ');

        $response = $this->chat(Request::create(
            '/ai-chat-assistant/chat',
            'POST',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            $padded
        ));

        self::assertSame(200, $response->getStatusCode());
    }

    public function testFeedbackRateLimitReturns429(): void
    {
        for ($i = 0; $i < RateLimitService::LIMITS['feedback']; $i++) {
            $this->rateLimitService->enforce('ip.127.0.0.1', 'feedback');
        }

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getRepository');
        $controller = new ChatApiController(
            $this->aiAgentFactory,
            $this->productRepository,
            $this->configRepository,
            $this->chatLogger,
            $this->aiModelRegistry,
            $em,
            $this->chatFlowService,
            $this->emailReplyService,
            $this->notificationService,
            $this->apiKeyEncryptor,
            $this->createMock(LoggerInterface::class),
            $this->productToolExecutor,
            $this->chatLogRepository,
            $this->emailHashService,
            null,
            $this->rateLimitService
        );

        $response = $controller->feedback($this->jsonRequest('/ai-chat-assistant/feedback', [
            'session_id' => self::VALID_SESSION_ID,
            'feedback' => 'positive',
        ]));

        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('リクエスト数が多すぎます', $this->decode($response)['error']);
    }

    // ================================================================
    //  CSRF 方針（#36）: 公開 API は CSRF トークンを要求しない
    // ================================================================

    public function testChatDoesNotRequireCsrfToken(): void
    {
        $this->stubAgentReply(['reply' => 'ok', 'tools_used' => []]);

        // CSRF トークンなし（_token もヘッダも無し）でも通常どおり処理する
        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));
        self::assertSame(200, $response->getStatusCode());

        // 偽の CSRF ヘッダを付けても無視して処理する（検証しない方針）
        $request = Request::create(
            '/ai-chat-assistant/chat',
            'POST',
            [],
            [],
            [],
            [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_ECCUBE_CSRF_TOKEN' => 'not-a-real-token',
            ],
            (string) json_encode([
                'message' => 'こんにちは',
                'session_id' => self::VALID_SESSION_ID,
            ])
        );
        $withBogusHeader = $this->chat($request);
        self::assertSame(200, $withBogusHeader->getStatusCode());
    }

    // ================================================================
    //  S13 プロバイダ障害
    // ================================================================

    public function testProviderFailureReturns500AndLogsError(): void
    {
        $this->stubAgentFailure(new \RuntimeException('OpenAI API request failed: 500'));

        $this->chatLogger->expects(self::once())
            ->method('log')
            ->with($this->callback(static function (array $data): bool {
                return isset($data['error_message'])
                    && str_contains((string) $data['error_message'], 'OpenAI API request failed: 500');
            }));

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('AI 応答の生成中にエラーが発生しました', $this->decode($response)['error']);
    }

    // ================================================================
    //  入力検証
    // ================================================================

    public function testMissingMessageReturns400(): void
    {
        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', []));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('message', $this->decode($response)['error']);
    }

    public function testTooLongMessageReturns400(): void
    {
        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => str_repeat('あ', 2001),
        ]));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('message は 2000 文字以内', $this->decode($response)['error']);
    }

    /**
     * 文字列 "0" は有効なメッセージとして受け付ける。
     *
     * 旧実装は empty() で判定しており、`"0"` を未入力扱いにして 400 を返していた
     * （不具合 D1）。
     */
    public function testZeroStringMessageIsAccepted(): void
    {
        $received = null;
        $this->stubAgentCallback(function (string $message) use (&$received): array {
            $received = $message;

            return ['reply' => 'ok', 'tools_used' => []];
        });

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => '0',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('0', $received, '文字列 "0" はそのまま AI へ渡す');
    }

    // ================================================================
    //  S10 シナリオ即答（プロバイダを呼ばない）
    // ================================================================

    public function testScenarioMatchShortCircuitsProvider(): void
    {
        $this->scenarioResult = ['matched' => true, 'response' => '定型応答', 'response_type' => 'text'];
        $this->aiAgentFactory->expects(self::never())->method('create');
        $this->chatLogger->expects(self::once())->method('log');

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => '返品について',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertSame('定型応答', $body['reply']);
        self::assertSame([], $body['tools_used']);
        self::assertSame('text', $body['response_type'], 'シナリオの response_type を応答に含める（追加のみの後方互換）');
    }

    /**
     * シナリオの response_type（例: carousel）をそのまま返す。
     *
     * 旧実装は reply と tools_used しか返しておらず、ウィジェットが
     * 定型応答の表示形式を判定できなかった（不具合 D3）。
     */
    public function testScenarioMatchReturnsScenarioResponseType(): void
    {
        $this->scenarioResult = ['matched' => true, 'response' => '商品一覧', 'response_type' => 'carousel'];
        $this->aiAgentFactory->expects(self::never())->method('create');

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'おすすめは？',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame('carousel', $this->decode($response)['response_type']);
    }

    // ================================================================
    //  S1 正常系
    // ================================================================

    public function testSuccessfulChatReturnsReplyAndToolsUsed(): void
    {
        $this->stubAgentReply([
            'reply' => '候補は A です',
            'tools_used' => ['search_products'],
            'token_input' => 10,
            'token_output' => 5,
        ]);

        $logged = null;
        $this->chatLogger->expects(self::once())
            ->method('log')
            ->willReturnCallback(static function (array $data) use (&$logged): void {
                $logged = $data;
            });

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'おすすめは？',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decode($response);
        self::assertSame('候補は A です', $body['reply']);
        self::assertSame(['search_products'], $body['tools_used']);

        // 共同作業者への引数（正規化済み session_id と本文）
        self::assertSame([[self::VALID_SESSION_ID, 'おすすめは？']], $this->accessRuleCalls);
        self::assertSame(['おすすめは？'], $this->scenarioCalls);
        self::assertSame([['openai', 'gpt-4o']], $this->modelValidCalls);
        self::assertSame(
            [['openai', 'sk-test-dummy', 'gpt-4o', 4096, 'システムプロンプト']],
            $this->factoryCalls,
            'エージェント生成には復号済みキー・設定モデル・max_tokens・システムプロンプトが渡る'
        );

        // ログ（結果の受け渡し）
        self::assertIsArray($logged);
        self::assertSame(self::VALID_SESSION_ID, $logged['session_id']);
        self::assertSame('候補は A です', $logged['assistant_reply']);
        self::assertSame(['search_products'], $logged['tools_used']);
        self::assertSame(10, $logged['token_input']);
        self::assertSame(5, $logged['token_output']);
    }

    /**
     * AI に渡すツール実行クロージャが ProductToolExecutor に委譲する。
     *
     * 旧実装は非推奨の `ProductRepository::executeTool()` を直接呼んでいた（不具合 D4）。
     * 委譲先が変わってもツール結果が AI にそのまま渡ることを固定する。
     */
    public function testToolExecutorIsDelegatedToProductToolExecutor(): void
    {
        $detail = ['id' => 7, 'name' => 'テスト商品', 'classes' => [], 'stock' => []];
        $this->productRepository->expects(self::once())
            ->method('getDetail')
            ->with(7)
            ->willReturn($detail);
        // 非推奨の直呼びが残っていないこと
        $this->productRepository->expects(self::never())->method('executeTool');

        $received = null;
        $this->stubAgentCallback(function (string $message, array $tools, callable $toolExecutor) use (&$received): array {
            $received = $toolExecutor('get_product_detail', ['product_id' => 7]);

            return ['reply' => '商品の詳細です', 'tools_used' => ['get_product_detail']];
        });

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => '7 番の商品は？',
            'session_id' => self::VALID_SESSION_ID,
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($detail, $received, 'ツール結果は加工されずに AI へ渡る');
        self::assertSame(['get_product_detail'], $this->decode($response)['tools_used']);
    }

    // ================================================================
    //  S12 メール返信依頼
    // ================================================================

    public function testEmailReplyRequestStoresHashedAddressAndNotifies(): void
    {
        $this->chatLogRepository->expects(self::once())
            ->method('updateEmailReplyAddressHashed')
            ->with(self::VALID_SESSION_ID, 'hashed-email', 'encrypted-email')
            ->willReturn(1);

        $this->emailReplyService->expects(self::once())
            ->method('sendBoth')
            ->with(self::VALID_SESSION_ID, self::VALID_EMAIL);

        $this->notificationService->expects(self::once())
            ->method('checkAndSend')
            ->with('email_reply_request', $this->callback(static function (array $context): bool {
                return ($context['session_id'] ?? null) === self::VALID_SESSION_ID
                    && ($context['email'] ?? null) === self::VALID_EMAIL;
            }));

        $response = $this->emailReply($this->jsonRequest('/ai-chat-assistant/email-reply-request', [
            'session_id' => self::VALID_SESSION_ID,
            'email' => self::VALID_EMAIL,
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('メールアドレスを記録しました', $this->decode($response)['message']);
        self::assertSame([self::VALID_EMAIL], $this->hashCalls, '平文メールではなく検証用にハッシュ化する対象が渡る');
        self::assertSame([self::VALID_EMAIL], $this->encryptCalls);
    }

    public function testEmailReplyRequestReturns404WhenNoLogMatches(): void
    {
        $this->chatLogRepository->method('updateEmailReplyAddressHashed')->willReturn(0);
        $this->emailReplyService->expects(self::never())->method('sendBoth');
        $this->notificationService->expects(self::never())->method('checkAndSend');

        $response = $this->emailReply($this->jsonRequest('/ai-chat-assistant/email-reply-request', [
            'session_id' => self::VALID_SESSION_ID,
            'email' => self::VALID_EMAIL,
        ]));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testEmailReplyRequestReturns400ForInvalidEmail(): void
    {
        $this->chatLogRepository->expects(self::never())->method('updateEmailReplyAddressHashed');

        $response = $this->emailReply($this->jsonRequest('/ai-chat-assistant/email-reply-request', [
            'session_id' => self::VALID_SESSION_ID,
            'email' => 'not-an-email',
        ]));

        self::assertSame(400, $response->getStatusCode());
    }

    public function testEmailReplyRateLimitReturns429(): void
    {
        // MAX_EMAIL_REPLY_PER_HOUR = 10。session バケットを使い切る
        for ($i = 0; $i < 10; $i++) {
            $this->rateLimitService->consume('email_reply.session.' . self::VALID_SESSION_ID, 10, 3600);
        }
        $this->chatLogRepository->expects(self::never())->method('updateEmailReplyAddressHashed');
        // 上限超過時は通知も送らない（レート制限より前に通知が走る退行を検知）
        $this->emailReplyService->expects(self::never())->method('sendBoth');
        $this->notificationService->expects(self::never())->method('checkAndSend');

        $response = $this->emailReply($this->jsonRequest('/ai-chat-assistant/email-reply-request', [
            'session_id' => self::VALID_SESSION_ID,
            'email' => self::VALID_EMAIL,
        ]));

        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('リクエスト数が多すぎます', $this->decode($response)['error']);
    }

    public function testEmailReplyIpRateLimitReturns429(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->rateLimitService->consume('email_reply.ip.127.0.0.1', 10, 3600);
        }
        $this->chatLogRepository->expects(self::never())->method('updateEmailReplyAddressHashed');
        $this->emailReplyService->expects(self::never())->method('sendBoth');

        $response = $this->emailReply($this->jsonRequest('/ai-chat-assistant/email-reply-request', [
            'session_id' => self::VALID_SESSION_ID,
            'email' => self::VALID_EMAIL,
        ]));

        self::assertSame(429, $response->getStatusCode());
        self::assertStringContainsString('リクエスト数が多すぎます', $this->decode($response)['error']);
    }

    public function testEmailReplySucceedsEvenWhenMailerFails(): void
    {
        $this->chatLogRepository->method('updateEmailReplyAddressHashed')->willReturn(1);
        $this->emailReplyService->expects(self::once())
            ->method('sendBoth')
            ->willThrowException(new TransportException('SMTP is not available'));
        $this->notificationService->expects(self::once())
            ->method('checkAndSend')
            ->with('email_reply_request', $this->isType('array'));

        $response = $this->emailReply($this->jsonRequest('/ai-chat-assistant/email-reply-request', [
            'session_id' => self::VALID_SESSION_ID,
            'email' => self::VALID_EMAIL,
        ]));

        self::assertSame(200, $response->getStatusCode(), 'Mailer が落ちても依頼自体は成功させる');
    }

    /**
     * メール送信・通知の失敗ログに生のメールアドレスを残さない（#39）。
     */
    public function testEmailReplyFailureLogsDoNotContainPlaintextEmail(): void
    {
        $this->chatLogRepository->method('updateEmailReplyAddressHashed')->willReturn(1);
        $this->emailReplyService->expects(self::once())
            ->method('sendBoth')
            ->willThrowException(new TransportException('550 mailbox ' . self::VALID_EMAIL . ' not found'));
        $this->notificationService->expects(self::once())
            ->method('checkAndSend')
            ->willThrowException(new \RuntimeException('LINE rejected ' . self::VALID_EMAIL));

        $logger = new \Psr\Log\Test\TestLogger();
        $response = $this->createController($logger)->emailReplyRequest(
            $this->jsonRequest('/ai-chat-assistant/email-reply-request', [
                'session_id' => self::VALID_SESSION_ID,
                'email' => self::VALID_EMAIL,
            ])
        );

        self::assertSame(200, $response->getStatusCode());

        $warnings = $logger->recordsByLevel['warning'] ?? [];
        self::assertCount(2, $warnings, 'メール送信と通知の 2 件が warning になる');
        foreach ($warnings as $record) {
            $flattened = $record['message'] . ' ' . json_encode($record['context'], JSON_UNESCAPED_UNICODE);
            self::assertStringNotContainsString(self::VALID_EMAIL, (string) $flattened);
            self::assertArrayHasKey('session_id', $record['context']);
        }
        self::assertSame('hashed-email', $warnings[0]['context']['email_hash']);
        self::assertArrayNotHasKey('email', $warnings[0]['context']);
    }

    // ================================================================
    //  エッジ: 不正 session_id は UUID v4 に再発行される
    // ================================================================

    public function testInvalidSessionIdIsRegenerated(): void
    {
        $this->stubAgentReply(['reply' => '了解しました', 'tools_used' => []]);

        $logged = null;
        $this->chatLogger->expects(self::once())
            ->method('log')
            ->willReturnCallback(static function (array $data) use (&$logged): void {
                $logged = $data;
            });

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => 'abc',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($logged);
        self::assertMatchesRegularExpression(self::UUID_V4_PATTERN, $logged['session_id']);
    }

    /**
     * ハイフンなし 32 hex はハイフン付き UUID に正規化される（後方互換）。
     */
    public function testSessionIdWithoutHyphensIsNormalized(): void
    {
        $this->stubAgentReply(['reply' => '了解しました', 'tools_used' => []]);

        $logged = null;
        $this->chatLogger->expects(self::once())
            ->method('log')
            ->willReturnCallback(static function (array $data) use (&$logged): void {
                $logged = $data;
            });

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => '11111111111141118111111111111111',
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('11111111-1111-4111-8111-111111111111', $logged['session_id']);
    }

    /**
     * version 1 の UUID は v4 ではないため、新規 v4 に再発行される。
     *
     * 旧実装の汎用 UUID フォールバック（normalizeSessionId）は version/variant を
     * 見ずに素通ししていた（不具合 E）。
     */
    public function testNonV4UuidIsRegenerated(): void
    {
        $this->stubAgentReply(['reply' => '了解しました', 'tools_used' => []]);

        $sent = '11111111-1111-1111-8111-111111111111';
        $logged = null;
        $this->chatLogger->expects(self::once())
            ->method('log')
            ->willReturnCallback(static function (array $data) use (&$logged): void {
                $logged = $data;
            });

        $response = $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => $sent,
        ]));

        self::assertSame(200, $response->getStatusCode());
        self::assertIsArray($logged);
        self::assertNotSame($sent, $logged['session_id'], 'v1 の UUID は再利用しない');
        self::assertMatchesRegularExpression(self::UUID_V4_PATTERN, $logged['session_id']);
    }

    /**
     * variant が v4 の許容値（8/9/a/b）でない UUID も再発行される。
     */
    public function testUuidWithWrongVariantIsRegenerated(): void
    {
        $this->stubAgentReply(['reply' => '了解しました', 'tools_used' => []]);

        $sent = '11111111-1111-4111-c111-111111111111';
        $logged = null;
        $this->chatLogger->expects(self::once())
            ->method('log')
            ->willReturnCallback(static function (array $data) use (&$logged): void {
                $logged = $data;
            });

        $this->chat($this->jsonRequest('/ai-chat-assistant/chat', [
            'message' => 'こんにちは',
            'session_id' => $sent,
        ]));

        self::assertIsArray($logged);
        self::assertNotSame($sent, $logged['session_id']);
        self::assertMatchesRegularExpression(self::UUID_V4_PATTERN, $logged['session_id']);
    }
}
