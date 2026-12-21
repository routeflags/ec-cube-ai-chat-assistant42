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
 * ここではコールバックの戻り値・ロックファイルの作成・ファイルが作れない
 * 環境でのフォールバックを見る。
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
        $this->assertStringContainsString(hash('sha256', 'key-1'), $files[0]);
    }

    public function testDifferentKeysUseDifferentLockFiles(): void
    {
        $lock = new RateLimitLock($this->dir);

        $lock->synchronized('key-a', static fn (): null => null);
        $lock->synchronized('key-b', static fn (): null => null);

        $this->assertCount(2, glob($this->dir . '/*.lock') ?: []);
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
