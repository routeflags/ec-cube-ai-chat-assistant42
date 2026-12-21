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
 * キーの SHA-256 ごとに別のロックファイルを作り、
 * `flock(LOCK_EX)` で 1 つのクリティカルセクションに閉じる。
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
    public function __construct(
        private ?string $directory = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * キー単位のロックを取ってコールバックを実行する。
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

        return rtrim($directory, "/\\") . DIRECTORY_SEPARATOR
            . 'ai_chat_assistant_ratelimit_' . hash('sha256', $key) . '.lock';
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
