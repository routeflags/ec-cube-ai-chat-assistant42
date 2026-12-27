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

// ChatGPT 提出パッケージ用の plugin.json / mcp.json を描画する（#41・G4）。
// openai-plugin/ のファイルを読み、バージョンを composer.json と同期し、
// 環境変数で URL・OAuth エンドポイントを差し替えて出力先へ書く。
//
// Usage:
//   php bin/render-chatgpt-plugin.php <output-dir>
//
// 環境変数（任意。未指定なら openai-plugin/ の既定値を使う）:
//   CHATGPT_GATEWAY_URL     例: https://mcp.routeflags.com
//   CHATGPT_AUTHORIZATION_URL / CHATGPT_TOKEN_URL / CHATGPT_REGISTRATION_URL
//   CHATGPT_WEBSITE_URL / CHATGPT_SUPPORT_URL / CHATGPT_PRIVACY_URL / CHATGPT_TERMS_URL
//   CHATGPT_DEMO_VIDEO_URL

$root = dirname(__DIR__);
$outputDir = $argv[1] ?? null;
if (!is_string($outputDir) || $outputDir === '') {
    fwrite(STDERR, "Usage: php bin/render-chatgpt-plugin.php <output-dir>\n");
    exit(1);
}

function fail(string $message): never
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

function readJson(string $path): array
{
    $raw = file_get_contents($path);
    if ($raw === false) {
        fail("cannot read: {$path}");
    }
    $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        fail("invalid JSON object: {$path}");
    }

    return $decoded;
}

function writeJson(string $path, array $data): void
{
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
    $json = json_encode($data, $flags) . "\n";
    if (file_put_contents($path, $json) === false) {
        fail("cannot write: {$path}");
    }
}

function envValue(string $name): ?string
{
    $value = getenv($name);
    if ($value === false) {
        return null;
    }
    $value = trim($value);

    return $value === '' ? null : $value;
}

// バージョン同期（composer.json / eccube-plugin.yaml / SERVER_VERSION）
$composer = readJson($root . '/composer.json');
$version = (string) ($composer['version'] ?? '');
if (!preg_match('/^\d+\.\d+\.\d+$/', $version)) {
    fail("composer.json version is invalid: {$version}");
}
$yaml = (string) file_get_contents($root . '/eccube-plugin.yaml');
if (!preg_match('/^version:\s*([^\s]+)/m', $yaml, $m) || $m[1] !== $version) {
    fail(sprintf('version mismatch: composer.json=%s eccube-plugin.yaml=%s', $version, $m[1] ?? '(missing)'));
}
$service = (string) file_get_contents($root . '/Service/McpHttpService.php');
if (!preg_match("/SERVER_VERSION = '([^']+)'/", $service, $m) || $m[1] !== $version) {
    fail(sprintf('version mismatch: composer.json=%s SERVER_VERSION=%s', $version, $m[1] ?? '(missing)'));
}

$plugin = readJson($root . '/openai-plugin/plugin.json');
$mcp = readJson($root . '/openai-plugin/mcp.json');
$plugin['version'] = $version;

$gatewayBase = envValue('CHATGPT_GATEWAY_URL');
$server = &$mcp['mcpServers']['ec-cube-store'];
if (!is_array($server)) {
    fail('mcp.json: mcpServers.ec-cube-store is missing');
}
if ($gatewayBase !== null) {
    $gatewayBase = rtrim($gatewayBase, '/');
    if (!str_starts_with($gatewayBase, 'https://')) {
        fail('CHATGPT_GATEWAY_URL must be https');
    }
    $server['url'] = $gatewayBase . '/mcp';
    $auth = &$server['extensions']['com.openai']['auth'];
    if (is_array($auth)) {
        $auth['authorizationUrl'] = envValue('CHATGPT_AUTHORIZATION_URL') ?? $gatewayBase . '/oauth/authorize';
        $auth['tokenUrl'] = envValue('CHATGPT_TOKEN_URL') ?? $gatewayBase . '/oauth/token';
        $auth['registrationUrl'] = envValue('CHATGPT_REGISTRATION_URL') ?? $gatewayBase . '/oauth/register';
    }
} else {
    $auth = &$server['extensions']['com.openai']['auth'];
    if (is_array($auth)) {
        $authKeys = [
            'authorizationUrl' => 'CHATGPT_AUTHORIZATION_URL',
            'tokenUrl' => 'CHATGPT_TOKEN_URL',
            'registrationUrl' => 'CHATGPT_REGISTRATION_URL',
        ];
        foreach ($authKeys as $key => $env) {
            $override = envValue($env);
            if ($override !== null) {
                $auth[$key] = $override;
            }
        }
    }
}

$interface = &$plugin['extensions']['com.openai']['interface'];
$urlMap = [
    'websiteUrl' => 'CHATGPT_WEBSITE_URL',
    'supportUrl' => 'CHATGPT_SUPPORT_URL',
    'privacyPolicyUrl' => 'CHATGPT_PRIVACY_URL',
    'termsOfServiceUrl' => 'CHATGPT_TERMS_URL',
];
foreach ($urlMap as $key => $env) {
    $override = envValue($env);
    if ($override !== null) {
        $interface[$key] = $override;
    }
}
$review = &$plugin['extensions']['com.openai']['review'];
$videoOverride = envValue('CHATGPT_DEMO_VIDEO_URL');
if ($videoOverride !== null && is_array($review)) {
    $review['video_url'] = $videoOverride;
}

// 提出要件の文字数・URL チェック（早期に失敗させる）
if (!preg_match('/^[a-z0-9-]{1,64}$/', (string) ($plugin['name'] ?? ''))) {
    fail('plugin.json: name must be lowercase letters, digits and hyphens (<=64)');
}
$interface = $plugin['extensions']['com.openai']['interface'] ?? [];
$limits = [
    'displayName' => 30,
    'shortDescription' => 30,
    'longDescription' => 4000,
    'developerName' => 80,
];
foreach ($limits as $key => $max) {
    $length = mb_strlen((string) ($interface[$key] ?? ''));
    if ($length === 0 || $length > $max) {
        fail(sprintf('plugin.json: interface.%s length must be 1..%d (got %d)', $key, $max, $length));
    }
}
foreach (['websiteUrl', 'supportUrl', 'privacyPolicyUrl', 'termsOfServiceUrl'] as $key) {
    $url = (string) ($interface[$key] ?? '');
    if (!str_starts_with($url, 'https://')) {
        fail("plugin.json: interface.{$key} must be https");
    }
}
$prompts = $interface['starterPrompts'] ?? [];
if (!is_array($prompts) || count($prompts) > 3) {
    fail('plugin.json: starterPrompts must be at most 3');
}
foreach ($prompts as $prompt) {
    if (mb_strlen((string) $prompt) > 128) {
        fail('plugin.json: starterPrompts entries must be <= 128 chars');
    }
}

if (!is_dir($outputDir) && !mkdir($outputDir, 0777, true) && !is_dir($outputDir)) {
    fail("cannot create output dir: {$outputDir}");
}
writeJson($outputDir . '/plugin.json', $plugin);
writeJson($outputDir . '/mcp.json', $mcp);
echo sprintf("rendered plugin.json / mcp.json (version %s) -> %s\n", $version, $outputDir);
