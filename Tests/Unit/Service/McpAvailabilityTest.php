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
use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;
use Plugin\AiChatAssistant42\Service\McpAvailability;

/**
 * MCP の公開設定（mcp_enabled）と規約確認（mcp_terms_acknowledged）の読み取り。
 */
class McpAvailabilityTest extends TestCase
{
    private function availability(?Config $config): McpAvailability
    {
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willReturn($config);

        return new McpAvailability($repository);
    }

    public function testEnabledByDefaultWhenConfigIsMissing(): void
    {
        $availability = new McpAvailability();

        $this->assertTrue($availability->isEnabled(), '設定未注入は有効（従来動作）');
        $this->assertFalse($availability->isTermsAcknowledged(), '規約確認は未確認');
    }

    public function testEnabledByDefaultWhenNoConfigRow(): void
    {
        $availability = $this->availability(null);

        $this->assertTrue($availability->isEnabled());
        $this->assertFalse($availability->isTermsAcknowledged());
    }

    public function testReadsEnabledFlag(): void
    {
        $this->assertTrue($this->availability((new Config())->setMcpEnabled(1))->isEnabled());
        $this->assertFalse($this->availability((new Config())->setMcpEnabled(0))->isEnabled());
    }

    public function testReadsTermsAcknowledgement(): void
    {
        $this->assertTrue(
            $this->availability((new Config())->setMcpTermsAcknowledged(1))->isTermsAcknowledged()
        );
        $this->assertFalse(
            $this->availability((new Config())->setMcpTermsAcknowledged(0))->isTermsAcknowledged()
        );
    }

    public function testFallsBackToEnabledWhenRepositoryThrows(): void
    {
        $repository = $this->createMock(ConfigRepository::class);
        $repository->method('get')->willThrowException(new \RuntimeException('DB down'));
        $availability = new McpAvailability($repository);

        $this->assertTrue($availability->isEnabled());
        $this->assertFalse($availability->isTermsAcknowledged());
    }
}
