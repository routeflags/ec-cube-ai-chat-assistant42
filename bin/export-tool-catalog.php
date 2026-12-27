#!/usr/bin/env php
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

// ゲートウェイ向けツールカタログ JSON を書き出す（#41）。
// Usage:
//   php bin/export-tool-catalog.php
//   php bin/export-tool-catalog.php --output=/tmp/tool-catalog.json
//   php bin/export-tool-catalog.php --check   # 生成物と定義の一致確認（非 0 で失敗）

require __DIR__ . '/../vendor/autoload.php';

use Plugin\AiChatAssistant42\Service\ToolCatalogExporter;

$options = getopt('', ['output::', 'check']);
$defaultOutput = dirname(__DIR__) . '/openai-plugin/tool-catalog.json';
$output = is_string($options['output'] ?? null) && $options['output'] !== ''
    ? $options['output']
    : $defaultOutput;

$exporter = new ToolCatalogExporter();
$json = $exporter->toJson();

if (array_key_exists('check', $options)) {
    if (!is_file($output) || file_get_contents($output) !== $json) {
        fwrite(STDERR, sprintf("tool catalog is out of date: %s\n", $output));
        fwrite(STDERR, "Run: php bin/export-tool-catalog.php\n");
        exit(1);
    }
    echo "tool catalog is up to date\n";
    exit(0);
}

$directory = dirname($output);
if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
    fwrite(STDERR, sprintf("cannot create directory: %s\n", $directory));
    exit(1);
}

if (file_put_contents($output, $json) === false) {
    fwrite(STDERR, sprintf("cannot write: %s\n", $output));
    exit(1);
}

echo sprintf("wrote %s\n", $output);
