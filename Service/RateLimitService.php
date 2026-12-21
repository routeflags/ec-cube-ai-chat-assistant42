<?php

declare(strict_types=1);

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

namespace Plugin\AiChatAssistant42\Service;

use Psr\Cache\CacheItemPoolInterface;

/**
 * MCP レート制限サービス。
 *
 * CacheItemPoolInterface (cache.app) に mcp.ratelimit.{client}.{tool}.{slot} キーでカウントを保存する。
 * バケットの幅は既定 60 秒（分単位）。WINDOW_SECONDS に載っているツールだけその秒数になる。
 * get_stock と authorize は 60/min、register（DCR）は 10/hour、
 * prepare_order は 20/min、place_order は 5/min、他は 120/min。
 * IP 単位の試行制限として mcp_request（全 POST）600/min・mcp_auth_fail（認証失敗）30/15分 がある。
 *
 * {client} は呼び出し側が渡す識別子（OAuth の会員 / トークン / IP）。
 */
class RateLimitService
{
    /** ツール別レート制限（バケットあたりの回数） */
    public const LIMITS = [
        'get_stock' => 60,
        'well_known' => 120,
        // 認可画面は人間がブラウザで開くもの。連打や列挙を抑える。
        'authorize' => 60,
        // トークン操作は機械だが、コード・トークンの総当たりを抑える。
        'token' => 60,
        'revoke' => 60,
        // クライアント登録（DCR）は書き込みを伴う。1 IP あたり 10 回/時。
        'register' => 10,
        // 注文の下見は現実的な会話の回数に合わせる（既定 120/分では発注の連打を止められない）。
        'prepare_order' => 20,
        // 確定は取り消せない。1 分 5 回を超える連打は操作ミスとみなす。
        'place_order' => 5,
        // /mcp の POST 全体に掛ける IP 単位の試行制限（認証の成否に関係なく数える）。
        // ChatGPT は共有 IP から来るので、会員・トークン単位の制限よりは緩くする。
        'mcp_request' => 600,
        // 認証失敗だけを数える IP 単位の制限。総当たりを抑えるため厳しめ（15 分 30 回）。
        'mcp_auth_fail' => 30,
        'default' => 120,
    ];

    /**
     * バケットの幅（秒）。載っていないツールは 60 秒（分単位）。
     *
     * @var array<string, int>
     */
    private const WINDOW_SECONDS = [
        'register' => 3600,
        'mcp_auth_fail' => 900,
    ];

    private const DEFAULT_WINDOW_SECONDS = 60;

    public function __construct(
        private CacheItemPoolInterface $cache,
    ) {
    }

    /**
     * レート制限を強制する。
     *
     * 制限超過時は RateLimitExceededException を throw する。
     *
     * 注意: CacheItemPoolInterface (cache.app / FilesystemAdapter) は PSR-6 準拠のため
     * キーに {}()/\@: を含められない。":" は reserved character なので "." に置換する。
     * IP に含まれる ":" "." "/" も "_" にサニタイズし、最終的に preg_replace で PSR-6 合法化する。
     *
     * 注意 (trusted_proxies): getClientIp() は framework.trusted_proxies / trusted_headers が
     * 正しく設定されている前提で X-Forwarded-For を信頼する。Cloudflare 等のプロキシ環境では
     * config/packages/framework.yaml で trusted_proxies: ['127.0.0.1', 'REMOTE_ADDR'] と
     * trusted_headers: ['x-forwarded-for','x-forwarded-proto'] を設定すること。
     * 未設定時は全ユーザが同一バケット (127.0.0.1) を共有し誤爆 DoS になる。
     *
     * 注意 (非アトミック): 本実装は read-modify-write のため並行リクエストで競合し
     * 制限を超過し得る（本来 15 になるべきところ 6 のまま等）。Phase2 で
     * symfony/rate-limiter (RateLimiterFactory) への移行を検討する。短期は
     * 閾値超過を許容する旨をコメントし、必要に応じて limit * 0.9 等の緩和を検討する。
     *
     * @param string $ip       クライアント識別キー（McpAccessPolicy が会員 / トークン / IP から作る）
     * @param string $toolName ツール名（get_stock / authorize は 60、register は 10、他は 120）
     *
     * @throws RateLimitExceededException
     */
    public function enforce(string $ip, string $toolName): void
    {
        $limit = self::LIMITS[$toolName] ?? self::LIMITS['default'];
        $window = self::WINDOW_SECONDS[$toolName] ?? self::DEFAULT_WINDOW_SECONDS;
        // ツール名はレート制限キーで分離（get_stock は厳格に別カウント）
        $normalizedTool = isset(self::LIMITS[$toolName]) ? $toolName : 'default';
        // バケットはバケット幅で区切る（60 秒なら分単位、3600 秒なら時単位に相当）。
        $slot = intdiv(time(), $window);
        // PSR-6 キーは ":" を含められないため "." に置換。IP の ":" "." "/" は "_" にサニタイズ。
        $sanitizedIp = str_replace([':', '.', '/'], '_', $ip);
        $raw = sprintf('mcp.ratelimit.%s.%s.%d', $sanitizedIp, $normalizedTool, $slot);
        $key = preg_replace('/[^A-Za-z0-9_.]/', '_', $raw);

        $item = $this->cache->getItem($key);
        $count = $item->isHit() ? (int) $item->get() : 0;
        $count++;

        $item->set($count);
        // バケット幅で失効させる（分単位なら 60 秒、時単位なら 3600 秒）
        $item->expiresAfter($window);
        $this->cache->save($item);

        if ($count > $limit) {
            throw new RateLimitExceededException($limit, $window);
        }
    }
}
