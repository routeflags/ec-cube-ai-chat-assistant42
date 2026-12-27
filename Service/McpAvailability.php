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

use Plugin\AiChatAssistant42\Entity\Config;
use Plugin\AiChatAssistant42\Repository\ConfigRepository;

/**
 * 店舗が外部 AI 接続（MCP）を公開しているかの判定。
 *
 * 管理画面の「外部 AI 接続（MCP）を有効にする」（`Config::mcp_enabled`）を読む。
 * 無効のとき、MCP と OAuth の入口（`/mcp`、Discovery、メタデータ、登録、認可、
 * トークン）はすべて 404 を返す（各コントローラがこのクラスで判定する）。
 *
 * 設定が読めない（未注入・DB 不可）ときは有効として扱い、従来の動作を変えない。
 * 認証と認可は McpAccessPolicy / OAuth 側が別途行う。
 */
final class McpAvailability
{
    public function __construct(private ?ConfigRepository $configRepository = null)
    {
    }

    /**
     * MCP を公開しているか（既定は有効）。
     */
    public function isEnabled(): bool
    {
        $config = $this->readConfig();

        return $config === null || $config->getMcpEnabled() === 1;
    }

    /**
     * ChatGPT プラグインのガイドラインを確認済みか（既定は未確認）。
     */
    public function isTermsAcknowledged(): bool
    {
        $config = $this->readConfig();

        return $config !== null && $config->getMcpTermsAcknowledged() === 1;
    }

    private function readConfig(): ?Config
    {
        if ($this->configRepository === null) {
            return null;
        }

        try {
            return $this->configRepository->get();
        } catch (\Throwable) {
            return null;
        }
    }
}
