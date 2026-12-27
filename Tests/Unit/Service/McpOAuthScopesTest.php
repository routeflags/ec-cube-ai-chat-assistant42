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

use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Service\McpOAuthException;
use Plugin\AiChatAssistant42\Service\McpOAuthScopes;

/**
 * scope 集合と同意画面用の表示。
 */
class McpOAuthScopesTest extends TestCase
{
    public function testDescribeReturnsJapaneseLabelsForKnownScopes(): void
    {
        $described = McpOAuthScopes::describe([McpOAuthScopes::ORDERS_READ, McpOAuthScopes::ORDERS_WRITE]);

        $this->assertCount(2, $described);
        $this->assertSame(McpOAuthScopes::ORDERS_READ, $described[0]['scope']);
        $this->assertSame('注文履歴の参照', $described[0]['label']);
        $this->assertNotSame('', $described[0]['description']);
        $this->assertSame('注文の下見・確定', $described[1]['label']);
        $this->assertStringContainsString('下見', $described[1]['description']);
        $this->assertStringContainsString('確定', $described[1]['description']);
        $this->assertStringNotContainsString('カート', $described[1]['description'], 'add_to_cart は出さない');
    }

    public function testDescribeFallsBackToScopeNameForUnknownScope(): void
    {
        // parse() は未知 scope を拒否するが、表示側が空欄にならないことを固定する
        $described = McpOAuthScopes::describe(['future.scope']);

        $this->assertSame('future.scope', $described[0]['label']);
        $this->assertSame('', $described[0]['description']);
    }

    public function testEveryAdvertisedScopeHasALabel(): void
    {
        foreach (McpOAuthScopes::ALL as $scope) {
            $this->assertArrayHasKey($scope, McpOAuthScopes::LABELS);
        }
    }

    public function testParseRejectsUnknownScope(): void
    {
        $this->expectException(McpOAuthException::class);
        $this->expectExceptionMessage('Unknown scope: orders.admin');

        McpOAuthScopes::parse('orders.read orders.admin');
    }
}
