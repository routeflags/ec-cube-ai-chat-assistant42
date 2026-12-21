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
 * 同意画面テンプレート（oauth_authorize.twig）のマークアップを検証する（#29）。
 *
 * 実際の Twig 描画は Unit では行わず（テンプレートは自己完結 HTML）、
 * 「クライアント名を自称する未確認アプリを黙って見せない」「リダイレクト先
 * の origin を必ず出す」「orders.write の注意を出す」という約束が
 * テンプレートに湿っていることを静的に固定する。
 */
class OAuthAuthorizeTemplateTest extends TestCase
{
    private string $content;

    protected function setUp(): void
    {
        $path = dirname(__DIR__, 3) . '/Resource/template/default/oauth_authorize.twig';
        $this->assertFileExists($path);
        $content = file_get_contents($path);
        $this->assertIsString($content);
        $this->content = $content;
    }

    public function testRedirectOriginIsAlwaysRendered(): void
    {
        $this->assertStringContainsString('{{ authorize.redirectOrigin }}', $this->content);
        $this->assertStringContainsString('{{ authorize.redirectUri }}', $this->content);
        $this->assertStringContainsString('接続先（認可コードの送り先）', $this->content);
    }

    public function testUnverifiedAppWarningIsConditionalOnClientVerification(): void
    {
        $this->assertStringContainsString('{% if not authorize.clientVerified %}', $this->content);
        $this->assertStringContainsString('未確認のアプリです', $this->content);
        $this->assertStringContainsString('自分で名乗っているもの', $this->content);
        // 確認済みを断定する文言は固定に近い形で出さない
        $this->assertStringNotContainsString('確認済みのアプリです', $this->content);
    }

    public function testOrderWriteWarningIsConditionalOnTheOrdersWriteScope(): void
    {
        $this->assertStringContainsString('{% if authorize.orderWriteRequested %}', $this->content);
        $this->assertStringContainsString('注文を確定できる権限が含まれています', $this->content);
    }

    public function testRegistrationInfoIsRenderedOnlyWhenAvailable(): void
    {
        $this->assertStringContainsString('authorize.clientRegisteredAt', $this->content);
        $this->assertStringContainsString('authorize.clientRegisteredIpHash', $this->content);
        $this->assertStringContainsString('登録日時', $this->content);
        $this->assertStringContainsString('登録元 IP ハッシュ', $this->content);
        $this->assertStringContainsString('|slice(0, 12)', $this->content);
    }
}
