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
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;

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
     * チャット／メールの入力欄はネイティブのフォーム送信をしない。
     *
     * <form> の暗黙送信（Enter）が IME の変換確定などでページ遷移し、
     * `POST /`（405）や `GET /?...` になるのを防ぐため、role="form" の div と
     * type="button" のボタンで構成し、JS が submit イベントを合成して送る。
     */
    public function testWidgetDoesNotUseNativeFormSubmission(): void
    {
        $this->assertStringNotContainsString('<form id="chat-form"', $this->twig);
        $this->assertStringNotContainsString('<form id="chat-email-form"', $this->twig);
        $this->assertStringNotContainsString('method="post"', $this->twig);
        $this->assertStringNotContainsString('type="submit"', $this->twig);
        $this->assertStringContainsString('id="chat-form"', $this->twig);
        $this->assertStringContainsString('id="chat-email-form"', $this->twig);
        $this->assertStringContainsString(
            'type="button" class="chat-form__send"',
            $this->twig
        );
        $this->assertStringContainsString("form.dispatchEvent(new Event('submit'))", $this->js);
    }

    /**
     * 本番で配信される min 済みアセットがソースと揃っている（CSRF ヘッダを
     * 送らない・合成 submit で送る）ことを固定する。
     */
    public function testMinifiedWidgetAssetMatchesSource(): void
    {
        $root = dirname(__DIR__, 3);
        $minJs = (string) file_get_contents($root . '/Resource/assets/js/chat-widget.min.js');
        $this->assertStringNotContainsString('X-ECCUBE-CSRF-TOKEN', $minJs);
        $this->assertStringNotContainsString('csrf-token', $minJs);
        $this->assertStringContainsString('dispatchEvent(new Event("submit"))', $minJs);
    }

    /**
     * ブラウザの WebMCP に登録するツール説明（chat-widget.js の TOOLS）が
     * search_products の説明を ProductToolDefinition と一致させている。
     *
     * TOOLS はサーバの tools/list とは別に手で書いた複製で、ここだけ取り残すと
     * ブラウザの AI エージェントにだけ古い説明が渡る。
     */
    public function testWebMcpToolMirrorCarriesCurrentSearchProductsDescription(): void
    {
        $tools = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $tools[$tool['name']] = $tool;
        }
        $search = $tools['search_products'];

        $root = dirname(__DIR__, 3);
        $sources = [
            'chat-widget.js' => $this->js,
            // min 化ファイルは日本語を \uXXXX エスケープで持つためデコードして比較する。
            'chat-widget.min.js' => $this->decodeJsUnicodeEscapes(
                (string) file_get_contents($root . '/Resource/assets/js/chat-widget.min.js')
            ),
        ];
        foreach ($sources as $label => $js) {
            $this->assertStringContainsString(
                $search['description'],
                $js,
                $label . ': search_products.description'
            );
            foreach ($search['input_schema']['properties'] as $name => $property) {
                $this->assertStringContainsString(
                    $property['description'],
                    $js,
                    $label . ': search_products.inputSchema.' . $name . '.description'
                );
            }
        }
    }

    /**
     * min 化 JS の `\uXXXX` エスケープを UTF-8 文字列に戻す。
     */
    private function decodeJsUnicodeEscapes(string $js): string
    {
        return (string) preg_replace_callback(
            '/\\\\u([0-9a-fA-F]{4})/',
            static function (array $matches): string {
                $char = mb_chr((int) hexdec($matches[1]), 'UTF-8');

                return $char === false ? $matches[0] : $char;
            },
            $js
        );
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
