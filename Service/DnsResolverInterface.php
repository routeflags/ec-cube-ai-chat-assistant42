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
 * ホスト名から IP アドレスを解決する口。
 *
 * CIMD 取得前の SSRF 判定（#34）で使う。テストでは公開 IP を返すフェイクに
 * 差し替えて、外部 DNS を引かずに判定だけを確かめる。
 */
interface DnsResolverInterface
{
    /**
     * ホスト名の A / AAAA レコードを返す。
     *
     * @return array<int, string> 解決できなければ空配列
     */
    public function resolve(string $host): array;
}
