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

namespace Plugin\AiChatAssistant42\Tests\Unit\Resource;

use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Service\McpHttpService;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;

/**
 * OpenAI 提出パッケージの雛形（openai-plugin/）の検証（#41・G4）。
 *
 * バージョン同期、文字数・URL の上限、アイコンの正方形要件、mcp.json の OAuth 設定、
 * 審査資料の下書き（正例 5 / 負例 3・動画・リリースノート・注釈の根拠）を固定する。
 */
class OpenAiPluginPackageTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** @return array<string, mixed> */
    private function readJson(string $relativePath): array
    {
        $path = $this->root() . '/' . $relativePath;
        $raw = file_get_contents($path);
        $this->assertIsString($raw, $relativePath . ' を読めない');

        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testVersionsAreSynchronizedAcrossPluginPackageAndCore(): void
    {
        $composer = $this->readJson('composer.json');
        $plugin = $this->readJson('openai-plugin/plugin.json');
        $catalog = $this->readJson('openai-plugin/tool-catalog.json');
        $yaml = (string) file_get_contents($this->root() . '/eccube-plugin.yaml');

        $this->assertMatchesRegularExpression('/^version:\s*([^\s]+)/m', $yaml);
        preg_match('/^version:\s*([^\s]+)/m', $yaml, $m);

        $this->assertSame($composer['version'], $plugin['version']);
        $this->assertSame($composer['version'], $m[1]);
        $this->assertSame($composer['version'], McpHttpService::SERVER_VERSION);
        $this->assertSame($composer['version'], $catalog['version']);
    }

    public function testPluginJsonMeetsListingLimits(): void
    {
        $plugin = $this->readJson('openai-plugin/plugin.json');

        $this->assertSame('https://agent-plugins.org/schemas/1.0.0/plugin.schema.json', $plugin['$schema']);
        $this->assertMatchesRegularExpression('/^[a-z0-9-]{1,64}$/', $plugin['name']);
        $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', $plugin['version']);

        $interface = $plugin['extensions']['com.openai']['interface'];
        $this->assertLessThanOrEqual(30, mb_strlen($interface['displayName']));
        $this->assertLessThanOrEqual(30, mb_strlen($interface['shortDescription']));
        $this->assertLessThanOrEqual(4000, mb_strlen($interface['longDescription']));
        $this->assertLessThanOrEqual(80, mb_strlen($interface['developerName']));
        $this->assertLessThanOrEqual(20, count($interface['capabilities']));
        $this->assertLessThanOrEqual(3, count($interface['starterPrompts']));
        foreach ($interface['starterPrompts'] as $prompt) {
            $this->assertLessThanOrEqual(128, mb_strlen($prompt));
        }
        foreach (['websiteUrl', 'supportUrl', 'privacyPolicyUrl', 'termsOfServiceUrl'] as $key) {
            $this->assertStringStartsWith('https://', $interface[$key], $key);
        }
        $this->assertMatchesRegularExpression('/^#[0-9a-fA-F]{6}$/', $interface['brandColor']);
        $this->assertSame('assets/icon.png', $interface['composerIcon']);
        $this->assertSame('assets/icon.png', $interface['logo']);

        $translation = $plugin['extensions']['com.openai']['publication']['translations']['ja-JP'];
        $this->assertLessThanOrEqual(30, mb_strlen($translation['displayName']));
        $this->assertLessThanOrEqual(30, mb_strlen($translation['shortDescription']));
        $this->assertLessThanOrEqual(4000, mb_strlen($translation['longDescription']));
    }

    public function testMcpJsonTargetsGatewayWithMinimalOAuthScopes(): void
    {
        $mcp = $this->readJson('openai-plugin/mcp.json');
        $server = $mcp['mcpServers']['ec-cube-store'];

        $this->assertSame('streamable-http', $server['type']);
        $this->assertStringStartsWith('https://', $server['url']);
        $this->assertStringEndsWith('/mcp', $server['url']);

        $auth = $server['extensions']['com.openai']['auth'];
        $this->assertSame('oauth', $auth['type']);
        $this->assertSame('dcr', $auth['client']['mode']);
        foreach (['authorizationUrl', 'tokenUrl', 'registrationUrl'] as $key) {
            $this->assertStringStartsWith('https://', $auth[$key], $key);
        }
        $this->assertSame(
            [McpOAuthScopes::CATALOG_READ, McpOAuthScopes::ORDERS_READ, McpOAuthScopes::ORDERS_WRITE],
            $auth['baseScopes'],
            '注文できるよう orders.write も要求する'
        );
    }

    public function testAssetsContainSquareIconWithinLimits(): void
    {
        $path = $this->root() . '/openai-plugin/assets/icon.png';
        $this->assertFileExists($path);
        $this->assertLessThanOrEqual(5 * 1024 * 1024, filesize($path));

        $bytes = (string) file_get_contents($path);
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($bytes, 0, 8), 'PNG 署名');
        $dimensions = unpack('Nwidth/Nheight', substr($bytes, 16, 8));
        $this->assertIsArray($dimensions);
        $this->assertGreaterThanOrEqual(48, $dimensions['width']);
        $this->assertSame($dimensions['width'], $dimensions['height'], '正方形であること');
    }

    public function testReviewMaterialsAreDrafted(): void
    {
        $plugin = $this->readJson('openai-plugin/plugin.json');
        $review = $plugin['extensions']['com.openai']['review'];
        $publication = $plugin['extensions']['com.openai']['publication'];

        $this->assertStringStartsWith('https://', $review['video_url']);
        $this->assertTrue($review['commerce']);
        $this->assertNotSame('', $review['commerce_description']);
        $this->assertNotSame('', $publication['release_notes']);

        $positive = array_values(array_filter(
            $review['test_cases'],
            static fn (array $case): bool => $case['kind'] === 'positive'
        ));
        $negative = array_values(array_filter(
            $review['test_cases'],
            static fn (array $case): bool => $case['kind'] === 'negative'
        ));
        $this->assertCount(5, $positive);
        $this->assertCount(3, $negative);
        foreach ($review['test_cases'] as $case) {
            $this->assertNotSame('', $case['prompt']);
            $this->assertIsArray($case['expected_tools']);
            $this->assertNotSame('', $case['expected_behavior']);
        }

        $catalog = $this->readJson('openai-plugin/tool-catalog.json');
        $toolNames = array_column($catalog['tools'], 'name');
        $justifications = $review['annotation_justifications'];
        foreach ($toolNames as $name) {
            $this->assertArrayHasKey($name, $justifications, $name . ' の注釈の根拠');
            $this->assertNotSame('', $justifications[$name]);
        }
    }
}
