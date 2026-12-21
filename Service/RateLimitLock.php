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

use Psr\Log\LoggerInterface;

/**
 * レート制限の読み書きをプロセス間で排他するロック。
 *
 * EC-CUBE の実運用は PHP-FPM の複数ワーカー + ファイルシステムキャッシュ
 * （`cache.app`）なので、同じキャッシュを共有するプロセス間でロックを共有できれば
 * 読み書きの競合を防げる。
 *
 * ロックファイルはキーごとには作らず、キーの SHA-256 の先頭 2 桁（16 進）で
 * 256 個の固定シャードに分ける（`ai_chat_assistant_ratelimit_<shard>.lock`）。
 * レート制限のキーはスロット番号（分・時・15 分）や IP・セッション ID を含み
 * 無制限に増え続けるため、キーごとにファイルを作ると `/tmp` が埋まる。
 * 異なるキーが同じシャードを共有することになるが、クリティカルセクションは
 * キャッシュの読み書きだけでマイクロ秒なので、実用上問題ない。
 * ファイル数は 256 で頭打ちになり、削除も不要。
 *
 * ロックファイルは `sys_get_temp_dir()` 配下に置く（テストでは
 * コンストラクタでディレクトリを差し替えられる）。
 *
 * ロックファイルを開けない・ロックできない環境では、警告を残してロックなしで
 * コールバックを実行する（fail-open）。理由: レート制限は「超過を許すと困る」が
 * 「正当な利用者を止め続ける」方が影響が大きいため、ファイルシステム異常で
 * API 全体を 500 にしない。代わりに警告を残して、競合しうる旧来の振る舞いに
 * 戻す。
 */
class RateLimitLock
{
    /** ロックファイルのシャード数（SHA-256 の先頭 2 桁 hex = 256 個）。 */
    public const SHARD_COUNT = 256;

    public function __construct(
        private ?string $directory = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * キーに対応するシャードのロックを取ってコールバックを実行する。
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function synchronized(string $key, callable $callback): mixed
    {
        $path = $this->lockPath($key);
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            $this->warn('Cannot open rate limit lock file; continuing without lock (concurrent counts may race)', $path);

            return $callback();
        }

        try {
            if (!@flock($handle, LOCK_EX)) {
                $this->warn('Cannot acquire rate limit lock; continuing without lock (concurrent counts may race)', $path);

                return $callback();
            }

            try {
                return $callback();
            } finally {
                @flock($handle, LOCK_UN);
            }
        } finally {
            @fclose($handle);
        }
    }

    private function lockPath(string $key): string
    {
        $directory = $this->directory ?? sys_get_temp_dir();
        $shard = substr(hash('sha256', $key), 0, 2);

        return rtrim($directory, "/\\") . DIRECTORY_SEPARATOR
            . 'ai_chat_assistant_ratelimit_' . $shard . '.lock';
    }

    private function warn(string $message, string $path): void
    {
        if ($this->logger === null) {
            return;
        }

        try {
            $this->logger->warning($message, ['path' => $path]);
        } catch (\Throwable) {
            // ログの失敗でレート制限の処理を止めない
        }
    }
}
