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

/**
 * 管理画面の設定テンプレート（settings.twig）のマークアップを検証する。
 *
 * 接続トークンの生成ボタンはブラウザ JS で実装しているため、
 * Twig を描画しないと確認できない「隣にボタンがあるか」「クリックで保存
 * されないか」「生成に暗号論的乱数を使うか」を静的に固定する。
 */
class AdminSettingsTemplateTest extends TestCase
{
    private string $content;

    protected function setUp(): void
    {
        $path = $this->templatePath();
        $content = file_get_contents($path);
        $this->assertIsString($content);
        $this->content = $content;
    }

    private function templatePath(): string
    {
        $candidates = [
            dirname(__DIR__, 3) . '/Resource/template/admin/settings.twig',
            dirname(__DIR__, 6) . '/app/Plugin/AiChatAssistant42/Resource/template/admin/settings.twig',
        ];
        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        $this->fail('settings.twig not found');
    }

    public function testTokenInputKeepsExistingBehaviour(): void
    {
        $this->assertMatchesRegularExpression(
            '/<input type="password" name="mcp_access_token" id="mcp_access_token"[^>]*value=""[^>]*autocomplete="new-password"/s',
            $this->content
        );
        $this->assertStringContainsString(
            "placeholder=\"{{ maskedMcpToken ? maskedMcpToken : '未設定（無認証で公開）' }}\"",
            $this->content
        );
        $this->assertStringContainsString('設定済み ({{ maskedMcpToken }})', $this->content);
        $this->assertStringContainsString('name="mcp_access_token_clear"', $this->content);
    }

    public function testTemplateNeverPrintsFullMcpToken(): void
    {
        $this->assertStringNotContainsString(
            'getMcpAccessToken()',
            $this->content,
            'テンプレートは接続トークンの平文（getMcpAccessToken）を出力しない'
        );
        $this->assertStringContainsString('maskedMcpToken', $this->content);
    }

    public function testGenerateButtonIsNextToTokenInputAndDoesNotSubmit(): void
    {
        $this->assertMatchesRegularExpression(
            '/id="mcp_access_token"[\s\S]*?<button type="button"[^>]*id="mcp_access_token_generate"[^>]*>\s*トークンを生成\s*<\/button>/u',
            $this->content
        );
        $this->assertStringNotContainsString(
            'id="mcp_access_token_generate" type="submit"',
            $this->content,
            '生成ボタンは自動保存しない（type="button"）'
        );
    }

    public function testGeneratedTokenUsesCryptographicRandomAndIs32HexChars(): void
    {
        $this->assertStringContainsString('new Uint8Array(16)', $this->content);
        $this->assertStringContainsString('window.crypto.getRandomValues(bytes)', $this->content);
        $this->assertStringContainsString('byte.toString(16)', $this->content);
        $this->assertStringContainsString(".slice(-2)", $this->content);
        $this->assertStringNotContainsString('Math.random', $this->content, '暗号論的乱数を使う');
    }

    public function testGeneratedTokenIsShownToOwner(): void
    {
        $this->assertStringContainsString("tokenInput.type = 'text'", $this->content);
        $this->assertStringContainsString('tokenInput.value = token', $this->content);
        $this->assertStringContainsString('tokenInput.select()', $this->content);
    }

    public function testCimdToggleIsPresent(): void
    {
        // CIMD 取得の許可設定（#34）。保存時にチェックボックスの有無で 0/1 を切り替える。
        $this->assertStringContainsString('name="mcp_oauth_cimd_enabled"', $this->content);
        $this->assertStringContainsString('getMcpOAuthCimdEnabled()', $this->content);
    }

    public function testDcrToggleIsPresent(): void
    {
        // DCR（動的クライアント登録）の許可設定（#29）。既定は有効（1）。
        $this->assertStringContainsString('name="mcp_oauth_dcr_enabled"', $this->content);
        $this->assertStringContainsString('getMcpOAuthDcrEnabled()', $this->content);
    }

    public function testGeneratorDoesNotAutoSaveOrLeakToken(): void
    {
        $this->assertStringContainsString("generateButton.addEventListener('click'", $this->content);
        $this->assertStringNotContainsString('console.log', $this->content);
        $this->assertStringNotContainsString('XMLHttpRequest', $this->content);
        $this->assertStringNotContainsString('fetch(', $this->content);
        $this->assertStringNotContainsString('.submit()', $this->content);
        $this->assertStringContainsString('id="mcp_access_token_generate_error"', $this->content);
    }
}
