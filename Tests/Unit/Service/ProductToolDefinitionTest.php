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
use Plugin\AiChatAssistant42\Service\ProductToolDefinition;

/**
 * ツール定義の JSON 表現を固定する。
 *
 * PHP の空配列は `[]` になるため、引数の無いツールの `properties` が
 * 配列で出力されていた。公式 MCP SDK のクライアントはこれを JSON Schema
 * 違反として `tools/list` 全体を拒否する（ChatGPT も同じ検証を行う可能性がある）。
 */
class ProductToolDefinitionTest extends TestCase
{
    public function testEveryToolEncodesPropertiesAsAnObject(): void
    {
        foreach (ProductToolDefinition::all() as $tool) {
            $json = json_encode($tool['input_schema'], JSON_THROW_ON_ERROR);
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);

            $this->assertInstanceOf(\stdClass::class, $decoded->properties, $tool['name'] . ': properties が object ではない');
        }
    }

    public function testToolWithoutArgumentsHasEmptyPropertiesObject(): void
    {
        $tools = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $tools[$tool['name']] = $tool;
        }

        $this->assertSame(
            '{"type":"object","properties":{}}',
            json_encode($tools['get_tags']['input_schema'], JSON_THROW_ON_ERROR)
        );
    }

    public function testToolNamesAndSecuritySchemes(): void
    {
        $schemes = [];
        foreach (ProductToolDefinition::all() as $tool) {
            $schemes[$tool['name']] = $tool['security_schemes'][0]['type'] ?? null;
        }

        // 商品カタログは無認証、注文は OAuth（scope 付き）。
        $this->assertSame('noauth', $schemes['search_products']);
        $this->assertSame('oauth2', $schemes['get_order_history']);
        $this->assertSame('oauth2', $schemes['get_order_detail']);
        $this->assertCount(9, $schemes);
    }
}
