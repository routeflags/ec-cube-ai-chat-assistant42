<?php

declare(strict_types=1);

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

namespace Plugin\AiChatAssistant42\Tests\Unit\EventListener;

use Eccube\Event\TemplateEvent;
use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\EventListener\ChatWidgetListener;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;

/**
 * default_frame.twig へのウィジェット挿入。
 *
 * TemplateEvent::addSnippet() は内部の $snippets（初期値は空）から
 * plugin_snippets を組み直すため、このリスナーが直接呼ぶと
 * 他プラグイン（Coupon42 のクーポン欄等）のスニペットが消える。
 * 既存値を保持したまま 1 件だけ足すことを固定する（#24）。
 */
class ChatWidgetListenerTest extends TestCase
{
    private const SNIPPET = '@AiChatAssistant42/default/chat_widget.twig';

    private function listener(bool $enabled = true): ChatWidgetListener
    {
        $config = (new Config())->setIsEnabled($enabled ? 1 : 0);
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return new ChatWidgetListener($repository, '');
    }

    public function testAddsWidgetSnippetWhenNoneRegistered(): void
    {
        $event = new TemplateEvent('', []);

        $this->listener()->onDefaultFrame($event);

        $this->assertSame([self::SNIPPET => true], $event->getParameter('plugin_snippets'));
    }

    public function testKeepsSnippetsRegisteredByOtherPlugins(): void
    {
        // 他プラグインが先に登録したスニペット（例: /shopping のクーポン欄）
        $event = new TemplateEvent('', [
            'plugin_snippets' => ['@Coupon42/default/coupon.twig' => true],
        ]);

        $this->listener()->onDefaultFrame($event);

        $this->assertSame([
            '@Coupon42/default/coupon.twig' => true,
            self::SNIPPET => true,
        ], $event->getParameter('plugin_snippets'));
    }

    public function testDoesNotRegisterTheSameSnippetTwice(): void
    {
        $event = new TemplateEvent('', [
            'plugin_snippets' => [self::SNIPPET => true],
        ]);

        $this->listener()->onDefaultFrame($event);

        $this->assertSame([self::SNIPPET => true], $event->getParameter('plugin_snippets'));
    }

    public function testIgnoresBrokenSnippetParameter(): void
    {
        // 他プラグインが配列以外を入れてきても落とさず、自分の 1 件だけ登録する
        $event = new TemplateEvent('', ['plugin_snippets' => 'broken']);

        $this->listener()->onDefaultFrame($event);

        $this->assertSame([self::SNIPPET => true], $event->getParameter('plugin_snippets'));
    }

    public function testLeavesEventUntouchedWhenPluginIsDisabled(): void
    {
        $event = new TemplateEvent('', [
            'plugin_snippets' => ['@Coupon42/default/coupon.twig' => true],
        ]);

        $this->listener(false)->onDefaultFrame($event);

        $this->assertSame(['@Coupon42/default/coupon.twig' => true], $event->getParameter('plugin_snippets'));
    }
}
