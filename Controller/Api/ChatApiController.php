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

namespace Plugin\AiChatAssistant42\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Controller\AbstractController;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Plugin\AiChatAssistant42\Entity\Feedback;
use Plugin\AiChatAssistant42\Repository\ChatLogRepository;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Repository\ProductRepository;
use Plugin\AiChatAssistant42\Service\AiAgentFactory;
use Plugin\AiChatAssistant42\Service\AiModelRegistry;
use Plugin\AiChatAssistant42\Service\ChatFlowService;
use Plugin\AiChatAssistant42\Service\ApiKeyEncryptor;
use Plugin\AiChatAssistant42\Service\ChatLogger;
use Plugin\AiChatAssistant42\Service\EmailHashService;
use Plugin\AiChatAssistant42\Service\EmailReplyService;
use Plugin\AiChatAssistant42\Service\NotificationService;
use Plugin\AiChatAssistant42\Service\PageContextService;
use Plugin\AiChatAssistant42\Service\ProductToolExecutor;
use Plugin\AiChatAssistant42\Service\RateLimitExceededException;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use DateTimeImmutable;

/**
 * AI チャットアシスタントのチャット API。
 *
 * ユーザーからのメッセージを受け取り、選択された AI プロバイダに
 * ツール呼び出しループを含めて委譲し、応答を返す。
 *
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class ChatApiController extends AbstractController
{
    private const MAX_MESSAGE_LENGTH = 2000;
    private const MAX_EMAIL_REPLY_PER_HOUR = 10;

    /**
     * JSON ボディのサイズ上限（バイト）。公開 API のため、極端に大きい入力を
     * パース前に弾く（#25）。message の 2000 文字上限とは別に、全体の大きさを縛る。
     */
    private const MAX_JSON_BODY_BYTES = 32768;

    private const RATE_LIMIT_WINDOW_SECONDS = 60;
    private const EMAIL_REPLY_WINDOW_SECONDS = 3600;

    /**
     * @SuppressWarnings(PHPMD.ExcessiveParameterList)
     */
    public function __construct(
        private AiAgentFactory $aiAgentFactory,
        private ProductRepository $productRepository,
        private ConfigRepository $configRepository,
        private ChatLogger $chatLogger,
        private AiModelRegistry $aiModelRegistry,
        EntityManagerInterface $entityManager,
        private ChatFlowService $chatFlowService,
        private EmailReplyService $emailReplyService,
        private NotificationService $notificationService,
        private ApiKeyEncryptor $apiKeyEncryptor,
        private LoggerInterface $logger,
        private ProductToolExecutor $productToolExecutor,
        private ?ChatLogRepository $chatLogRepository = null,
        private ?EmailHashService $emailHashService = null,
        private ?PageContextService $pageContextService = null,
        private ?RateLimitService $rateLimitService = null,
    ) {
        $this->entityManager = $entityManager;
    }

    private function getChatLogRepository(): ChatLogRepository
    {
        if ($this->chatLogRepository !== null) {
            return $this->chatLogRepository;
        }
        /** @var ChatLogRepository $repo */
        $repo = $this->entityManager->getRepository(\Plugin\AiChatAssistant42\Entity\ChatLog::class);

        return $repo;
    }

    private function getPageContextService(): PageContextService
    {
        if ($this->pageContextService !== null) {
            return $this->pageContextService;
        }

        return new PageContextService();
    }

    /**
     * チャットメッセージを処理し、AI 応答を返す。
     *
     * リクエストボディ (JSON):
     *   - message: string (必須) — ユーザー入力メッセージ
     *   - session_id: string (オプション) — クライアント生成のセッション ID
     *   - page_context: object (オプション) — 初回送信時の閲覧ページ情報
     *     {url?: string, title?: string, product_id?: int}
     *
     * @return JsonResponse
     */
    public function chat(Request $request): JsonResponse
    {
        // 0. JSON ボディのサイズ上限（#25）
        $oversized = $this->rejectOversizedBody($request);
        if ($oversized !== null) {
            return $oversized;
        }

        // 1. リクエストの検証とパース
        $parsed = $this->parseChatRequest($request);
        if ($parsed instanceof JsonResponse) {
            return $parsed;
        }

        $userMessage = $parsed['message'];
        $sessionId = $parsed['session_id'];
        $pageContext = $parsed['page_context'];

        // 2. 設定を取得し、有効かチェック
        $config = $this->configRepository->get();
        if ($config === null || !$config->getIsEnabled()) {
            return $this->json([
                'success' => false,
                'error' => 'AI チャットアシスタントが無効です。',
            ], 403);
        }

        // 3. セッション単位・IP 単位のレート制限を原子的リミッタで予約する（#25 / #26）
        $rateLimitResponse = $this->enforceRateLimit($request, $sessionId, $config->getRateLimitPerMinute());
        if ($rateLimitResponse !== null) {
            return $rateLimitResponse;
        }

        // 4. アクセス制限チェック（ユーザー入力も渡して block_keyword 判定）
        $accessCheck = $this->chatFlowService->checkAccessRules($sessionId, $userMessage);
        if (!$accessCheck['allowed']) {
            return $this->json([
                'success' => false,
                'error' => $accessCheck['reason'] ?? 'アクセスが制限されています。',
            ], 403);
        }

        // 5. シナリオマッチング
        $scenarioMatch = $this->chatFlowService->matchScenario($userMessage);
        if ($scenarioMatch['matched']) {
            $this->chatLogger->log([
                'session_id' => $sessionId,
                'provider' => $config->getProvider(),
                'model' => $config->getModel(),
                'user_message' => $userMessage,
                'assistant_reply' => $scenarioMatch['response'],
                'tools_used' => [],
                'response_time_ms' => 0,
            ]);

            return $this->json([
                'success' => true,
                'reply' => $scenarioMatch['response'],
                'tools_used' => [],
                // シナリオの response_type（text / carousel 等）をそのまま返す（追加のみの後方互換）
                'response_type' => $scenarioMatch['response_type'] ?? 'text',
            ]);
        }

        // 6. プロバイダに応じた API キーを選択
        $apiKey = $this->resolveApiKey($config);
        if ($apiKey === null) {
            return $this->json([
                'success' => false,
                'error' => sprintf('%s の API キーが設定されていません。', $config->getProvider()),
            ], 400);
        }

        // 6.5. モデルの有効性を検証
        if (!$this->aiModelRegistry->isValidModel($config->getProvider(), $config->getModel())) {
            return $this->json([
                'success' => false,
                'error' => sprintf(
                    '指定されたモデル「%s」はプロバイダ「%s」で利用できません。利用可能なモデルを確認してください。',
                    $config->getModel(),
                    $config->getProvider()
                ),
            ], 400);
        }

        // 7. チャットを実行して結果を返す（ナレッジをシステムプロンプトに統合）
        return $this->executeChatSession($userMessage, $sessionId, $config, $apiKey, $pageContext);
    }

    /**
     * チャットリクエストを解析し、バリデーションを行う。
     *
     * page_context は任意。不正な形式でも 400 にはせず無視する
     * （旧ウィジェットとの互換性のため）。
     *
     * @return array{message: string, session_id: string, page_context: array|null}|JsonResponse
     *         成功時は配列、バリデーション失敗時は JsonResponse
     */
    private function parseChatRequest(Request $request): array|JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        // empty() は "0" も空扱いするため、未設定・空文字を明示的に判定する
        $rawMessage = is_array($data) ? ($data['message'] ?? null) : null;
        if (!is_scalar($rawMessage) || (string) $rawMessage === '') {
            return $this->json([
                'success' => false,
                'error' => 'message フィールドは必須です。',
            ], 400);
        }

        $message = (string) $rawMessage;
        if (mb_strlen($message) > self::MAX_MESSAGE_LENGTH) {
            return $this->json([
                'success' => false,
                'error' => sprintf('message は %d 文字以内で入力してください。', self::MAX_MESSAGE_LENGTH),
            ], 400);
        }

        return [
            'message' => $message,
            'session_id' => $this->normalizeSessionId($data['session_id'] ?? null),
            'page_context' => $this->getPageContextService()->parse($data['page_context'] ?? null),
        ];
    }

    /**
     * session_id を正規化する（レート制限回避の防止）。
     *
     * クライアント生成の session_id は UUID v4 形式（36文字、ハイフン含む）のみ許容する。
     * 空または不正な形式の場合は 400 を返さず、サーバー側で新規 UUID を自動生成して返す。
     * これにより Math.random() 等で毎回異なる ID を送る攻撃を抑止しつつ、フロントの互換性を保つ。
     */
    private function normalizeSessionId(mixed $raw): string
    {
        if (!is_string($raw) || trim($raw) === '') {
            return $this->generateSessionId();
        }

        $candidate = trim($raw);

        // UUID v4 形式（例: xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx）を許容
        // 厳密な v4 バリデーション: 8-4-4-4-12 かつ version=4, variant=8/9/a/b
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $candidate) === 1) {
            return strtolower($candidate);
        }

        // 後方互換: ハイフンなし 32 hex も UUID として扱い、ハイフン付きに正規化して許容
        if (preg_match('/^[0-9a-f]{32}$/i', $candidate) === 1) {
            $hex = strtolower($candidate);
            return sprintf(
                '%s-%s-%s-%s-%s',
                substr($hex, 0, 8),
                substr($hex, 8, 4),
                substr($hex, 12, 4),
                substr($hex, 16, 4),
                substr($hex, 20, 12)
            );
        }

        // 不正形式（旧 UUID v1 など version/variant が v4 でないものも含む）→
        // 警告を残しつつ新規 UUID v4 を発行する（Medium: 所有権検証はログのみ）
        $this->logger->info('Invalid session_id format, generated new UUID', [
            'provided' => substr($candidate, 0, 32),
        ]);

        return $this->generateSessionId();
    }

    /**
     * JSON ボディが大きすぎる場合は 413 の JSON を返す（#25）。
     *
     * 公開 API なので、パース前に本文の大きさを縛る。エラー形式は既存の
     * `success` / `error` に合わせる。
     */
    private function rejectOversizedBody(Request $request): ?JsonResponse
    {
        if (strlen($request->getContent()) <= self::MAX_JSON_BODY_BYTES) {
            return null;
        }

        return $this->json([
            'success' => false,
            'error' => 'リクエストが大きすぎます。',
        ], 413);
    }

    /**
     * レート制限を原子的リミッタで予約する（セッション単位 + IP 単位を分離）。
     *
     * 上限は設定 `rate_limit_per_minute` の値 N で、session N/分・IP 2N/分。
     * 処理の前に予約するため、並列リクエストでも上限を超えない（#25 / #26）。
     * IP 取得は Request::getClientIp()（trusted_proxies 考慮）を使用する。
     * リミッタの障害時は警告を残して制限をスキップする（旧実装のフェイルセーフを維持）。
     *
     * @return JsonResponse|null 制限超過時は JsonResponse、それ以外は null
     */
    private function enforceRateLimit(Request $request, string $sessionId, int $rateLimit): ?JsonResponse
    {
        if ($rateLimit <= 0 || $this->rateLimitService === null) {
            return null;
        }

        // セッション単位: session:{sessionId}
        try {
            $this->rateLimitService->consume(
                'chat.session.' . $sessionId,
                $rateLimit,
                self::RATE_LIMIT_WINDOW_SECONDS
            );
        } catch (RateLimitExceededException) {
            return $this->json([
                'success' => false,
                'error' => 'リクエスト数が多すぎます。しばらくお待ちください。（session）',
            ], 429);
        } catch (\Throwable $e) {
            $this->logger->warning('Session rate limit skipped: ' . $this->redactedMessage($e->getMessage()));
        }

        // IP 単位: ip:{clientIp}（上限は session の 2 倍）
        $clientIp = $request->getClientIp() ?? '';
        if ($clientIp !== '') {
            try {
                $this->rateLimitService->consume(
                    'chat.ip.' . $clientIp,
                    $rateLimit * 2,
                    self::RATE_LIMIT_WINDOW_SECONDS
                );
            } catch (RateLimitExceededException) {
                return $this->json([
                    'success' => false,
                    'error' => 'リクエスト数が多すぎます。しばらくお待ちください。（ip）',
                ], 429);
            } catch (\Throwable $e) {
                $this->logger->warning('IP rate limit skipped: ' . $this->redactedMessage($e->getMessage()));
            }
        }

        return null;
    }

    /**
     * メール返信依頼のレート制限（session + IP、1時間あたり上限）。
     *
     * 原子的リミッタで処理前に予約する（#25 / #26）。メール爆弾防止のため
     * chat とは独立した 1時間窓でカウントする。
     */
    private function enforceEmailReplyRateLimit(Request $request, string $sessionId): ?JsonResponse
    {
        if ($this->rateLimitService === null) {
            return null;
        }

        $limit = self::MAX_EMAIL_REPLY_PER_HOUR;
        $window = self::EMAIL_REPLY_WINDOW_SECONDS;

        // session 単位
        try {
            $this->rateLimitService->consume('email_reply.session.' . $sessionId, $limit, $window);
        } catch (RateLimitExceededException) {
            return $this->json([
                'success' => false,
                'error' => 'リクエスト数が多すぎます。しばらくお待ちください。',
            ], 429);
        } catch (\Throwable $e) {
            $this->logger->warning('Email session rate limit check failed: ' . $this->redactedMessage($e->getMessage()));
        }

        // IP 単位 — ガード節で空ならログして終了
        $clientIp = $request->getClientIp() ?? '';
        if ($clientIp === '') {
            $this->logger->info('Email rate limit: client_ip empty, IP check skipped', ['session_id' => $sessionId]);

            return null;
        }
        try {
            $this->rateLimitService->consume('email_reply.ip.' . $clientIp, $limit, $window);
        } catch (RateLimitExceededException) {
            return $this->json([
                'success' => false,
                'error' => 'リクエスト数が多すぎます。しばらくお待ちください。',
            ], 429);
        } catch (\Throwable $e) {
            $this->logger->warning('Email IP rate limit skipped: ' . $this->redactedMessage($e->getMessage()));
        }

        return null;
    }

    /**
     * チャットセッションを実行し、結果をログ記録して返す。
     *
     * @param array{url?: string, title?: string, product_id?: int}|null $pageContext
     */
    private function executeChatSession(
        string $userMessage,
        string $sessionId,
        \Plugin\AiChatAssistant42\Entity\Config $config,
        string $apiKey,
        ?array $pageContext = null
    ): JsonResponse {
        $startTime = microtime(true);

        try {
            // 同じセッションの過去の会話を取得し、AI に渡す
            $history = $this->chatLogger->fetchSessionHistory($sessionId);

            // 初回ターン（履歴なし）のみページコンテキストを注入する
            $pageContextBlock = '';
            if ($pageContext !== null && $history === []) {
                $pageContextBlock = $this->resolvePageContextBlock($pageContext);
            }

            // buildSystemPrompt 内の DB例外も捕捉するため try 内で生成する
            $systemPrompt = $this->chatFlowService->buildSystemPrompt($config, $pageContextBlock);
            $agent = $this->aiAgentFactory->create(
                $config->getProvider(),
                $apiKey,
                $config->getModel(),
                $config->getMaxTokens(),
                $systemPrompt,
            );

            $tools = $this->productRepository->getToolDefinitions();
            $toolExecutor = fn (string $name, array $args): array => $this->productToolExecutor->execute($name, $args);

            $result = $agent->chat($userMessage, $tools, $toolExecutor, $history);

            $responseTimeMs = (int) ((microtime(true) - $startTime) * 1000);
            $this->logChatSuccess($sessionId, $config, $userMessage, $result, $responseTimeMs);

            return $this->json([
                'success' => true,
                'reply' => $result['reply'],
                'tools_used' => $result['tools_used'],
            ]);
        } catch (\Throwable $e) {
            $responseTimeMs = (int) ((microtime(true) - $startTime) * 1000);
            $safeMessage = $this->redactedMessage($e->getMessage());
            $this->logger->warning('Chat execution failed', ['error' => $safeMessage, 'session_id' => $sessionId]);
            $this->logChatError($sessionId, $config, $userMessage, $safeMessage, $responseTimeMs);

            return $this->json([
                'success' => false,
                'error' => 'AI 応答の生成中にエラーが発生しました。',
            ], 500);
        }
    }

    /**
     * ページコンテキストの商品情報を解決し、プロンプト用ブロックを返す。
     *
     * 商品取得に失敗してもチャット全体は止めず、
     * 商品なしのブロックにフォールバックする。
     *
     * @param array{url?: string, title?: string, product_id?: int} $pageContext
     */
    private function resolvePageContextBlock(array $pageContext): string
    {
        $product = null;
        if (isset($pageContext['product_id'])) {
            try {
                $product = $this->productRepository->getDetail($pageContext['product_id']);
            } catch (\Throwable $e) {
                $this->logger->warning(
                    'Page context product lookup failed: ' . $this->redactedMessage($e->getMessage())
                );
            }
        }

        return $this->getPageContextService()->buildBlock($pageContext, $product);
    }

    /**
     * チャット成功時のログを記録する。
     */
    private function logChatSuccess(
        string $sessionId,
        \Plugin\AiChatAssistant42\Entity\Config $config,
        string $userMessage,
        array $result,
        int $responseTimeMs
    ): void {
        $this->chatLogger->log([
            'session_id' => $sessionId,
            'provider' => $config->getProvider(),
            'model' => $config->getModel(),
            'user_message' => $userMessage,
            'assistant_reply' => $result['reply'],
            'tools_used' => $result['tools_used'],
            'response_time_ms' => $responseTimeMs,
            'token_input' => $result['token_input'] ?? null,
            'token_output' => $result['token_output'] ?? null,
        ]);
    }

    /**
     * チャットエラー時のログを記録する。
     */
    private function logChatError(
        string $sessionId,
        \Plugin\AiChatAssistant42\Entity\Config $config,
        string $userMessage,
        string $errorMessage,
        int $responseTimeMs
    ): void {
        $safeErrorMessage = $this->redactedMessage($errorMessage);
        $this->chatLogger->log([
            'session_id' => $sessionId,
            'provider' => $config->getProvider(),
            'model' => $config->getModel(),
            'user_message' => $userMessage,
            'assistant_reply' => '',
            'response_time_ms' => $responseTimeMs,
            'error_message' => $safeErrorMessage,
        ]);
    }

    /**
     * エラーメッセージから機微情報（APIキー等）を除去する。
     *
     * URL クエリの key / api_key やヘッダー値が例外メッセージに含まれる場合、
     * DB（ChatLog.error_message）やログへの漏洩を防ぐため [REDACTED] に置換する。
     */
    private function redactedMessage(string $message): string
    {
        $redacted = preg_replace('/((?:api[_-]?key|key)\s*=\s*)[^&\s"\']+/i', '$1[REDACTED]', $message);
        if ($redacted !== null) {
            $message = $redacted;
        }
        $redacted = preg_replace('/(x-goog-api-key\s*[:=]\s*)[^\s"\']+/i', '$1[REDACTED]', $message);
        if ($redacted !== null) {
            $message = $redacted;
        }
        // Bearer トークン等のヘッダー値も念のため除去
        $redacted = preg_replace('/(Bearer\s+)[^\s"\']+/i', '$1[REDACTED]', $message);
        return $redacted !== null ? $redacted : $message;
    }

    /**
     * メール返信依頼を処理する。
     *
     * ユーザーがチャットで問題を解決できなかった場合、メールアドレスを
     * 入力して後からの連絡を依頼できる。アドレスを DB に保存し、
     * 管理者向け通知を発行する。
     *
     * リクエストボディ (JSON):
     *   - session_id: string (必須) — チャットセッション ID
     *   - email: string (必須) — 返信先メールアドレス
     */
    public function emailReplyRequest(Request $request): JsonResponse
    {
        $oversized = $this->rejectOversizedBody($request);
        if ($oversized !== null) {
            return $oversized;
        }

        $validation = $this->validateEmailReplyInput($request);
        if ($validation instanceof JsonResponse) {
            return $validation;
        }
        [$sessionId, $email] = $validation;

        $rateLimitResponse = $this->enforceEmailReplyRateLimit($request, $sessionId);
        if ($rateLimitResponse !== null) {
            return $rateLimitResponse;
        }

        $affected = $this->persistEmailReplyAddress($sessionId, $email);
        if ($affected === 0) {
            return new JsonResponse([
                'success' => false,
                'error' => '対象のチャットログが見つかりませんでした。',
            ], 404);
        }

        $this->sendEmailReplyNotifications($sessionId, $email);

        return new JsonResponse([
            'success' => true,
            'message' => 'メールアドレスを記録しました。後ほどご連絡いたします。',
        ]);
    }

    /**
     * emailReplyRequest の入力を検証する。
     *
     * @return array{0: string, 1: string}|JsonResponse sessionId と email、またはエラー
     */
    private function validateEmailReplyInput(Request $request): array|JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            $data = [];
        }

        $rawSessionId = $data['session_id'] ?? '';
        $email = $data['email'] ?? '';

        if (empty($rawSessionId) || empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return new JsonResponse(['success' => false, 'error' => 'リクエストが不正です。'], 400);
        }

        $sessionId = $this->normalizeSessionId($rawSessionId);
        if ($sessionId !== (string) $rawSessionId) {
            $this->logger->info('emailReplyRequest: session_id normalized', [
                'provided' => substr((string) $rawSessionId, 0, 32),
                'normalized' => $sessionId,
            ]);
        }

        return [$sessionId, (string) $email];
    }

    /**
     * セッションの最新ログにメールアドレスを保存する。
     */
    private function persistEmailReplyAddress(string $sessionId, string $email): int
    {
        if ($this->emailHashService !== null) {
            $hash = $this->emailHashService->hash($email);
            $enc = $this->emailHashService->encrypt($email);

            return $this->getChatLogRepository()->updateEmailReplyAddressHashed($sessionId, $hash, $enc);
        }

        // フォールバック: EmailHashService 未注入の旧環境では平文（互換）
        return $this->getChatLogRepository()->updateEmailReplyAddress($sessionId, $email);
    }

    /**
     * メール返信依頼の通知を送信する（EmailReplyService + NotificationService）。
     */
    private function sendEmailReplyNotifications(string $sessionId, string $email): void
    {
        // メール送信は EmailReplyService に一本化（NotificationService の email チャネルは廃止し二重送信を防止）
        try {
            $this->emailReplyService->sendBoth($sessionId, $email);
        } catch (TransportExceptionInterface | \InvalidArgumentException $e) {
            // MAILER_DSN=null://null（現行開発）でも 500 にしないため warning に留める。
            // メールアドレスは平文で残さない（#39）。
            $this->logger->warning('メール返信依頼の送信に失敗しました', [
                'session_id' => $sessionId,
                'email_hash' => $this->emailHashForLog($email),
                'error' => $this->redactEmailAddresses($e->getMessage()),
            ]);
        }

        // LINE / Webhook は NotificationService 経由で通知（email は EmailReplyService に一本化済みのため除外）
        try {
            $this->notificationService->checkAndSend('email_reply_request', [
                'session_id' => $sessionId,
                'email' => $email,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('LINE/Webhook 通知の送信に失敗しました', [
                'session_id' => $sessionId,
                'event' => 'email_reply_request',
                'error' => $this->redactEmailAddresses($e->getMessage()),
            ]);
        }
    }

    /**
     * ログ照合用のメールハッシュ。
     *
     * EmailHashService 注入時は同じ照合規則（HMAC）を使い、未注入でも平文は残さない。
     */
    private function emailHashForLog(string $email): string
    {
        if ($this->emailHashService !== null) {
            return $this->emailHashService->hash($email);
        }

        return hash('sha256', strtolower(trim($email)));
    }

    /**
     * 例外メッセージ等に含まれるメールアドレスを伏せる（#39）。
     */
    private function redactEmailAddresses(string $message): string
    {
        $redacted = preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', '[email]', $message);

        return $redacted ?? $message;
    }

    /**
     * ポジティブ / ネガティブ フィードバックを記録する。
     *
     * リクエストボディ (JSON):
     *   - session_id: string (必須)
     *   - feedback: string (必須) — "positive" | "negative"
     */
    public function feedback(Request $request): JsonResponse
    {
        $oversized = $this->rejectOversizedBody($request);
        if ($oversized !== null) {
            return $oversized;
        }

        $rateLimitResponse = $this->enforceFeedbackRateLimit($request);
        if ($rateLimitResponse !== null) {
            return $rateLimitResponse;
        }

        $validation = $this->validateFeedbackInput($request);
        if ($validation instanceof JsonResponse) {
            return $validation;
        }
        [$sessionId, $feedbackValue] = $validation;

        $duplicateResponse = $this->checkFeedbackDuplicate($sessionId);
        if ($duplicateResponse !== null) {
            return $duplicateResponse;
        }

        $saveResult = $this->saveFeedback($sessionId, $feedbackValue);
        if ($saveResult instanceof JsonResponse) {
            return $saveResult;
        }

        $this->notifyLowSatisfactionIfNeeded($sessionId, $feedbackValue);

        return new JsonResponse([
            'success' => true,
            'message' => 'フィードバックありがとうございます。',
        ]);
    }

    /**
     * フィードバック投稿の IP 単位レート制限（60/時。#25）。
     *
     * フィードバックは公開の書き込みなので、セッション単位の重複防止とは別に
     * IP で抑える。リミッタの障害時は警告を残してスキップする。
     */
    private function enforceFeedbackRateLimit(Request $request): ?JsonResponse
    {
        if ($this->rateLimitService === null) {
            return null;
        }

        $clientIp = $request->getClientIp() ?? '';
        if ($clientIp === '') {
            return null;
        }

        try {
            $this->rateLimitService->enforce('ip.' . $clientIp, 'feedback');
        } catch (RateLimitExceededException) {
            return $this->json([
                'success' => false,
                'error' => 'リクエスト数が多すぎます。しばらくお待ちください。',
            ], 429);
        } catch (\Throwable $e) {
            $this->logger->warning('Feedback IP rate limit skipped: ' . $this->redactedMessage($e->getMessage()));
        }

        return null;
    }

    /**
     * feedback の入力を検証する。
     *
     * @return array{0: string, 1: string}|JsonResponse sessionId と feedbackValue、またはエラー
     */
    private function validateFeedbackInput(Request $request): array|JsonResponse
    {
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) {
            return new JsonResponse(['success' => false, 'error' => 'リクエストが不正です。'], 400);
        }

        $rawSessionId = trim((string) ($data['session_id'] ?? ''));
        $feedbackValue = trim((string) ($data['feedback'] ?? ''));

        if ($rawSessionId === '' || $feedbackValue === '') {
            return new JsonResponse(['success' => false, 'error' => 'リクエストが不正です。'], 400);
        }

        $sessionId = $this->normalizeSessionId($rawSessionId);
        if ($sessionId !== $rawSessionId) {
            $this->logger->info('feedback: session_id normalized', [
                'provided' => substr($rawSessionId, 0, 32),
                'normalized' => $sessionId,
            ]);
        }

        if (!in_array($feedbackValue, ['positive', 'negative'], true)) {
            return new JsonResponse(['success' => false, 'error' => 'feedback は positive または negative を指定してください。'], 400);
        }

        return [$sessionId, $feedbackValue];
    }

    /**
     * 同一セッションの重複フィードバックを検証する。
     */
    private function checkFeedbackDuplicate(string $sessionId): ?JsonResponse
    {
        $existing = $this->entityManager->getRepository(Feedback::class)->findOneBy(['session_id' => $sessionId]);
        if ($existing !== null) {
            return new JsonResponse(['success' => false, 'error' => '既にフィードバック済みです。'], 409);
        }

        return null;
    }

    /**
     * フィードバックを永続化する。
     *
     * @return JsonResponse|null エラー時は JsonResponse、成功時は null
     */
    private function saveFeedback(string $sessionId, string $feedbackValue): ?JsonResponse
    {
        $feedback = new Feedback();
        $feedback->setSessionId($sessionId);
        $feedback->setFeedback($feedbackValue);
        $feedback->setCreatedAt(new DateTimeImmutable());

        try {
            $this->entityManager->wrapInTransaction(function () use ($feedback, $feedbackValue, $sessionId): void {
                $this->entityManager->persist($feedback);
                $this->entityManager->flush();

                if ($feedbackValue === 'positive') {
                    $this->markChatLogResolved($sessionId);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            return new JsonResponse(['success' => false, 'error' => '既にフィードバック済みです。'], 409);
        } catch (\Throwable $e) {
            return new JsonResponse(['success' => false, 'error' => 'フィードバックの保存中にエラーが発生しました。'], 500);
        }

        return null;
    }

    /**
     * positive フィードバック時に同一セッションの ChatLog を解決済みに更新する。
     */
    private function markChatLogResolved(string $sessionId): void
    {
        try {
            $this->getChatLogRepository()->markResolvedBySession($sessionId);
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to mark chat log as resolved on positive feedback', [
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 低評価（negative）時に全チャネルで通知する。
     */
    private function notifyLowSatisfactionIfNeeded(string $sessionId, string $feedbackValue): void
    {
        if ($feedbackValue !== 'negative') {
            return;
        }

        try {
            $this->notificationService->checkAndSend('low_satisfaction', [
                'session_id' => $sessionId,
                'feedback' => $feedbackValue,
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('低満足度通知の送信に失敗しました', [
                'session_id' => $sessionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * 設定とプロバイダに応じた API キーを復号して返す。
     *
     * 復号失敗（APP_SECRET 変更等）を検出した場合は警告ログを残し、
     * 暗号文をそのままプロバイダへ送らないよう null を返す。
     */
    private function resolveApiKey(\Plugin\AiChatAssistant42\Entity\Config $config): ?string
    {
        $encrypted = match ($config->getProvider()) {
            'openai' => $config->getApiKeyOpenai(),
            'anthropic' => $config->getApiKeyAnthropic(),
            'gemini' => $config->getApiKeyGemini(),
            default => null,
        };

        if ($encrypted === null || $encrypted === '') {
            return null;
        }

        $plain = $this->apiKeyEncryptor->decrypt($encrypted);

        // M2: 復号失敗の検出 — isEncrypted で暗号文と判定されるのに decrypt 結果が変わらない場合
        if ($this->apiKeyEncryptor->isEncrypted($encrypted) && $plain === $encrypted) {
            $this->logger->warning('APIキー復号に失敗しました。APP_SECRET 変更の可能性があります。再登録してください。', [
                'provider' => $config->getProvider(),
            ]);
            // 暗号文をキーとして送信しない
            return null;
        }

        return $plain !== '' ? $plain : null;
    }

    /**
     * チャットセッション ID を生成する（UUID v4）。
     *
     * フロントエンドからのリクエストごとに一意のセッション ID を付与し、
     * 同じ会話のログをグループ化できるようにする。
     * random_bytes から version/variant ビットを立てて UUID v4 を生成する。
     */
    private function generateSessionId(): string
    {
        $bytes = random_bytes(16);
        // version 4
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        // variant 10xx
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }
}
