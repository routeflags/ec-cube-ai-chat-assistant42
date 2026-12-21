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

/**
 * 並列リクエストでレート制限の上限を超えないことを確かめる（#26）。
 *
 * 実際に別プロセスの PHP を複数同時に起動し、同じファイルキャッシュ
 * ディレクトリ・同じキーでカウントする。読取・更新の間に排他が無ければ
 * 成功件数が上限を超えるため、これで原子的性を固定する。
 *
 * 外部サービス・ポートは使わない。子プロセスは go ファイルが現れるまで
 * 待ってから一斉に計測する（起動時間のばらつきで直列にならないようにする）。
 */
class RateLimitServiceConcurrencyTest extends TestCase
{
    private string $workDir;
    private string $workerPath;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        $this->workDir = sys_get_temp_dir() . '/ai_chat_rl_conc_' . bin2hex(random_bytes(6));
        mkdir($this->workDir . '/cache', 0777, true);
        mkdir($this->workDir . '/locks', 0777, true);

        $this->workerPath = $this->workDir . '/worker.php';
        $autoload = var_export($root . '/vendor/autoload.php', true);
        $workerBody = <<<'PHP'
<?php

use Plugin\AiChatAssistant42\Service\RateLimitExceededException;
use Plugin\AiChatAssistant42\Service\RateLimitLock;
use Plugin\AiChatAssistant42\Service\RateLimitService;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

[$mode, $cacheDir, $lockDir, $goFile, $key, $limit, $window] = array_slice($argv, 1);
$deadline = microtime(true) + 10;
while (!file_exists($goFile)) {
    if (microtime(true) > $deadline) {
        fwrite(STDERR, "barrier timeout\n");
        exit(2);
    }
    usleep(1000);
}

$cache = new FilesystemAdapter('', 0, $cacheDir);
$service = new RateLimitService($cache, new RateLimitLock($lockDir));
try {
    if ($mode === 'enforce') {
        $service->enforce($key, 'register');
    } else {
        $service->consume($key, (int) $limit, (int) $window);
    }
    echo 'OK';
} catch (RateLimitExceededException) {
    echo 'LIMIT';
}
PHP;
        $script = "<?php\n\nrequire " . $autoload . ";\n\n" . substr($workerBody, 6);
        file_put_contents($this->workerPath, $script);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->workDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($this->workDir);
    }

    /**
     * 子プロセスを $count 個並列に起動し、go ファイルで一斉に走らせて
     * OK / LIMIT の件数を返す。
     *
     * @return array{ok: int, limited: int}
     */
    private function runParallel(
        string $mode,
        string $key,
        int $limit,
        int $window,
        int $count,
    ): array {
        $goFile = $this->workDir . '/go_' . bin2hex(random_bytes(4));
        $processes = [];
        $pipes = [];

        for ($i = 0; $i < $count; $i++) {
            $command = [
                PHP_BINARY,
                $this->workerPath,
                $mode,
                $this->workDir . '/cache',
                $this->workDir . '/locks',
                $goFile,
                $key,
                (string) $limit,
                (string) $window,
            ];
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = proc_open($command, $descriptors, $pipes[$i]);
            $this->assertIsResource($process, '子プロセスを起動できなかった');
            fclose($pipes[$i][0]);
            $processes[$i] = $process;
        }

        // 全プロセスが起動してバリアで待っている頃に一斉開始する
        usleep(600000);
        touch($goFile);

        $ok = 0;
        $limited = 0;
        foreach ($processes as $i => $process) {
            $stdout = stream_get_contents($pipes[$i][1]);
            $stderr = stream_get_contents($pipes[$i][2]);
            fclose($pipes[$i][1]);
            fclose($pipes[$i][2]);
            proc_close($process);

            $this->assertSame('', (string) $stderr, '子プロセスがエラーを出した: ' . $stderr);
            if ($stdout === 'OK') {
                $ok++;
            } elseif ($stdout === 'LIMIT') {
                $limited++;
            } else {
                $this->fail('子プロセスの出力が想定外: ' . var_export($stdout, true));
            }
        }

        return ['ok' => $ok, 'limited' => $limited];
    }

    /**
     * 窓の境界をまたぐとカウントが別バケットになるため、残り時間が少ない
     * うちは待ってから実行する。
     */
    private function avoidWindowBoundary(int $window): void
    {
        $remaining = $window - (time() % $window);
        if ($remaining < 10) {
            sleep(11 - $remaining);
        }
    }

    public function testParallelConsumeNeverExceedsTheLimit(): void
    {
        $window = 86400;
        $limit = 3;
        $this->avoidWindowBoundary($window);

        $result = $this->runParallel(
            'consume',
            'chat.session.paralleltest',
            $limit,
            $window,
            12
        );

        $this->assertSame($limit, $result['ok'], '並列でも成功は上限ちょうど');
        $this->assertSame(12 - $limit, $result['limited']);
    }

    public function testParallelEnforceRegisterNeverExceedsTheLimit(): void
    {
        $window = 3600;
        $limit = 10;
        $this->avoidWindowBoundary($window);

        $result = $this->runParallel(
            'enforce',
            'ip.parallel-register-test',
            $limit,
            $window,
            20
        );

        $this->assertSame($limit, $result['ok'], '並列でも register(10/h) の成功は 10 件');
        $this->assertSame(20 - $limit, $result['limited']);
    }
}
