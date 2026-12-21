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
 * チャットウィジェットの CSRF 方針（#36）。
 *
 * 公開チャット API は無認証・ステートレス（`session_id` は本文の識別子で、
 * サーバー側の認証済みセッションを操作しない）なので CSRF トークンを送らない。
 * 中途半端に送る状態（JS だけ送る・テンプレートだけ meta を出す）にならないよう、
 * ウィジェット JS・テンプレート・サーバー側の実装をまとめて固定する。
 */
class ChatWidgetTest extends TestCase
{
    private string $js;
    private string $twig;
    private string $controller;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        $this->js = (string) file_get_contents($root . '/Resource/assets/js/chat-widget.js');
        $this->twig = (string) file_get_contents($root . '/Resource/template/default/chat_widget.twig');
        $this->controller = (string) file_get_contents($root . '/Controller/Api/ChatApiController.php');
    }

    public function testWidgetDoesNotSendCsrfToken(): void
    {
        $this->assertStringNotContainsString('X-ECCUBE-CSRF-TOKEN', $this->js);
        $this->assertStringNotContainsString('getCsrfToken', $this->js);
        $this->assertStringNotContainsString('meta[name="csrf-token"]', $this->js);
    }

    public function testWidgetTemplateDoesNotRequireCsrfMetaTag(): void
    {
        $this->assertStringNotContainsString('name="csrf-token"', $this->twig);
        $this->assertStringNotContainsString("csrf_token('ai_chat')", $this->twig);
    }

    /**
     * サーバー側も CSRF トークンを要求しない（`isTokenValid` 等を呼ばない）。
     */
    public function testChatApiControllerDoesNotCheckCsrfToken(): void
    {
        $this->assertStringNotContainsString('isTokenValid', $this->controller);
        $this->assertStringNotContainsString('isCsrfTokenValid', $this->controller);
        $this->assertStringNotContainsString('X-ECCUBE-CSRF-TOKEN', $this->controller);
    }
}
