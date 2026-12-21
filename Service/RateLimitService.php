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
 * prepare_order は 20/min、place_order は 5/min、feedback は 60/hour、他は 120/min。
 * IP 単位の試行制限として mcp_request（全 POST）600/min・mcp_auth_fail（認証失敗）30/15分 がある。
 *
 * 読み書きは RateLimitLock（flock）でプロセス間排他する（#26）。
 * PHP-FPM の複数ワーカーが同じファイルキャッシュを共有する構成でも、
 * 同じキーのカウントを失わない（マルチホストでロックを共有しない構成は残課題）。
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
        // フィードバック投稿は公開の書き込み。セッション単位の重複防止とは別に IP で抑える。
        'feedback' => 60,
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
        'feedback' => 3600,
    ];

    private const DEFAULT_WINDOW_SECONDS = 60;

    /** @var RateLimitLock */
    private $lock;

    public function __construct(
        private CacheItemPoolInterface $cache,
        ?RateLimitLock $lock = null,
    ) {
        $this->lock = $lock ?? new RateLimitLock();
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
     * 注意 (非アトミック): read-modify-write の競合は RateLimitLock（flock）で
     * プロセス間排他する（#26）。ロックファイルが開けない環境では警告を残して
     * ロックなしで続行する（RateLimitLock のコメントを参照）。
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

        $this->increment($key, $limit, $window);
    }

    /**
     * 呼び出し側が上限と窓（秒）を決めてカウントを消費する。
     *
     * チャット API の `chat` / `email-reply-request` のように上限が設定や
     * エンドポイントごとに違う場所で使う（#25）。
     * 処理の前に呼んでバケットを予約するため、並列リクエストでも上限を超えない。
     *
     * `$key` は他の用途と被らない接頭辞付きの文字列（例: `chat.session.<uuid>`）。
     *
     * @throws RateLimitExceededException
     */
    public function consume(string $key, int $limit, int $windowSeconds): void
    {
        if ($limit <= 0 || $windowSeconds <= 0) {
            return;
        }

        $slot = intdiv(time(), $windowSeconds);
        $sanitized = str_replace([':', '.', '/'], '_', $key);
        $raw = sprintf('mcp.ratelimit.%s.%d', $sanitized, $slot);
        $psrKey = preg_replace('/[^A-Za-z0-9_.]/', '_', $raw);

        $this->increment($psrKey, $limit, $windowSeconds);
    }

    /**
     * 1 回分を数えて上限を超えていれば例外にする。
     *
     * 読み書きはロックで囲む。超過後も数は増やし続ける（Retry-After は窓の
     * 残りではなく窓幅を返す既存仕様を維持する）。
     *
     * @throws RateLimitExceededException
     */
    private function increment(string $key, int $limit, int $window): void
    {
        $count = 0;
        $this->lock->synchronized($key, function () use ($key, $window, &$count): void {
            $item = $this->cache->getItem($key);
            $count = $item->isHit() ? (int) $item->get() : 0;
            $count++;

            $item->set($count);
            // バケット幅で失効させる（分単位なら 60 秒、時単位なら 3600 秒）
            $item->expiresAfter($window);
            $this->cache->save($item);
        });

        if ($count > $limit) {
            throw new RateLimitExceededException($limit, $window);
        }
    }
}
