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
 * 管理画面のレポートテンプレート（report.twig）の MCP 経由注文セクション。
 */
class ReportTemplateTest extends TestCase
{
    public function testReportTemplateShowsMcpOrderStats(): void
    {
        $path = dirname(__DIR__, 3) . '/Resource/template/admin/report.twig';
        $content = file_get_contents($path);
        $this->assertIsString($content);

        $this->assertStringContainsString('MCP 経由の注文', $content);
        $this->assertStringContainsString('{% if mcp_order_stats %}', $content);
        foreach (['stat.channel', 'stat.count', 'stat.cancelled', 'stat.total'] as $expression) {
            $this->assertStringContainsString($expression, $content);
        }
    }

    public function testReportControllerPassesOrderStatsToTemplate(): void
    {
        $path = dirname(__DIR__, 3) . '/Controller/Admin/ReportController.php';
        $content = file_get_contents($path);
        $this->assertIsString($content);

        $this->assertStringContainsString("'mcp_order_stats' => \$orderStats", $content);
        $this->assertStringContainsString('fetchOrderStats(', $content);
    }
}
