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

namespace Plugin\AiChatAssistant42\Service;

/**
 * ゲートウェイ向けツールカタログ JSON の生成（#41・G11）。
 *
 * `ProductToolDefinition` を正本とし、11 ツール（商品カタログ 7 + 注文読み取り 2 +
 * 注文書き込み 2）を書き出す。ゲートウェイ経由の ChatGPT からも注文できるよう、
 * `prepare_order` / `place_order` も含める（オーナー決定 2026-12-27）。
 *
 * 出力は `bin/export-tool-catalog.php` が `openai-plugin/tool-catalog.json` に書き出し、
 * 契約テスト（Tests/Unit/Resource/ToolCatalogContractTest）が一致を確認する。
 */
final class ToolCatalogExporter
{
    /**
     * カタログのペイロードを返す。
     *
     * @return array{
     *     version: string,
     *     instructions: string,
     *     tools: array<int, array{
     *         name: string,
     *         title: string,
     *         description: string,
     *         inputSchema: array<mixed>,
     *         annotations: array<string, mixed>,
     *         securitySchemes: array<int, array<string, mixed>>
     *     }>
     * }
     *
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    public function build(): array
    {
        $tools = [];
        foreach (ProductToolDefinition::all() as $definition) {
            $tools[] = [
                'name' => $definition['name'],
                'title' => $definition['title'] ?? $definition['name'],
                'description' => $definition['description'],
                'inputSchema' => $definition['input_schema'],
                'annotations' => $definition['annotations'] ?? [],
                'securitySchemes' => $definition['security_schemes'] ?? [],
            ];
        }

        return [
            'version' => McpHttpService::SERVER_VERSION,
            'instructions' => McpHttpService::SERVER_INSTRUCTIONS,
            'tools' => $tools,
        ];
    }

    /**
     * ファイル書き出し用の JSON 文字列（末尾に改行）。
     */
    public function toJson(): string
    {
        return json_encode(
            $this->build(),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        ) . "\n";
    }
}
