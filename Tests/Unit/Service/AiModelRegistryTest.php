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

use Plugin\AiChatAssistant42\Service\AiModelRegistry;
use PHPUnit\Framework\TestCase;

/**
 * AiModelRegistry の単体テスト。
 *
 * ai_models.json の読み込み・プロバイダ参照・モデル検証を検証する。
 */
class AiModelRegistryTest extends TestCase
{
    private AiModelRegistry $registry;

    protected function setUp(): void
    {
        // EC-CUBE ルート (app/Plugin/...) とプラグイン単体リポジトリ (Resource/...) の両方に対応
        $candidates = [
            dirname(__DIR__, 6) . '/app/Plugin/AiChatAssistant42/Resource/config/ai_models.json',
            dirname(__DIR__, 4) . '/Resource/config/ai_models.json',
            dirname(__DIR__, 3) . '/Resource/config/ai_models.json',
        ];
        $configPath = null;
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                $configPath = $candidate;
                break;
            }
        }
        if ($configPath === null) {
            $configPath = $candidates[0];
        }
        $this->registry = new AiModelRegistry($configPath);
    }

    // ================================================================
    //  getProviders
    // ================================================================

    public function testGetProvidersReturnsAllRegisteredProviders(): void
    {
        $providers = $this->registry->getProviders();

        $this->assertIsArray($providers);
        $this->assertCount(3, $providers);

        $keys = array_column($providers, 'key');
        $this->assertContains('openai', $keys);
        $this->assertContains('anthropic', $keys);
        $this->assertContains('gemini', $keys);
    }

    public function testGetProvidersIncludesModelCount(): void
    {
        $providers = $this->registry->getProviders();

        foreach ($providers as $provider) {
            $this->assertArrayHasKey('model_count', $provider);
            $this->assertGreaterThanOrEqual(1, $provider['model_count']);
        }
    }

    public function testGetProvidersIncludesNameAndApiBase(): void
    {
        $providers = $this->registry->getProviders();

        foreach ($providers as $provider) {
            $this->assertArrayHasKey('name', $provider);
            $this->assertArrayHasKey('api_base', $provider);
            $this->assertNotEmpty($provider['name']);
        }
    }

    // ================================================================
    //  getModels
    // ================================================================

    public function testGetModelsReturnsModelsForOpenAi(): void
    {
        $models = $this->registry->getModels('openai');

        $this->assertIsArray($models);
        $this->assertNotEmpty($models);
        // 8 models: GPT-6 系 3 (sol / 6.1-terra / luna) + GPT-5 系 3 (5.4) + GPT-4o 系 2 — gpt-4o must exist but not necessarily first
        $ids = array_column($models, 'id');
        $this->assertContains('gpt-4o', $ids);
        $this->assertContains('gpt-6-luna', $ids);
        $this->assertCount(8, $models);
    }

    public function testGetModelsReturnsModelsForAnthropic(): void
    {
        $models = $this->registry->getModels('anthropic');

        $this->assertIsArray($models);
        $this->assertNotEmpty($models);
        $this->assertStringContainsString('claude', $models[0]['id']);
    }

    public function testGetModelsReturnsModelsForGemini(): void
    {
        $models = $this->registry->getModels('gemini');

        $this->assertIsArray($models);
        $this->assertNotEmpty($models);
        $this->assertStringContainsString('gemini', $models[0]['id']);
    }

    public function testGetModelsReturnsEmptyArrayForUnknownProvider(): void
    {
        $models = $this->registry->getModels('nonexistent_provider');

        $this->assertIsArray($models);
        $this->assertEmpty($models);
    }

    public function testGetModelsReturnsRequiredFields(): void
    {
        $models = $this->registry->getModels('openai');

        foreach ($models as $model) {
            $this->assertArrayHasKey('id', $model);
            $this->assertArrayHasKey('name', $model);
            $this->assertArrayHasKey('description', $model);
            // max_tokens は DB 管理へ移行のため JSON から削除（任意）
            // $this->assertArrayHasKey('max_tokens', $model);
            $this->assertArrayHasKey('supports_tools', $model);
            $this->assertArrayHasKey('cost_tier', $model);
            $this->assertArrayHasKey('is_default', $model);
        }
    }

    // ================================================================
    //  getDefaultModel
    // ================================================================

    public function testGetDefaultModelReturnsDefaultForOpenAi(): void
    {
        $model = $this->registry->getDefaultModel('openai');

        $this->assertEquals('gpt-4o', $model);
    }

    public function testGetDefaultModelReturnsDefaultForAnthropic(): void
    {
        $model = $this->registry->getDefaultModel('anthropic');

        $this->assertStringContainsString('claude-sonnet', $model);
    }

    public function testGetDefaultModelReturnsDefaultForGemini(): void
    {
        $model = $this->registry->getDefaultModel('gemini');

        $this->assertStringContainsString('gemini', $model);
    }

    public function testGetDefaultModelReturnsNullForUnknownProvider(): void
    {
        $model = $this->registry->getDefaultModel('nonexistent_provider');

        $this->assertNull($model);
    }

    // ================================================================
    //  isValidModel
    // ================================================================

    public function testIsValidModelReturnsTrueForKnownModel(): void
    {
        $this->assertTrue($this->registry->isValidModel('openai', 'gpt-4o'));
        $this->assertTrue($this->registry->isValidModel('openai', 'gpt-4o-mini'));
    }

    public function testIsValidModelReturnsFalseForUnknownModel(): void
    {
        $this->assertFalse($this->registry->isValidModel('openai', 'gpt-99'));
        $this->assertFalse($this->registry->isValidModel('openai', 'nonexistent'));
    }

    public function testIsValidModelReturnsFalseForUnknownProvider(): void
    {
        $this->assertFalse($this->registry->isValidModel('nonexistent_provider', 'gpt-4o'));
    }

    // ================================================================
    //  getVersion
    // ================================================================

    public function testGetVersionReturnsNonEmptyString(): void
    {
        $version = $this->registry->getVersion();

        $this->assertIsString($version);
        $this->assertNotEmpty($version);
    }

    // ================================================================
    //  getAll
    // ================================================================

    public function testGetAllReturnsCompleteConfig(): void
    {
        $all = $this->registry->getAll();

        $this->assertArrayHasKey('version', $all);
        $this->assertArrayHasKey('providers', $all);
        $this->assertCount(3, $all['providers']);
    }

    // ================================================================
    //  getApiBase
    // ================================================================

    public function testGetApiBaseReturnsUrlForKnownProvider(): void
    {
        $apiBase = $this->registry->getApiBase('openai');

        $this->assertIsString($apiBase);
        $this->assertStringStartsWith('https://', $apiBase);
    }

    public function testGetApiBaseReturnsNullForUnknownProvider(): void
    {
        $apiBase = $this->registry->getApiBase('nonexistent_provider');

        $this->assertNull($apiBase);
    }

    // ================================================================
    //  getProviderName
    // ================================================================

    public function testGetProviderNameReturnsNameForKnownProvider(): void
    {
        $name = $this->registry->getProviderName('openai');

        $this->assertEquals('OpenAI', $name);
    }

    public function testGetProviderNameReturnsNullForUnknownProvider(): void
    {
        $name = $this->registry->getProviderName('nonexistent_provider');

        $this->assertNull($name);
    }

    // ================================================================
    //  getAllModels
    // ================================================================

    public function testGetAllModelsReturnsFlattenedModelsFromAllProviders(): void
    {
        $allModels = $this->registry->getAllModels();

        $this->assertIsArray($allModels);
        // openai 8 + anthropic 7 + gemini 8 = 23
        $this->assertCount(23, $allModels);
    }

    public function testGetAllModelsIncludesProviderKeyForEachModel(): void
    {
        $allModels = $this->registry->getAllModels();

        foreach ($allModels as $model) {
            $this->assertArrayHasKey('provider', $model);
            $this->assertContains($model['provider'], ['openai', 'anthropic', 'gemini']);
        }
    }

    // ================================================================
    //  Constructor error cases
    // ================================================================

    public function testConstructorThrowsRuntimeExceptionForMissingFile(): void
    {
        $this->expectException(\RuntimeException::class);

        new AiModelRegistry('/nonexistent/path/ai_models.json');
    }

    public function testConstructorThrowsInvalidArgumentExceptionForMalformedJson(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        // Create a temporary file with invalid JSON
        $tempFile = tempnam(sys_get_temp_dir(), 'ai_test_');
        file_put_contents($tempFile, '{ invalid json }}');

        try {
            new AiModelRegistry($tempFile);
        } finally {
            @unlink($tempFile);
        }
    }

    public function testConstructorThrowsInvalidArgumentExceptionForMissingProvidersKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $tempFile = tempnam(sys_get_temp_dir(), 'ai_test_');
        file_put_contents($tempFile, json_encode(['version' => '1.0.0']));

        try {
            new AiModelRegistry($tempFile);
        } finally {
            @unlink($tempFile);
        }
    }

    public function testConstructorThrowsInvalidArgumentExceptionForNonArrayProviders(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $tempFile = tempnam(sys_get_temp_dir(), 'ai_test_');
        file_put_contents($tempFile, json_encode(['version' => '1.0.0', 'providers' => 'not-an-array']));

        try {
            new AiModelRegistry($tempFile);
        } finally {
            @unlink($tempFile);
        }
    }

    // ================================================================
    //  フォールバック（MJ03）
    // ================================================================

    public function testResolveConfigPathPrefersPluginDataOverResource(): void
    {
        $tmpBase = sys_get_temp_dir() . '/.ai_model_registry_test_' . uniqid('', true);
        $pluginDataPath = $tmpBase . '/app/PluginData/AiChatAssistant42/ai_models.json';
        $resourcePath = $tmpBase . '/app/Plugin/AiChatAssistant42/Resource/config/ai_models.json';

        // PluginData に 11モデル、Resource に 10モデルを用意
        $basePayload = json_decode(file_get_contents(dirname(__DIR__, 3) . '/Resource/config/ai_models.json'), true);
        $this->assertIsArray($basePayload);

        $payload11 = $basePayload;
        $payload11['providers']['openai']['models'][] = [
            'id' => 'gpt-test-extra',
            'name' => 'GPT Test Extra',
            'description' => 'extra for priority test',
            'supports_tools' => true,
            'cost_tier' => 'low',
            'is_default' => false,
        ];

        mkdir(dirname($pluginDataPath), 0775, true);
        mkdir(dirname($resourcePath), 0775, true);
        file_put_contents($pluginDataPath, json_encode($payload11, JSON_UNESCAPED_UNICODE));
        file_put_contents($resourcePath, json_encode($basePayload, JSON_UNESCAPED_UNICODE));

        try {
            // primary が PluginData の場合、Resource より優先されること
            $registry = new AiModelRegistry($pluginDataPath, $tmpBase);
            $this->assertCount(24, $registry->getAllModels(), 'PluginData 24 models should be preferred');
            $this->assertNotNull($registry->getModel('openai', 'gpt-test-extra'));
        } finally {
            $this->removeDir($tmpBase);
        }
    }

    public function testResolveConfigPathFallsBackToResourceWhenPluginDataMissing(): void
    {
        $tmpBase = sys_get_temp_dir() . '/.ai_model_registry_test_' . uniqid('', true);
        $pluginDataPath = $tmpBase . '/app/PluginData/AiChatAssistant42/ai_models.json';
        $resourcePath = $tmpBase . '/app/Plugin/AiChatAssistant42/Resource/config/ai_models.json';

        $basePayload = json_decode(file_get_contents(dirname(__DIR__, 3) . '/Resource/config/ai_models.json'), true);
        $this->assertIsArray($basePayload);

        // Resource のみ作成、PluginData は作成しない（欠落を再現）
        mkdir(dirname($resourcePath), 0775, true);
        file_put_contents($resourcePath, json_encode($basePayload, JSON_UNESCAPED_UNICODE));

        try {
            // 一時ディレクトリの ai_models.json（PluginData想定パス）が存在しない場合でも
            // projectDir 配下の Resource にフォールバックすることを検証（MJ03 の汎用ガード）
            $registry = new AiModelRegistry($pluginDataPath, $tmpBase);
            $this->assertCount(23, $registry->getAllModels(), 'Should fallback to Resource 23 models');
            $this->assertNull($registry->getModel('openai', 'gpt-test-extra'));
        } finally {
            $this->removeDir($tmpBase);
        }
    }

    // ================================================================
    //  max_tokens_param / reasoning_effort_with_tools
    // ================================================================

    public function testGetMaxTokensParamReturnsCatalogValue(): void
    {
        $this->assertSame('max_completion_tokens', $this->registry->getMaxTokensParam('openai', 'gpt-6-luna'));
        $this->assertSame('max_completion_tokens', $this->registry->getMaxTokensParam('openai', 'gpt-5.4'));
        $this->assertSame('max_tokens', $this->registry->getMaxTokensParam('openai', 'gpt-4o'));
        $this->assertSame('max_tokens', $this->registry->getMaxTokensParam('openai', 'gpt-4o-mini'));
    }

    public function testGetMaxTokensParamDefaultsToMaxTokensWhenUnsetOrUnknown(): void
    {
        // 未知モデル・未知プロバイダ・未設定は既定の max_tokens
        $this->assertSame('max_tokens', $this->registry->getMaxTokensParam('openai', 'unknown-model'));
        $this->assertSame('max_tokens', $this->registry->getMaxTokensParam('unknown_provider', 'gpt-6-luna'));
        $this->assertSame('max_tokens', $this->registry->getMaxTokensParam('anthropic', 'claude-sonnet-5-6'));

        $tmp = tempnam(sys_get_temp_dir(), 'ai_test_');
        file_put_contents($tmp, json_encode([
            'version' => '2.1.0',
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
                        ],
                    ],
                ],
            ],
        ]));

        try {
            $registry = new AiModelRegistry($tmp);
            $this->assertSame('max_tokens', $registry->getMaxTokensParam('openai', 'gpt-test'));
        } finally {
            @unlink($tmp);
        }
    }

    public function testGetReasoningEffortWithToolsReturnsCatalogValue(): void
    {
        $this->assertSame('none', $this->registry->getReasoningEffortWithTools('openai', 'gpt-6-luna'));
        $this->assertNull($this->registry->getReasoningEffortWithTools('openai', 'gpt-4o-mini'));
        $this->assertNull($this->registry->getReasoningEffortWithTools('openai', 'gpt-4o'));
        $this->assertNull($this->registry->getReasoningEffortWithTools('openai', 'unknown-model'));
    }

    /**
     * 同梱一覧の全エントリがスキーマ上正しいこと。
     *
     * 同期検証（AiModelSyncService::validate）と同じ基準を先に固定し、
     * 追加漏れ・値の誤りを単体テストで落とす。
     */
    public function testBundledCatalogEntriesAreWellFormed(): void
    {
        $all = $this->registry->getAllModels();
        $idsByProvider = [];
        $defaultCounts = [];

        foreach ($all as $model) {
            $label = $model['provider'] . '/' . $model['id'];
            $this->assertIsString($model['id']);
            $this->assertNotSame('', $model['id'], $label);
            $this->assertIsString($model['name'] ?? null, $label);
            $this->assertIsString($model['description'] ?? null, $label);
            $this->assertIsBool($model['supports_tools'] ?? null, $label);
            $this->assertIsBool($model['is_default'] ?? null, $label);
            $this->assertContains($model['cost_tier'] ?? null, ['low', 'medium', 'high'], $label);

            if (array_key_exists('supports_reasoning_with_tools', $model)) {
                $this->assertIsBool($model['supports_reasoning_with_tools'], $label);
            }
            if (array_key_exists('max_tokens_param', $model)) {
                $this->assertContains($model['max_tokens_param'], ['max_tokens', 'max_completion_tokens'], $label);
            }
            if (array_key_exists('reasoning_effort_with_tools', $model)) {
                $this->assertContains($model['reasoning_effort_with_tools'], ['none', 'low', 'medium', 'high'], $label);
            }

            $idsByProvider[$model['provider']][] = $model['id'];
            if (!empty($model['is_default'])) {
                $defaultCounts[$model['provider']] = ($defaultCounts[$model['provider']] ?? 0) + 1;
            }
        }

        foreach ($idsByProvider as $provider => $ids) {
            $this->assertSame(array_unique($ids), $ids, "{$provider} に id の重複がある");
            // 同期検証の上限（20 件/プロバイダ）以下
            $this->assertLessThanOrEqual(20, count($ids), $provider);
            $this->assertSame(1, $defaultCounts[$provider] ?? 0, "{$provider} の is_default は 1 件であるべき");
        }
        $this->assertCount(23, $all);
    }

    public function testBundledCatalogContainsCurrentGenerationModels(): void
    {
        $this->assertTrue($this->registry->isValidModel('openai', 'gpt-6-luna'));
        $this->assertTrue($this->registry->isValidModel('openai', 'gpt-6-sol'));
        $this->assertTrue($this->registry->isValidModel('openai', 'gpt-6.1-terra'));
        $this->assertTrue($this->registry->isValidModel('openai', 'gpt-5.4'));
        $this->assertFalse($this->registry->isValidModel('openai', 'gpt-6-astra'), 'GPT-6 Astra は Chat Completions + tools で使えないため同梱一覧に載せない');
        $this->assertFalse($this->registry->isValidModel('openai', 'gpt-5'), '廃止モデル（404）は同梱一覧に載せない');
        $this->assertTrue($this->registry->isValidModel('anthropic', 'claude-sonnet-5-6'));
        $this->assertTrue($this->registry->isValidModel('anthropic', 'claude-opus-5-6'));
        $this->assertTrue($this->registry->isValidModel('anthropic', 'claude-haiku-5-5'));
        $this->assertTrue($this->registry->isValidModel('gemini', 'gemini-3.8-flash'));
        $this->assertTrue($this->registry->isValidModel('gemini', 'gemini-4-carbon'));
        $this->assertTrue($this->registry->isValidModel('gemini', 'gemini-4-neon'));
        // 廃止（404）の gemini-4-argon は載せない
        $this->assertFalse($this->registry->isValidModel('gemini', 'gemini-4-argon'));
        // 既存モデルも残す（既存設定が壊れないため）
        $this->assertTrue($this->registry->isValidModel('openai', 'gpt-4o'));
        $this->assertTrue($this->registry->isValidModel('anthropic', 'claude-sonnet-5'));
        $this->assertTrue($this->registry->isValidModel('gemini', 'gemini-3.6-flash'));
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }
}
