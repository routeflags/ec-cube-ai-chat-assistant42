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

use Plugin\AiChatAssistant42\Service\AiAgent\OpenAiAgent;
use Plugin\AiChatAssistant42\Service\AiAgentFactory;
use Plugin\AiChatAssistant42\Service\AiModelRegistry;
use PHPUnit\Framework\TestCase;

/**
 * OpenAiAgent の Capability Matrix 対応テスト。
 *
 * gpt-5 系では tools 併用時に reasoning_effort を除去し、
 * gpt-4o 系では維持されることを検証する。
 */
class OpenAiAgentTest extends TestCase
{
    private string $configPath;

    protected function setUp(): void
    {
        $candidates = [
            dirname(__DIR__, 6) . '/app/Plugin/AiChatAssistant42/Resource/config/ai_models.json',
            dirname(__DIR__, 4) . '/Resource/config/ai_models.json',
            dirname(__DIR__, 3) . '/Resource/config/ai_models.json',
        ];
        $found = null;
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $found = $candidate;
                break;
            }
        }
        $this->configPath = $found ?? $candidates[1];
    }

    // ================================================================
    //  Helper: private buildRequestPayload を Reflection で呼び出す
    // ================================================================

    /**
     * @param array<int, array{role: string, content: string}> $messages
     * @param array<int, mixed> $tools
     * @return array<string, mixed>
     */
    private function invokeBuildPayload(OpenAiAgent $agent, array $messages, array $tools): array
    {
        $ref = new \ReflectionMethod($agent, 'buildRequestPayload');
        $ref->setAccessible(true);
        return $ref->invoke($agent, $messages, $tools);
    }

    private function createDummyMessages(): array
    {
        return [
            ['role' => 'user', 'content' => 'hello'],
        ];
    }

    private function createDummyTools(): array
    {
        return [
            [
                'type' => 'function',
                'function' => [
                    'name' => 'search_products',
                    'description' => 'search',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => new \stdClass(),
                    ],
                ],
            ],
        ];
    }

    // ================================================================
    //  gpt-5 + tools あり => reasoning 除去
    // ================================================================

    public function testGpt56WithToolsStripsReasoningEffort(): void
    {
        $registry = new AiModelRegistry($this->configPath);
        $agent = new OpenAiAgent('test-key', 'gpt-5.4', 4096, '', 'https://api.openai.com/v1', 'medium', $registry);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertArrayNotHasKey('reasoning_effort', $payload, 'gpt-5.4 + tools では reasoning_effort が除去されるべき');
        self::assertArrayNotHasKey('reasoningEffort', $payload, 'gpt-5.4 + tools では reasoningEffort が除去されるべき');
        self::assertArrayHasKey('tools', $payload);
        self::assertArrayHasKey('max_completion_tokens', $payload);
        self::assertArrayNotHasKey('max_tokens', $payload);
    }

    public function testGpt56TerraWithToolsStripsReasoningEffort(): void
    {
        $registry = new AiModelRegistry($this->configPath);
        $agent = new OpenAiAgent('test-key', 'gpt-5.4-mini', 4096, '', 'https://api.openai.com/v1', 'high', $registry);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertArrayNotHasKey('reasoning_effort', $payload);
        self::assertArrayNotHasKey('reasoningEffort', $payload);
    }

    public function testGpt56LunaWithToolsStripsReasoningEffort(): void
    {
        $registry = new AiModelRegistry($this->configPath);
        $agent = new OpenAiAgent('test-key', 'gpt-5.4-nano', 4096, '', 'https://api.openai.com/v1', 'low', $registry);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertArrayNotHasKey('reasoning_effort', $payload);
        self::assertArrayNotHasKey('reasoningEffort', $payload);
    }

    // ================================================================
    //  gpt-5 without tools => reasoning 維持
    // ================================================================

    public function testGpt56WithoutToolsKeepsReasoningEffort(): void
    {
        $registry = new AiModelRegistry($this->configPath);
        $agent = new OpenAiAgent('test-key', 'gpt-5.4', 4096, '', 'https://api.openai.com/v1', 'medium', $registry);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), []);

        self::assertArrayHasKey('reasoning_effort', $payload, 'gpt-5.4 tools なしでは reasoning は維持されるべき');
        self::assertSame('medium', $payload['reasoning_effort']);
        self::assertArrayNotHasKey('tools', $payload);
    }

    // ================================================================
    //  gpt-4o 系 + tools あり => reasoning 維持
    // ================================================================

    public function testGpt4oWithToolsKeepsReasoningEffort(): void
    {
        $registry = new AiModelRegistry($this->configPath);
        $agent = new OpenAiAgent('test-key', 'gpt-4o', 4096, '', 'https://api.openai.com/v1', 'medium', $registry);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertArrayHasKey('reasoning_effort', $payload, 'gpt-4o は tools 併用でも reasoning を維持すべき');
        self::assertSame('medium', $payload['reasoning_effort']);
        self::assertArrayHasKey('max_tokens', $payload);
        self::assertArrayNotHasKey('max_completion_tokens', $payload);
    }

    public function testGpt4oMiniWithToolsKeepsReasoningEffort(): void
    {
        $registry = new AiModelRegistry($this->configPath);
        $agent = new OpenAiAgent('test-key', 'gpt-4o-mini', 4096, '', 'https://api.openai.com/v1', 'low', $registry);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertArrayHasKey('reasoning_effort', $payload);
        self::assertSame('low', $payload['reasoning_effort']);
    }

    // ================================================================
    //  reasoning 未設定 => キー自体が出ない
    // ================================================================

    public function testNoReasoningEffortDoesNotAddKeysEvenForGpt4o(): void
    {
        $registry = new AiModelRegistry($this->configPath);
        $agent = new OpenAiAgent('test-key', 'gpt-4o', 4096, '', 'https://api.openai.com/v1', null, $registry);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertArrayNotHasKey('reasoning_effort', $payload);
        self::assertArrayNotHasKey('reasoningEffort', $payload);
    }

    // ================================================================
    //  フォールバック: Registry なしでも JSON 直接読み込みで同様に動作
    // ================================================================

    public function testFallbackWithoutRegistryStripsReasoningForGpt56WithTools(): void
    {
        // Registry を渡さずフォールバック経路をテスト
        $agent = new OpenAiAgent('test-key', 'gpt-5.4', 4096, '', 'https://api.openai.com/v1', 'medium', null);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertArrayNotHasKey('reasoning_effort', $payload);
        self::assertArrayNotHasKey('reasoningEffort', $payload);
    }

    public function testFallbackWithoutRegistryKeepsReasoningForGpt4oWithTools(): void
    {
        $agent = new OpenAiAgent('test-key', 'gpt-4o', 4096, '', 'https://api.openai.com/v1', 'medium', null);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertArrayHasKey('reasoning_effort', $payload);
    }

    // ================================================================
    //  setter 経由での reasoning 変更
    // ================================================================

    public function testSetReasoningEffortDynamicallyAffectsPayload(): void
    {
        $registry = new AiModelRegistry($this->configPath);
        $agent = new OpenAiAgent('test-key', 'gpt-4o', 4096, '', 'https://api.openai.com/v1', null, $registry);

        // 初期はなし
        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());
        self::assertArrayNotHasKey('reasoning_effort', $payload);

        // setter で追加
        $agent->setReasoningEffort('high');
        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());
        self::assertSame('high', $payload['reasoning_effort']);

        // null に戻す
        $agent->setReasoningEffort(null);
        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());
        self::assertArrayNotHasKey('reasoning_effort', $payload);
    }

    // ================================================================
    //  max_completion_tokens 維持の検証
    // ================================================================

    public function testMaxTokensBranchStillWorks(): void
    {
        $registry = new AiModelRegistry($this->configPath);

        $agent54 = new OpenAiAgent('test-key', 'gpt-5.4', 2048, '', 'https://api.openai.com/v1', null, $registry);
        $payload54 = $this->invokeBuildPayload($agent54, $this->createDummyMessages(), []);
        self::assertSame(2048, $payload54['max_completion_tokens']);

        $agent4o = new OpenAiAgent('test-key', 'gpt-4o', 2048, '', 'https://api.openai.com/v1', null, $registry);
        $payload4o = $this->invokeBuildPayload($agent4o, $this->createDummyMessages(), []);
        self::assertSame(2048, $payload4o['max_tokens']);
    }

    // ================================================================
    //  JSON スキーマ簡易検証
    // ================================================================

    public function testAiModelsJsonIsValidAndContainsCapability(): void
    {
        $raw = file_get_contents($this->configPath);
        self::assertNotFalse($raw);

        $decoded = json_decode($raw, true);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('providers', $decoded);
        self::assertArrayHasKey('openai', $decoded['providers']);

        $models = $decoded['providers']['openai']['models'];
        $byId = [];
        foreach ($models as $model) {
            $byId[$model['id']] = $model;
        }

        // 必須モデルが存在し、capability が正しく設定されている
        self::assertArrayHasKey('gpt-5.4', $byId);
        self::assertFalse($byId['gpt-5.4']['supports_reasoning_with_tools'], 'gpt-5.4 は false であるべき');

        self::assertArrayHasKey('gpt-5.4-mini', $byId);
        self::assertFalse($byId['gpt-5.4-mini']['supports_reasoning_with_tools']);

        self::assertArrayHasKey('gpt-5.4-nano', $byId);
        self::assertFalse($byId['gpt-5.4-nano']['supports_reasoning_with_tools']);

        self::assertArrayHasKey('gpt-4o', $byId);
        self::assertTrue($byId['gpt-4o']['supports_reasoning_with_tools'], 'gpt-4o は true であるべき');

        self::assertArrayHasKey('gpt-4o-mini', $byId);
        self::assertTrue($byId['gpt-4o-mini']['supports_reasoning_with_tools']);

        // 全 openai モデルが supports_tools と supports_reasoning_with_tools を持つ
        foreach ($models as $model) {
            self::assertArrayHasKey('supports_tools', $model, "Model {$model['id']} は supports_tools を持つべき");
            self::assertArrayHasKey('supports_reasoning_with_tools', $model, "Model {$model['id']} は supports_reasoning_with_tools を持つべき");
            self::assertIsBool($model['supports_tools']);
            self::assertIsBool($model['supports_reasoning_with_tools']);
        }
    }

    // ================================================================
    //  AiModelRegistry の新メソッド検証
    // ================================================================

    public function testRegistrySupportsReasoningWithToolsMethod(): void
    {
        $registry = new AiModelRegistry($this->configPath);

        self::assertFalse($registry->supportsReasoningWithTools('openai', 'gpt-5.4'));
        self::assertFalse($registry->supportsReasoningWithTools('openai', 'gpt-5.4-mini'));
        self::assertFalse($registry->supportsReasoningWithTools('openai', 'gpt-5.4-nano'));
        self::assertTrue($registry->supportsReasoningWithTools('openai', 'gpt-4o'));
        self::assertTrue($registry->supportsReasoningWithTools('openai', 'gpt-4o-mini'));
        // 未知モデルは true（デグレ防止）
        self::assertTrue($registry->supportsReasoningWithTools('openai', 'unknown-model-xyz'));
        // 未知プロバイダも true
        self::assertTrue($registry->supportsReasoningWithTools('unknown_provider', 'gpt-4o'));
    }

    public function testRegistryGetModelAndSupportsTools(): void
    {
        $registry = new AiModelRegistry($this->configPath);

        $model = $registry->getModel('openai', 'gpt-4o');
        self::assertIsArray($model);
        self::assertSame('gpt-4o', $model['id']);

        self::assertNull($registry->getModel('openai', 'nonexistent'));
        self::assertNull($registry->getModel('unknown', 'gpt-4o'));

        self::assertTrue($registry->supportsTools('openai', 'gpt-4o'));
        self::assertFalse($registry->supportsTools('openai', 'nonexistent'));
        self::assertFalse($registry->supportsTools('unknown', 'gpt-4o'));
    }

    // ================================================================
    //  gpt-6 系: max_completion_tokens と tools 併用時の reasoning_effort="none"
    // ================================================================

    /**
     * gpt-6 系のモデル定義を持つ一時 ai_models.json で Registry を作る。
     *
     * @param array<int, array<string, mixed>> $models
     * @return array{0: AiModelRegistry, 1: string}
     */
    private function createRegistryFromModels(array $models): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ai_models_gpt6_');
        file_put_contents($tmp, json_encode([
            'version' => '2.0.0',
            'providers' => [
                'openai' => [
                    'name' => 'OpenAI',
                    'api_base' => 'https://api.openai.com/v1',
                    'models' => $models,
                ],
            ],
        ], JSON_UNESCAPED_UNICODE));

        return [new AiModelRegistry($tmp), $tmp];
    }

    /**
     * gpt-6-luna のモデル定義（同梱一覧と同じフィールド構成）。
     *
     * @return array<string, mixed>
     */
    private function gpt6LunaDefinition(): array
    {
        return [
            'id' => 'gpt-6-luna',
            'name' => 'GPT-6 Luna',
            'description' => 'gpt-6 test model',
            'supports_tools' => true,
            'supports_reasoning_with_tools' => false,
            'reasoning_effort_with_tools' => 'none',
            'max_tokens_param' => 'max_completion_tokens',
            'cost_tier' => 'low',
            'is_default' => false,
        ];
    }

    public function testGpt6LunaUsesMaxCompletionTokensAndReasoningNoneWithTools(): void
    {
        [$registry, $tmp] = $this->createRegistryFromModels([
            $this->gpt6LunaDefinition(),
        ]);

        try {
            $agent = new OpenAiAgent('test-key', 'gpt-6-luna', 400, '', 'https://api.openai.com/v1', null, $registry);
            $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

            self::assertArrayHasKey('max_completion_tokens', $payload);
            self::assertSame(400, $payload['max_completion_tokens']);
            self::assertArrayNotHasKey('max_tokens', $payload, 'gpt-6 は max_tokens を受け付けない');
            self::assertSame('none', $payload['reasoning_effort'] ?? null, 'tools 併用時は reasoning_effort=none が必須');
            self::assertArrayHasKey('tools', $payload);
        } finally {
            @unlink($tmp);
        }
    }

    public function testGpt6LunaWithoutToolsDoesNotAddReasoningEffort(): void
    {
        [$registry, $tmp] = $this->createRegistryFromModels([
            $this->gpt6LunaDefinition(),
        ]);

        try {
            $agent = new OpenAiAgent('test-key', 'gpt-6-luna', 400, '', 'https://api.openai.com/v1', null, $registry);
            $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), []);

            self::assertArrayHasKey('max_completion_tokens', $payload);
            self::assertArrayNotHasKey('reasoning_effort', $payload);
        } finally {
            @unlink($tmp);
        }
    }

    public function testGpt5StillStripsReasoningWithToolsViaRegistryField(): void
    {
        [$registry, $tmp] = $this->createRegistryFromModels([
            [
                'id' => 'gpt-5-legacy',
                'name' => 'GPT-5 legacy',
                'description' => 'gpt-5-legacy test model',
                'supports_tools' => true,
                'supports_reasoning_with_tools' => false,
                'max_tokens_param' => 'max_completion_tokens',
                'cost_tier' => 'high',
                'is_default' => false,
            ],
        ]);

        try {
            $agent = new OpenAiAgent('test-key', 'gpt-5-legacy', 4096, '', 'https://api.openai.com/v1', 'medium', $registry);
            $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

            self::assertArrayNotHasKey('reasoning_effort', $payload);
            self::assertArrayHasKey('max_completion_tokens', $payload);
        } finally {
            @unlink($tmp);
        }
    }

    public function testRegistryGetReasoningEffortWithTools(): void
    {
        [$registry, $tmp] = $this->createRegistryFromModels([
            $this->gpt6LunaDefinition(),
            [
                'id' => 'gpt-4o',
                'name' => 'GPT-4o',
                'description' => 'gpt-4o',
                'supports_tools' => true,
                'supports_reasoning_with_tools' => true,
                'cost_tier' => 'medium',
                'is_default' => false,
            ],
        ]);

        try {
            self::assertSame('none', $registry->getReasoningEffortWithTools('openai', 'gpt-6-luna'));
            self::assertNull($registry->getReasoningEffortWithTools('openai', 'gpt-4o'));
            self::assertNull($registry->getReasoningEffortWithTools('openai', 'unknown'));
            self::assertNull($registry->getReasoningEffortWithTools('anthropic', 'gpt-6-luna'));
        } finally {
            @unlink($tmp);
        }
    }

    public function testFactoryPassesRegistryToOpenAiAgent(): void
    {
        [$registry, $tmp] = $this->createRegistryFromModels([
            $this->gpt6LunaDefinition(),
        ]);

        try {
            $factory = new AiAgentFactory(null, $registry);
            $agent = $factory->create('openai', 'test-key', 'gpt-6-luna', 400);
            self::assertInstanceOf(OpenAiAgent::class, $agent);
            $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());
            self::assertSame('none', $payload['reasoning_effort'] ?? null);
            self::assertArrayHasKey('max_completion_tokens', $payload);
        } finally {
            @unlink($tmp);
        }
    }

    public function testRegistryBackwardCompatibilityWhenKeyMissing(): void
    {
        // 一時ファイルで supports_reasoning_with_tools が欠損したモデルをテスト
        $tmp = tempnam(sys_get_temp_dir(), 'ai_test_');
        file_put_contents($tmp, json_encode([
            'version' => '0.0.1',
            'providers' => [
                'openai' => [
                    'name' => 'OpenAI',
                    'api_base' => 'https://api.openai.com/v1',
                    'models' => [
                        [
                            'id' => 'gpt-test',
                            'name' => 'Test',
                            'description' => 'test',
                            'supports_tools' => true,
                            'cost_tier' => 'low',
                            'is_default' => true,
                            // supports_reasoning_with_tools を意図的に省略
                        ],
                    ],
                ],
            ],
        ]));

        try {
            $registry = new AiModelRegistry($tmp);
            // キー欠損は true（後方互換）であるべき
            self::assertTrue($registry->supportsReasoningWithTools('openai', 'gpt-test'));
        } finally {
            @unlink($tmp);
        }
    }

    // ================================================================
    //  max_tokens_param のデータ駆動化（前方一致列挙の廃止）
    // ================================================================

    public function testMaxTokensParamIsNotDerivedFromModelNamePrefix(): void
    {
        // 旧実装の前方一致リスト（gpt-5 / gpt-6 / o1 / o3）に含まれる名前でも、
        // データが max_tokens なら max_tokens を送る（名前列挙をやめたことの根拠）。
        [$registry, $tmp] = $this->createRegistryFromModels([
            [
                'id' => 'gpt-5',
                'name' => 'GPT-5',
                'description' => 'max_tokens_param 未設定',
                'supports_tools' => true,
                'supports_reasoning_with_tools' => false,
                'cost_tier' => 'high',
                'is_default' => false,
            ],
        ]);

        try {
            $agent = new OpenAiAgent('test-key', 'gpt-5', 2048, '', 'https://api.openai.com/v1', null, $registry);
            $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), []);

            self::assertSame(2048, $payload['max_tokens']);
            self::assertArrayNotHasKey('max_completion_tokens', $payload);
        } finally {
            @unlink($tmp);
        }
    }

    public function testMaxTokensParamFollowsDataForNewModelName(): void
    {
        // 前方一致リストに無い名前でも、max_tokens_param が max_completion_tokens なら切り替わる。
        [$registry, $tmp] = $this->createRegistryFromModels([
            [
                'id' => 'next-gen-model',
                'name' => 'Next Gen',
                'description' => '将来の名前のモデル',
                'supports_tools' => true,
                'supports_reasoning_with_tools' => false,
                'reasoning_effort_with_tools' => 'none',
                'max_tokens_param' => 'max_completion_tokens',
                'cost_tier' => 'low',
                'is_default' => false,
            ],
        ]);

        try {
            $agent = new OpenAiAgent('test-key', 'next-gen-model', 512, '', 'https://api.openai.com/v1', null, $registry);
            $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

            self::assertSame(512, $payload['max_completion_tokens']);
            self::assertArrayNotHasKey('max_tokens', $payload);
            self::assertSame('none', $payload['reasoning_effort'] ?? null);
        } finally {
            @unlink($tmp);
        }
    }

    public function testBundledCatalogGpt6LunaSendsMaxCompletionTokensAndReasoningNone(): void
    {
        $registry = new AiModelRegistry($this->configPath);
        $agent = new OpenAiAgent('test-key', 'gpt-6-luna', 400, '', 'https://api.openai.com/v1', null, $registry);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertSame(400, $payload['max_completion_tokens']);
        self::assertArrayNotHasKey('max_tokens', $payload);
        self::assertSame('none', $payload['reasoning_effort'] ?? null);
        self::assertArrayHasKey('tools', $payload);
    }

    public function testFallbackWithoutRegistryUsesBundledJsonForGpt6Luna(): void
    {
        // Registry 未注入でも同梱 JSON の max_tokens_param / reasoning_effort_with_tools を読む
        $agent = new OpenAiAgent('test-key', 'gpt-6-luna', 400, '', 'https://api.openai.com/v1', null, null);

        $payload = $this->invokeBuildPayload($agent, $this->createDummyMessages(), $this->createDummyTools());

        self::assertSame(400, $payload['max_completion_tokens']);
        self::assertArrayNotHasKey('max_tokens', $payload);
        self::assertSame('none', $payload['reasoning_effort'] ?? null);
    }

    public function testBundledCatalogMaxTokensParamMatchesExistingBehavior(): void
    {
        $registry = new AiModelRegistry($this->configPath);

        // 既存モデルの送信パラメータは従来どおり（gpt-5 系は max_completion_tokens、gpt-4o 系は max_tokens）
        foreach (['gpt-5.4', 'gpt-5.4-mini', 'gpt-5.4-nano', 'gpt-6-sol', 'gpt-6.1-terra', 'gpt-6-luna'] as $modelId) {
            self::assertSame('max_completion_tokens', $registry->getMaxTokensParam('openai', $modelId), $modelId);
        }
        foreach (['gpt-4o', 'gpt-4o-mini'] as $modelId) {
            self::assertSame('max_tokens', $registry->getMaxTokensParam('openai', $modelId), $modelId);
        }
    }

    public function testRegistryGetMaxTokensParamFallsBackToDefault(): void
    {
        [$registry, $tmp] = $this->createRegistryFromModels([
            [
                'id' => 'no-param',
                'name' => 'No param',
                'description' => 'max_tokens_param なし',
                'supports_tools' => true,
                'cost_tier' => 'low',
                'is_default' => false,
            ],
            [
                'id' => 'invalid-param',
                'name' => 'Invalid param',
                'description' => 'max_tokens_param が許可外',
                'supports_tools' => true,
                'max_tokens_param' => 'token_limit',
                'cost_tier' => 'low',
                'is_default' => false,
            ],
        ]);

        try {
            self::assertSame('max_tokens', $registry->getMaxTokensParam('openai', 'no-param'));
            self::assertSame('max_tokens', $registry->getMaxTokensParam('openai', 'invalid-param'));
            self::assertSame('max_tokens', $registry->getMaxTokensParam('openai', 'unknown-model'));
            self::assertSame('max_tokens', $registry->getMaxTokensParam('anthropic', 'gpt-6-luna'));
        } finally {
            @unlink($tmp);
        }
    }
}
