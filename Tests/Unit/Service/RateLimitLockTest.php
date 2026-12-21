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

namespace Plugin\AiChatAssistant42\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use Plugin\AiChatAssistant42\Service\RateLimitLock;
use Psr\Log\Test\TestLogger;

/**
 * レート制限のプロセス間ロック（#26）。
 *
 * 実際のプロセス間排他は RateLimitServiceConcurrencyTest が確かめる。
 * ここではコールバックの戻り値・シャードごとのロックファイル・ファイル数が
 * シャード数で頭打ちになること・ファイルが作れない環境でのフォールバックを見る。
 */
class RateLimitLockTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ai_chat_lock_test_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);
    }

    public function testSynchronizedRunsCallbackAndReturnsResult(): void
    {
        $lock = new RateLimitLock($this->dir);

        $result = $lock->synchronized('key-1', static fn (): string => 'done');

        $this->assertSame('done', $result);
        $files = glob($this->dir . '/*.lock') ?: [];
        $this->assertCount(1, $files);
        $shard = substr(hash('sha256', 'key-1'), 0, 2);
        $this->assertSame('ai_chat_assistant_ratelimit_' . $shard . '.lock', basename($files[0]));
    }

    /**
     * 同じシャードに当たる別キーは同じロックファイルを共有する（ファイルを増やさない）。
     */
    public function testKeysInTheSameShardShareOneLockFile(): void
    {
        $lock = new RateLimitLock($this->dir);
        $sameShard = $this->findKeyWithSameShard(substr(hash('sha256', 'key-a'), 0, 2), 'key-a');

        $lock->synchronized('key-a', static fn (): null => null);
        $lock->synchronized($sameShard, static fn (): null => null);

        $this->assertCount(1, glob($this->dir . '/*.lock') ?: []);
    }

    public function testKeysInDifferentShardsUseDifferentLockFiles(): void
    {
        $lock = new RateLimitLock($this->dir);
        $firstShard = substr(hash('sha256', 'key-a'), 0, 2);
        $otherShardKey = $this->findKeyWithDifferentShard($firstShard);

        $lock->synchronized('key-a', static fn (): null => null);
        $lock->synchronized($otherShardKey, static fn (): null => null);

        $this->assertCount(2, glob($this->dir . '/*.lock') ?: []);
    }

    /**
     * スロット違い・クライアント違いでキーがいくら増えても、ロックファイルの
     * 総数はシャード数（256）を超えない（/tmp が埋まらない）。
     */
    public function testLockFileCountStaysWithinTheShardCount(): void
    {
        $lock = new RateLimitLock($this->dir);
        $shards = [];

        for ($i = 0; $i < 2000; $i++) {
            $key = sprintf('mcp.ratelimit.ip.10_0.%d.%d.default.%d', intdiv($i, 250), $i % 250, $i);
            $lock->synchronized($key, static fn (): null => null);
            $shards[substr(hash('sha256', $key), 0, 2)] = true;
        }

        $files = glob($this->dir . '/*.lock') ?: [];
        $this->assertLessThanOrEqual(RateLimitLock::SHARD_COUNT, count($files), 'ロックファイルは 256 個で頭打ち');
        $this->assertSame(count($shards), count($files), '使われたシャードの数だけファイルがある');
        foreach ($files as $file) {
            $this->assertMatchesRegularExpression('/^ai_chat_assistant_ratelimit_[0-9a-f]{2}\.lock$/', basename($file));
        }
    }

    private function findKeyWithSameShard(string $shard, string $exclude): string
    {
        for ($i = 0; $i < 100000; $i++) {
            $candidate = 'same-shard-key-' . $i;
            if ($candidate !== $exclude && substr(hash('sha256', $candidate), 0, 2) === $shard) {
                return $candidate;
            }
        }
    }

    private function findKeyWithDifferentShard(string $shard): string
    {
        for ($i = 0; $i < 100000; $i++) {
            $candidate = 'other-shard-key-' . $i;
            if (substr(hash('sha256', $candidate), 0, 2) !== $shard) {
                return $candidate;
            }
        }
    }

    /**
     * ロックファイルが開けない（ディレクトリが無い）場合は、警告を残して
     * ロックなしでコールバックを実行する（API を 500 にしない）。
     */
    public function testUnusableLockDirectoryFallsBackToRunningTheCallback(): void
    {
        $logger = new TestLogger();
        $lock = new RateLimitLock($this->dir . '/missing', $logger);

        $result = $lock->synchronized('key-1', static fn (): string => 'ran');

        $this->assertSame('ran', $result);
        $this->assertTrue($logger->hasWarningRecords(), 'フォールバック時は warning を残す');
    }
}
