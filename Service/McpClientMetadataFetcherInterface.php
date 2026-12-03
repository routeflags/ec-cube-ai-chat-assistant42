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
 * CIMD（Client ID Metadata Document）の取得口。
 *
 * `client_id` が https URL のとき、その URL が指すクライアント文書を取得して
 * `redirect_uris` を取り出す。HTTP の実装（Guzzle / フェイク）を差し替えられるよう
 * インタフェースにしてある。
 *
 * 取得に失敗した場合は例外ではなく null を返す。呼び出し側（McpOAuthClientRegistry）は
 * 「未登録の client_id」と同じ扱いにし、/authorize は遷移せず invalid_request で止める。
 */
interface McpClientMetadataFetcherInterface
{
    /**
     * @return array{name: string, redirect_uris: array<int, string>}|null
     *         取得失敗・検証失敗はすべて null（未登録の client_id と同じ扱い）
     */
    public function fetch(string $clientId): ?array;
}
