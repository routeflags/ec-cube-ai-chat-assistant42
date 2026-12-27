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

namespace Plugin\AiChatAssistant42\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Eccube\Controller\AbstractController;
use Plugin\AiChatAssistant42\Entity\ChatLog;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ChatLogRepository;
use Plugin\AiChatAssistant42\Repository\McpOAuthRepository;
use Plugin\AiChatAssistant42\Service\AiModelRegistry;
use Plugin\AiChatAssistant42\Service\AiModelSyncService;
use Plugin\AiChatAssistant42\Service\ApiKeyEncryptor;
use Plugin\AiChatAssistant42\Service\OrderPaymentSettings;
use Plugin\AiChatAssistant42\Service\ProductExclusionPolicy;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use DateTimeImmutable;

/**
 * AI チャットアシスタントの管理画面ダッシュボード。
 *
 * KPI（総会話数・解決率・エラー率・平均応答時間）、
 * 直近のチャットログ、プロバイダ／モデル統計、エラー内訳を
 * 過去30日分集計して表示する。
 *
 * max_tokens は DB(Config) で管理（管理画面で編集可能）。ai_models.json からは削除済み。
 *       ChatApiController::executeChatSession() は $config->getMaxTokens() を AiAgentFactory::create() に渡す。
 *       dashboard.twig:296 の表示も DB 値で統一。
 *
 * @SuppressWarnings(PHPMD.TooManyMethods)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
class DashboardController extends AbstractController
{
    /**
     * プロバイダのホワイトリスト（provider whitelist）。
     * 不正な provider 値の保存を防止する。
     */
    private const ALLOWED_PROVIDERS = ['openai', 'anthropic', 'gemini'];

    private const MODEL_MAX_LENGTH = 128;

    public function __construct(
        private ?AiModelRegistry $aiModelRegistry = null,
        private ?ApiKeyEncryptor $apiKeyEncryptor = null,
        private ?ChatLogRepository $chatLogRepository = null,
        private ?AiModelSyncService $syncService = null,
        private ?LoggerInterface $logger = null,
        private ?McpOAuthRepository $mcpOAuthRepository = null,
        private ?OrderPaymentSettings $orderPaymentSettings = null,
        private ?ProductExclusionPolicy $productExclusionPolicy = null,
    ) {
    }

    /**
     * @return ChatLogRepository
     */
    private function getChatLogRepository()
    {
        if ($this->chatLogRepository !== null) {
            return $this->chatLogRepository;
        }
        // AbstractController 経由の EntityManager から取得（テスト時のフォールバック）
        /** @var ChatLogRepository $repo */
        $repo = $this->entityManager->getRepository(ChatLog::class);

        return $repo;
    }

    /**
     * ダッシュボードトップを表示する。
     *
     * 管理画面アクセス時に1日1回リモート同期を試行（DesignController と同パターン）。
     * 同期失敗は画面表示を継続し、可能な限り warning ログを残す。
     */
    public function index(): Response
    {
        // 管理画面アクセス時に1日1回だけリモート同期（失敗しても表示は継続）
        if ($this->syncService !== null) {
            try {
                $this->syncService->trySyncIfStale();
            } catch (\Throwable $e) {
                // trySyncIfStale は通常 false を返して例外を投げないが、
                // projectDir 未設定の LogicException 等が漏れた場合も 500 にしない。
                if ($this->logger !== null) {
                    $this->logger->warning('AI model sync failed, keeping local', ['error' => $e->getMessage()]);
                }
                if ($this->logger === null) {
                    error_log(sprintf('[AiChatAssistant42] AI model sync failed, keeping local: %s', $e->getMessage()));
                }
            }
        }

        $now = new DateTimeImmutable();
        $periodEnd = $now;
        $periodStart = $now->modify('-30 days');
        $prevPeriodEnd = $periodStart;
        $prevPeriodStart = $now->modify('-60 days');

        $kpiCurrent = $this->fetchKpi($periodStart, $periodEnd);
        $kpiPrevious = $this->fetchKpi($prevPeriodStart, $prevPeriodEnd);

        $recentLogs = $this->fetchRecentLogs(10);
        $providerStats = $this->fetchProviderStats($periodStart, $periodEnd);
        $modelStats = $this->fetchModelStats($periodStart, $periodEnd);
        $errorBreakdown = $this->fetchErrorBreakdown($periodStart, $periodEnd);
        $pendingEmailReplies = $this->fetchPendingEmailReplies();
        $config = $this->fetchConfig();
        $hourlyDistribution = $this->fetchHourlyDistribution($periodStart, $periodEnd);

        return $this->render('@AiChatAssistant42/admin/dashboard.twig', [
            'menus' => ['setting', 'ai_chat_assistant', 'ai_chat_assistant_dashboard'],
            'kpi_current' => $kpiCurrent,
            'kpi_previous' => $kpiPrevious,
            'recent_logs' => $recentLogs,
            'provider_stats' => $providerStats,
            'model_stats' => $modelStats,
            'hourly_distribution' => $hourlyDistribution,
            'error_breakdown' => $errorBreakdown,
            'pending_email_replies' => $pendingEmailReplies,
            'config' => $config,
        ]);
    }

    /**
     * 指定期間の KPI を集計して返す。
     *
     * @return array{total: int, resolved: int, errors: int, avg_response_ms: float, resolution_rate: float, error_rate: float}
     */
    private function fetchKpi(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        return $this->getChatLogRepository()->fetchKpi($start, $end);
    }

    /**
     * 直近のチャットログを取得する。
     *
     * @return ChatLog[]
     */
    private function fetchRecentLogs(int $limit): array
    {
        return $this->getChatLogRepository()->fetchRecentLogs($limit);
    }

    /**
     * プロバイダ別の使用統計を取得する。
     *
     * @return array<array{provider: string, count: int, avg_response_ms: float, error_count: int}>
     */
    private function fetchProviderStats(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        return $this->getChatLogRepository()->fetchProviderStats($start, $end);
    }

    /**
     * モデル別の使用統計を取得する。
     *
     * @return array<array{model: string, count: int, avg_response_ms: float, avg_token_input: float, avg_token_output: float, error_count: int}>
     */
    private function fetchModelStats(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        return $this->getChatLogRepository()->fetchModelStats($start, $end);
    }

    /**
     * エラータイプ別の内訳を取得する。
     *
     * @return array<array{error_type: string, count: int, latest_message: string}>
     */
    private function fetchErrorBreakdown(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        return $this->getChatLogRepository()->fetchErrorBreakdown($start, $end);
    }

    /**
     * 未対応のメール返信依頼件数を取得する。
     */
    private function fetchPendingEmailReplies(): int
    {
        return $this->getChatLogRepository()->countPendingEmailReplies();
    }

    /**
     * 時間帯別分布（0-23時）を取得する。
     *
     * DB プラットフォーム分岐を含む集計ロジックは
     * ChatLogRepository::fetchHourlyDistribution に委譲し、
     * コントローラは表示責務に専念する。
     *
     * @return array<int, array{hour: int, count: int}>
     */
    private function fetchHourlyDistribution(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        return $this->getChatLogRepository()->fetchHourlyDistribution($start, $end);
    }

    /**
     * プラグイン設定を取得する。
     */
    private function fetchConfig(): ?Config
    {
        return $this->entityManager->getRepository(Config::class)
            ->findOneBy([], ['id' => 'ASC']);
    }

    /**
     * プラグイン設定ページを表示する。
     *
     * GET 時は ai_models.json を読み込み、プロバイダ別のモデル選択肢を
     * Twig に渡す。POST 時は model をバリデーションしつつ保存する
     * （max_tokens は JSON で管理するため保存しない）。
     */
    public function settings(Request $request): Response
    {
        $config = $this->ensureConfigExists();
        $modelsByProvider = $this->loadAiModels();
        $allModelIds = $this->extractAllModelIds($modelsByProvider);

        if ($request->isMethod('POST')) {
            $redirect = $this->handleSettingsPost($request, $config, $allModelIds, $modelsByProvider);
            if ($redirect instanceof Response) {
                return $redirect;
            }
        }

        // APIキーのマスク表示は復号後の平文をマスクする（暗号化対応 + 平文後方互換）
        $maskedKeys = [
            'openai' => $this->getMaskedApiKey($config->getApiKeyOpenai()),
            'anthropic' => $this->getMaskedApiKey($config->getApiKeyAnthropic()),
            'gemini' => $this->getMaskedApiKey($config->getApiKeyGemini()),
        ];

        // 支払方法の候補は 1 回だけ引く（候補と選択状態で 2 回引くとクエリが二重になる）。
        $orderPaymentOptions = $this->orderPaymentOptions();

        return $this->render('@AiChatAssistant42/admin/settings.twig', [
            'menus' => ['setting', 'ai_chat_assistant', 'ai_chat_assistant_settings'],
            'config' => $config,
            'modelsByProvider' => $modelsByProvider,
            'allModelIds' => $allModelIds,
            'maskedKeys' => $maskedKeys,
            'maskedMcpToken' => $this->getMaskedMcpToken($config->getMcpAccessToken()),
            'oauth_connections' => $this->fetchOAuthConnections(),
            'order_payment_options' => $orderPaymentOptions,
            // 表示するのは保存済みの ID だけ。未保存のときに候補を「選択済み」で
            // 描くと、管理者が明示的に外した状態と見分けが付かなくなる
            // （画面は 3 を選択済みに見えるのに DB は NULL で注文は閉じている）。
            // 候補はヒント文として別に渡す。
            'order_payment_selected' => $config->getMcpOrderPaymentId(),
            'order_payment_suggestion' => $this->orderPaymentSuggestion($config, $orderPaymentOptions),
            'excluded_category_options' => $this->excludedCategoryOptions(),
            'excluded_category_selected' => $config->getMcpExcludedCategoryIds(),
        ]);
    }

    /**
     * MCP の除外カテゴリ選択肢（カテゴリ ID と名前）。
     *
     * DB が引けない場合も設定画面を落とさない（空の選択肢で描く）。
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function excludedCategoryOptions(): array
    {
        if ($this->productExclusionPolicy === null) {
            return [];
        }

        try {
            $entityManager = $this->entityManager ?? null;
            if ($entityManager === null) {
                return [];
            }

            return $this->productExclusionPolicy->categoryChoices($entityManager->getConnection());
        } catch (\Throwable $e) {
            if ($this->logger !== null) {
                $this->logger->warning('AiChatAssistant42: excluded category choices unavailable', [
                    'error' => $e->getMessage(),
                ]);
            }

            return [];
        }
    }

    /**
     * 未設定のときに管理者へ出す候補名（銀行振込が 1 件だけのとき）。
     *
     * これは表示上のヒントで、保存値ではない。保存するまで注文ツールは閉じたまま。
     *
     * @param array{choices: array<int, array{id: int, label: string}>, default: int|null} $options
     */
    private function orderPaymentSuggestion(Config $config, array $options): ?string
    {
        if ($config->getMcpOrderPaymentId() !== null || $options['default'] === null) {
            return null;
        }

        foreach ($options['choices'] as $choice) {
            if ($choice['id'] === $options['default']) {
                return $choice['label'];
            }
        }

        return null;
    }

    /**
     * 接続中のアプリ（有効な OAuth トークン）を、同意した会員のメール付きで返す。
     *
     * 管理画面を落とさないことを優先し、参照に失敗したら空配列にする。
     *
     * @return array<int, array{id: int, client_id: string, scopes: string, customer_email: string|null, created_at: string, expires_at: string}>
     */
    private function fetchOAuthConnections(): array
    {
        if ($this->mcpOAuthRepository === null) {
            return [];
        }

        try {
            $rows = $this->mcpOAuthRepository->listActive(new DateTimeImmutable());
        } catch (\Throwable) {
            return [];
        }

        $emails = $this->fetchCustomerEmails($rows);

        $connections = [];
        foreach ($rows as $row) {
            $customerId = $row['customer_id'] === null ? null : (int) $row['customer_id'];
            $connections[] = [
                'id' => (int) $row['id'],
                'client_id' => (string) $row['client_id'],
                'scopes' => (string) $row['scopes'],
                'customer_email' => $customerId === null ? null : ($emails[$customerId] ?? null),
                'created_at' => (string) $row['created_at'],
                'expires_at' => (string) ($row['refresh_expires_at'] ?? ''),
            ];
        }

        return $connections;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, string> customer_id => email
     */
    private function fetchCustomerEmails(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (isset($row['customer_id']) && (int) $row['customer_id'] > 0) {
                $ids[(int) $row['customer_id']] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        $ids = array_keys($ids);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));

        try {
            /** @var array<int, string> $emails */
            $emails = $this->entityManager->getConnection()->executeQuery(
                'SELECT id, email FROM dtb_customer WHERE id IN (' . $placeholders . ')',
                $ids
            )->fetchAllKeyValue();
        } catch (\Throwable) {
            return [];
        }

        return array_map('strval', $emails);
    }

    /**
     * 接続を解除する（管理画面）。
     *
     * 失効させるとアクセストークン・リフレッシュトークンの両方が使えなくなる。
     */
    public function revokeOAuthConnection(Request $request): Response
    {
        if ($redirect = $this->validateCsrfOrRedirect()) {
            return $redirect;
        }

        $id = (int) $request->request->get('id', 0);
        if ($id <= 0) {
            $this->addError('解除する接続が指定されていません。', 'admin');

            return $this->redirectToRoute('admin_ai_chat_assistant_settings');
        }

        if ($this->mcpOAuthRepository === null || $this->mcpOAuthRepository->revokeById($id, new DateTimeImmutable()) === 0) {
            $this->addError('接続が見つかりませんでした。', 'admin');

            return $this->redirectToRoute('admin_ai_chat_assistant_settings');
        }

        $this->addSuccess('接続を解除しました。', 'admin');

        return $this->redirectToRoute('admin_ai_chat_assistant_settings');
    }

    /**
     * 設定が存在しなければデフォルト値で作成して返す。
     */
    private function ensureConfigExists(): Config
    {
        $config = $this->fetchConfig();
        if ($config !== null) {
            return $config;
        }

        $config = $this->createDefaultConfig();
        $this->entityManager->persist($config);
        $this->entityManager->flush();

        return $config;
    }

    /**
     * デフォルト設定の Config エンティティを生成する。
     */
    private function createDefaultConfig(): Config
    {
        $config = new Config();
        $config->setProvider('openai');
        $config->setModel('gpt-4o');
        $config->setMaxTokens(4096);
        $config->setIsEnabled(0);

        return $config;
    }

    /**
     * 設定フォームの POST リクエストを処理する。
     *
     * CSRF と provider/model/max_tokens を検証し、不正なら保存せずリダイレクトする。
     */
    private function handleSettingsPost(Request $request, Config $config, array $allModelIds, array $modelsByProvider): Response
    {
        $csrfResponse = $this->validateCsrfOrRedirect();
        if ($csrfResponse !== null) {
            return $csrfResponse;
        }
        $provider = $this->resolveProviderValue($request);
        $providerResponse = $this->validateProviderOrRedirect($provider);
        if ($providerResponse !== null) {
            return $providerResponse;
        }
        $model = $this->resolveModelValue($request);
        $modelResponse = $this->validateModelOrRedirect($model, $provider, $config, $allModelIds, $modelsByProvider);
        if ($modelResponse !== null) {
            return $modelResponse;
        }
        $maxTokensResponse = $this->validateMaxTokensOrRedirect($request);
        if ($maxTokensResponse !== null) {
            return $maxTokensResponse;
        }
        $mcpTokenResponse = $this->validateMcpTokenOrRedirect($request);
        if ($mcpTokenResponse !== null) {
            return $mcpTokenResponse;
        }
        $orderPaymentResponse = $this->validateOrderPaymentOrRedirect($request);
        if ($orderPaymentResponse !== null) {
            return $orderPaymentResponse;
        }
        $excludedCategoryResponse = $this->validateExcludedCategoriesOrRedirect($request);
        if ($excludedCategoryResponse !== null) {
            return $excludedCategoryResponse;
        }

        return $this->persistSettingsAndRedirect($request, $config, $provider, $model);
    }

    /**
     * 注文ツールの支払方法の選択肢と初期値を返す。
     *
     * 候補は「実行時に使える可能性があるもの」（visible な配送に紐づく Cash クラスの
     * 支払方法）だけ。ここで候補を引けない場合は空にして、画面を落とさない。
     *
     * @return array{choices: array<int, array{id: int, label: string}>, default: int|null}
     */
    private function orderPaymentOptions(): array
    {
        if ($this->orderPaymentSettings === null) {
            return ['choices' => [], 'default' => null];
        }

        try {
            return $this->orderPaymentSettings->formOptions();
        } catch (\Throwable $e) {
            if ($this->logger !== null) {
                $this->logger->warning('AiChatAssistant42: order payment choices unavailable', [
                    'error' => $e->getMessage(),
                ]);
            }

            return ['choices' => [], 'default' => null];
        }
    }

    /**
     * 注文ツールの支払方法の検証。
     *
     * フォームから送られた ID を信用せず、現在の候補を引き直して確かめる。
     * 空文字は「未設定」として許可する（注文ツールを閉じる）。
     */
    private function validateOrderPaymentOrRedirect(Request $request): ?Response
    {
        if (!$request->request->has('mcp_order_payment_id')) {
            return null;
        }

        $raw = trim((string) $request->request->get('mcp_order_payment_id', ''));
        if ($raw === '') {
            return null;
        }

        $paymentId = filter_var($raw, FILTER_VALIDATE_INT);
        $allowed = $this->orderPaymentSettings !== null
            && is_int($paymentId)
            && $this->orderPaymentSettings->isAllowedChoice($paymentId);

        if (!$allowed) {
            $this->addError('注文ツールの支払方法の選択が不正です。', 'admin');

            return $this->redirectToRoute('admin_ai_chat_assistant_settings');
        }

        return null;
    }

    /**
     * 除外カテゴリの指定を検証する。
     *
     * フォームから送られた値のうち、正の整数だけを採用する。
     * 選択肢に無い ID は除外対象が存在しないだけなので拒否しない（カテゴリ削除後
     * の保存済み設定を消してしまわないため）。
     */
    private function validateExcludedCategoriesOrRedirect(Request $request): ?Response
    {
        $all = $request->request->all();
        $raw = $all['mcp_excluded_category_ids'] ?? [];
        if (!is_array($raw)) {
            $this->addError('除外カテゴリの指定が不正です。', 'admin');

            return $this->redirectToRoute('admin_ai_chat_assistant_settings');
        }
        foreach ($raw as $value) {
            if (!is_scalar($value) || (string) $value === '') {
                $this->addError('除外カテゴリの指定が不正です。', 'admin');

                return $this->redirectToRoute('admin_ai_chat_assistant_settings');
            }
        }

        return null;
    }

    /**
     * 外部 AI 接続トークンの長さを検証する。
     *
     * 短いトークンは総当たりで破られるため、32 文字未満は保存させない（#31）。
     * 生成ボタン（JS）は 32 文字の hex を作るので、それを使えば必ず通る。
     * 検証は保存時だけなので、保存済みの短いトークンでの認証は壊さない。
     */
    private function validateMcpTokenOrRedirect(Request $request): ?Response
    {
        if (!$request->request->has('mcp_access_token')) {
            return null;
        }

        $token = trim((string) $request->request->get('mcp_access_token', ''));
        if ($token === '') {
            return null;
        }

        if (mb_strlen($token) < 32) {
            $this->addError('外部AI接続トークンは32文字以上で入力してください。「トークンを生成」ボタンで生成した値をご利用ください。', 'admin');

            return $this->redirectToRoute('admin_ai_chat_assistant_settings');
        }

        return null;
    }

    /**
     * 検証済みの設定を保存し、成功リダイレクトを返す。
     */
    private function persistSettingsAndRedirect(Request $request, Config $config, string $provider, string $model): Response
    {
        $this->applySettingsFromRequest($request, $config, $provider, $model);
        $this->entityManager->flush();
        $this->addSuccess('設定を保存しました。', 'admin');

        return $this->redirectToRoute('admin_ai_chat_assistant_settings');
    }

    /**
     * CSRF トークンを検証し、失敗時はリダイレクトを返す。
     */
    private function validateCsrfOrRedirect(): ?Response
    {
        try {
            $this->isTokenValid();
        } catch (\Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException $e) {
            $this->addError('CSRFトークンが無効です。', 'admin');

            return $this->redirectToRoute('admin_ai_chat_assistant_settings');
        }

        return null;
    }

    /**
     * プロバイダを検証し、不正ならリダイレクトを返す。
     */
    private function validateProviderOrRedirect(string $provider): ?Response
    {
        if ($this->isValidProvider($provider)) {
            return null;
        }

        $this->addError('不正なプロバイダです。', 'admin');

        return $this->redirectToRoute('admin_ai_chat_assistant_settings');
    }

    /**
     * モデルを検証し、不正ならリダイレクトを返す。
     */
    private function validateModelOrRedirect(string $model, string $provider, Config $config, array $allModelIds, array $modelsByProvider): ?Response
    {
        $error = $this->validateModelValue($model, $provider, $config, $allModelIds, $modelsByProvider);
        if ($error === null) {
            return null;
        }

        $this->addError($error, 'admin');

        return $this->redirectToRoute('admin_ai_chat_assistant_settings');
    }

    /**
     * max_tokens を検証し、不正ならリダイレクトを返す。
     */
    private function validateMaxTokensOrRedirect(Request $request): ?Response
    {
        $raw = $request->request->get('max_tokens', null);
        // 未送信や空文字は既存値を維持するため検証不要
        if ($raw === null || $raw === '') {
            return null;
        }
        $maxTokens = (int) $raw;
        if ($maxTokens < 256 || $maxTokens > 128000) {
            $this->addError('最大トークン数は256〜128000の範囲で入力してください。', 'admin');
            return $this->redirectToRoute('admin_ai_chat_assistant_settings');
        }

        return null;
    }

    /**
     * リクエストから provider 値を解決する（trim）。
     */
    private function resolveProviderValue(Request $request): string
    {
        return trim((string) $request->request->get('provider', 'openai'));
    }

    /**
     * プロバイダが許可リストに含まれるか検証する。
     * provider whitelist による検証。
     */
    private function isValidProvider(string $provider): bool
    {
        return in_array($provider, self::ALLOWED_PROVIDERS, true);
    }

    /**
     * リクエストからモデル値を解決する（trim）。
     *
     * allModelIds はバリデーションで使用するため、ここでは trim のみ行う。
     */
    private function resolveModelValue(Request $request): string
    {
        $model = trim((string) $request->request->get('model', 'gpt-4o'));
        if ($model === '') {
            return 'gpt-4o';
        }

        return $model;
    }

    /**
     * モデル値を検証する。
     *
     * - 文字数 128 以下（Entity length 128）
     * - allModelIds に存在するか、ただし現在 DB の config.getModel() と同一の旧モデルは許容
     * - provider/model の組み合わせが有効か（isValidModel 相当）
     *
     * @return string|null エラー時はメッセージ、正常時は null
     */
    private function validateModelValue(string $model, string $provider, Config $config, array $allModelIds, array $modelsByProvider): ?string
    {
        if (mb_strlen($model) > self::MODEL_MAX_LENGTH) {
            return 'モデル名が長すぎます。';
        }

        if ($this->isUnknownNewModel($model, $config, $allModelIds)) {
            return sprintf('モデル「%s」は利用できません。', $model);
        }

        if (!$this->isValidModel($provider, $model, $config, $modelsByProvider)) {
            return sprintf('モデル「%s」はプロバイダ「%s」で利用できません。', $model, $provider);
        }

        return null;
    }

    /**
     * 新規に存在しないモデルかを判定する。
     *
     * 現在の config.getModel() と同一なら旧モデルとして許容する。
     */
    private function isUnknownNewModel(string $model, Config $config, array $allModelIds): bool
    {
        if ($model === $config->getModel()) {
            return false;
        }

        return !in_array($model, $allModelIds, true);
    }

    /**
     * provider と model の組み合わせが有効か検証する。
     *
     * modelsByProvider[provider] の中に model が含まれるかで判定。
     * 現在の config と同一の旧モデルは後方互換として許容する。
     */
    private function isValidModel(string $provider, string $model, Config $config, array $modelsByProvider): bool
    {
        if ($model === $config->getModel()) {
            return true;
        }

        $providerModels = $modelsByProvider[$provider]['models'] ?? [];
        $providerModelIds = array_column($providerModels, 'id');

        return in_array($model, $providerModelIds, true);
    }

    /**
     * リクエストから基本設定を Config に反映する。
     *
     * max_tokens は DB(Config) で管理し、管理画面から編集可能。
     * provider/model は事前にバリデーション済みの値を用いる。
     */
    private function applySettingsFromRequest(Request $request, Config $config, string $provider, string $model): void
    {
        $config->setIsEnabled((int) $request->request->get('is_enabled', '0'));
        $config->setProvider($provider);
        $config->setModel($model);
        $rawMaxTokens = $request->request->get('max_tokens', null);
        if ($rawMaxTokens !== null && $rawMaxTokens !== '') {
            $config->setMaxTokens((int) $rawMaxTokens);
        }
        $config->setResponseMode((string) $request->request->get('response_mode', 'hybrid'));
        $this->applyApiKeysFromRequest($request, $config);
        $this->applySystemPromptFromRequest($request, $config);
        $this->applyMcpAccessFromRequest($request, $config);
    }

    /**
     * 外部 AI 接続設定（トークン・許可オリジン）をリクエストから反映する。
     *
     * トークンは空文字で上書きしない（既存を保つ）。
     * 明示的な解除は `mcp_access_token_clear` チェックボックスで行う。
     */
    private function applyMcpAccessFromRequest(Request $request, Config $config): void
    {
        if ($request->request->has('mcp_access_token_clear')) {
            $config->setMcpAccessToken(null);
        }

        if ($request->request->has('mcp_access_token')) {
            $token = trim((string) $request->request->get('mcp_access_token', ''));
            if ($token !== '') {
                // DB には暗号文で保存する（#32）。既存の平文トークンは
                // 読み出し側（McpAccessPolicy）がそのまま受け付ける。
                $config->setMcpAccessToken($this->encryptApiKey($token));
            }
        }

        if ($request->request->has('mcp_allowed_origins')) {
            $config->setMcpAllowedOrigins((string) $request->request->get('mcp_allowed_origins', ''));
        }

        // 検証済みの支払方法 ID。空文字は「未設定」（注文ツールを閉じる）。
        if ($request->request->has('mcp_order_payment_id')) {
            $raw = trim((string) $request->request->get('mcp_order_payment_id', ''));
            $config->setMcpOrderPaymentId($raw === '' ? null : (int) $raw);
        }

        // MCP の商品除外設定（#41）。カテゴリは複数選択。未送信は「選択なし」。
        $all = $request->request->all();
        $excludedCategoryIds = $all['mcp_excluded_category_ids'] ?? [];
        $config->setMcpExcludedCategoryIds(is_array($excludedCategoryIds) ? $excludedCategoryIds : []);
        $config->setMcpExcludeDownloadProducts(
            $request->request->has('mcp_exclude_download_products') ? 1 : 0
        );

        // CIMD（client_id が https URL のクライアント）の取得を許可するか（#34）。
        // チェックボックスなので、外れていれば 0（拒否）。
        $config->setMcpOAuthCimdEnabled($request->request->has('mcp_oauth_cimd_enabled') ? 1 : 0);

        // DCR（POST /oauth/register での新規クライアント登録）を許可するか（#29）。
        // チェックボックスなので、外れていれば 0（拒否）。登録済みクライアントと
        // 既定クライアントの利用はこの設定に影響されない。
        $config->setMcpOAuthDcrEnabled($request->request->has('mcp_oauth_dcr_enabled') ? 1 : 0);

        // 外部 AI 接続（MCP）の公開設定。チェックボックスなので、外れていれば 0（停止）。
        // 停止中は /mcp・Discovery・OAuth の入口がすべて 404 になる（McpAvailability）。
        $config->setMcpEnabled($request->request->has('mcp_enabled') ? 1 : 0);

        // ChatGPT プラグインのガイドライン（禁止品目・物理商品・全年齢）の確認。
        // 未確認（0）の店舗はゲートウェイの掲載対象外（Discovery の termsAcknowledged が false）。
        $config->setMcpTermsAcknowledged(
            $request->request->has('mcp_terms_acknowledged') ? 1 : 0
        );
    }

    /**
     * API キーをリクエストから反映する（空文字は上書きしない、保存時に暗号化）。
     */
    private function applyApiKeysFromRequest(Request $request, Config $config): void
    {
        $openai = (string) $request->request->get('api_key_openai', '');
        if ($openai !== '') {
            $config->setApiKeyOpenai($this->encryptApiKey($openai));
        }

        $anthropic = (string) $request->request->get('api_key_anthropic', '');
        if ($anthropic !== '') {
            $config->setApiKeyAnthropic($this->encryptApiKey($anthropic));
        }

        $gemini = (string) $request->request->get('api_key_gemini', '');
        if ($gemini !== '') {
            $config->setApiKeyGemini($this->encryptApiKey($gemini));
        }
    }

    private function encryptApiKey(string $plain): string
    {
        if ($this->apiKeyEncryptor === null) {
            return $plain;
        }

        return $this->apiKeyEncryptor->encrypt($plain);
    }

    /**
     * システムプロンプトをリクエストから反映する（空文字は上書きしない）。
     */
    private function applySystemPromptFromRequest(Request $request, Config $config): void
    {
        $prompt = (string) $request->request->get('system_prompt', '');
        if ($prompt !== '') {
            $config->setSystemPrompt($prompt);
        }
    }

    /**
     * ai_models.json を読み込み、プロバイダ別のモデル定義を返す。
     *
     * AiModelRegistry を優先して再利用し、二重実装を解消。
     * フォールバックとして従来の file_get_contents 経由も維持（Registry 未注入やテスト時の後方互換）。
     *
     * @return array<string, array{name: string, api_base: string, models: array<int, array{
     *               id: string, name: string, description: string, supports_tools: bool,
     *               cost_tier: string, is_default: bool}>}>
     */
    private function loadAiModels(): array
    {
        // 優先: AiModelRegistry 経由（単一ソース、バリデーション済み）
        if ($this->aiModelRegistry !== null) {
            try {
                $all = $this->aiModelRegistry->getAll();
                if (isset($all['providers']) && is_array($all['providers'])) {
                    return $all['providers'];
                }
            } catch (\Throwable $e) {
                // フォールバックへ
            }
        }

        $path = $this->resolveAiModelsPath();
        if ($path === null) {
            return [];
        }

        if (!file_exists($path) || !is_readable($path)) {
            return [];
        }

        return $this->readProvidersFromJson($path);
    }

    /**
     * ai_models.json の絶対パスを解決する。
     *
     * getParameter はテスト時にモックされるため失敗時は null を返す。
     */
    private function resolveAiModelsPath(): ?string
    {
        try {
            $projectDir = $this->getParameter('kernel.project_dir');
        } catch (\Throwable $e) {
            return null;
        }

        // Registry 委譲が優先のため、フォールバック経路のみ PluginData を先頭に追加
        $candidates = [
            $projectDir . '/app/PluginData/AiChatAssistant42/ai_models.json',
            $projectDir . '/app/Plugin/AiChatAssistant42/Resource/config/ai_models.json',
            $projectDir . '/Resource/config/ai_models.json',
        ];
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * JSON ファイルから providers 配列を読み込む。
     */
    private function readProvidersFromJson(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return [];
        }

        return $decoded['providers'] ?? [];
    }

    /**
     * モデル定義から全モデル ID の平坦配列を抽出する。
     *
     * @param array<string, array{models?: array}> $modelsByProvider
     *
     * @return string[]
     */
    private function extractAllModelIds(array $modelsByProvider): array
    {
        $ids = [];
        foreach ($modelsByProvider as $provider) {
            foreach ($provider['models'] ?? [] as $model) {
                if (isset($model['id'])) {
                    $ids[] = $model['id'];
                }
            }
        }

        return $ids;
    }

    /**
     * 接続トークンのマスク表示（復号後の平文の末尾 4 文字）。
     *
     * DB には暗号文を保存するため、表示前に復号する（#32）。
     * 復号できない場合は暗号文の末尾を見せず、伏せ字だけにする。
     */
    private function getMaskedMcpToken(?string $stored): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }

        $plain = $this->apiKeyEncryptor?->decrypt($stored) ?? $stored;
        if ($plain === $stored && $this->apiKeyEncryptor?->isEncrypted($stored) === true) {
            return '••••';
        }

        return '••••' . substr($plain, -4);
    }

    /**
     * 暗号化された API キーを復号してマスク表示用に整形する.
     */
    private function getMaskedApiKey(?string $encrypted): string
    {
        if ($encrypted === null || $encrypted === '') {
            return '';
        }

        $plain = $this->apiKeyEncryptor?->decrypt($encrypted) ?? $encrypted;
        if ($plain === '') {
            $plain = $encrypted;
        }

        $len = strlen($plain);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return substr($plain, 0, 7) . '...' . substr($plain, -4);
    }

    // TODO: DashboardDataProvider への委譲で根本解消
}
