<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Integration\Storage;

use Osumi\OsumiFramework\App\Infrastructure\Storage\FileLock;
use Osumi\OsumiFramework\App\Infrastructure\Storage\PrivateLockDirectory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Verifies filesystem lock recovery after abrupt process termination.
 */
final class FileLockProcessRecoveryTest extends TestCase {
    private ?string $fixtureRoot = null;

    /**
     * Create an independent private storage fixture.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $temporaryRoot = realpath(sys_get_temp_dir());

        self::assertIsString($temporaryRoot);

        $path = $temporaryRoot . '/apivoid-lock-recovery-' . bin2hex(random_bytes(16));

        self::assertTrue(mkdir($path, 0700));

        $this->fixtureRoot = $path;
    }

    /**
     * Remove only the independent temporary fixture.
     *
     * @return void
     */
    protected function tearDown(): void {
        try {
            if ($this->fixtureRoot !== null) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator(
                        $this->fixtureRoot,
                        RecursiveDirectoryIterator::SKIP_DOTS,
                    ),
                    RecursiveIteratorIterator::CHILD_FIRST,
                );

                foreach ($iterator as $entry) {
                    $path = $entry->getPathname();

                    if ($entry->isLink() || !$entry->isDir()) {
                        self::assertTrue(unlink($path));
                    } else {
                        self::assertTrue(rmdir($path));
                    }
                }

                self::assertTrue(rmdir($this->fixtureRoot));
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Verify that the operating system releases an acquired lock
     * when its owner is terminated without executing PHP cleanup.
     *
     * @return void
     */
    public function testRecoveryAfterAbruptProcessTermination(): void {
        self::assertNotNull($this->fixtureRoot);

        $directory = PrivateLockDirectory::fromStorageRoot($this->fixtureRoot);

        $lockPath = $this->fixtureRoot . '/runtime/locks/recovery.lock';

        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';

        $code = <<<'PHP'
        require $argv[1];

        $directory =
            \Osumi\OsumiFramework\App\Infrastructure\Storage\PrivateLockDirectory
                ::fromStorageRoot($argv[2]);

        $lock =
            \Osumi\OsumiFramework\App\Infrastructure\Storage\FileLock
                ::tryAcquire($directory, 'recovery');

        if ($lock === null) {
            fwrite(STDERR, "LOCK_ACQUISITION_FAILED\n");
            exit(1);
        }

        fwrite(STDOUT, "READY\n");
        fflush(STDOUT);

        // Bound the lifetime of the child even if the test is interrupted.
        sleep(30);

        exit(2);
        PHP;

        $process = proc_open(
            [PHP_BINARY, '-r', $code, $autoload, $this->fixtureRoot],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );

        self::assertIsResource($process);

        fclose($pipes[0]);

        try {
            self::assertTrue(stream_set_blocking($pipes[1], false));

            $output = '';
            $deadline = hrtime(true) + 10000000000;

            while ($output !== "READY\n" && hrtime(true) < $deadline) {
                $chunk = stream_get_contents($pipes[1]);

                self::assertIsString($chunk);

                $output .= $chunk;

                if ($output === "READY\n") {
                    break;
                }

                if (feof($pipes[1])) {
                    break;
                }

                usleep(10000);
            }

            self::assertSame("READY\n", $output);

            $runningStatus = proc_get_status($process);

            self::assertTrue($runningStatus['running']);

            clearstatcache(true);

            self::assertFileExists($lockPath);

            $initialStat = stat($lockPath);

            self::assertIsArray($initialStat);

            // The child owns the lock, so independent acquisition
            // must fail while the child remains alive.
            self::assertNull(FileLock::tryAcquire($directory, 'recovery'));

            // SIGKILL prevents the child from executing PHP cleanup.
            self::assertTrue(proc_terminate($process, 9));

            $terminationDeadline = hrtime(true) + 5000000000;

            do {
                $terminatedStatus = proc_get_status($process);

                if (!$terminatedStatus['running']) {
                    break;
                }

                usleep(10000);
            } while (hrtime(true) < $terminationDeadline);

            self::assertFalse($terminatedStatus['running']);

            self::assertTrue($terminatedStatus['signaled']);

            self::assertSame(9, $terminatedStatus['termsig']);

            self::assertSame('', stream_get_contents($pipes[2]));

            // The file must remain present after process termination.
            clearstatcache(true);

            self::assertFileExists($lockPath);

            // The operating system must have released the lock.
            $recoveredLock = FileLock::tryAcquire($directory, 'recovery');

            self::assertNotNull($recoveredLock);

            try {
                clearstatcache(true);

                $recoveredStat = stat($lockPath);

                self::assertIsArray($recoveredStat);

                self::assertSame($initialStat['dev'], $recoveredStat['dev']);

                self::assertSame($initialStat['ino'], $recoveredStat['ino']);

                self::assertSame(1, $recoveredStat['nlink']);

                self::assertSame(0600, $recoveredStat['mode'] & 0777);

                self::assertSame(posix_geteuid(), $recoveredStat['uid']);

                // Exclusivity must also remain effective after recovery.
                self::assertNull(FileLock::tryAcquire($directory, 'recovery'));
            } finally {
                $recoveredLock->release();
            }

            // Normal acquisition must continue working afterwards.
            $finalLock = FileLock::tryAcquire($directory, 'recovery');

            self::assertNotNull($finalLock);

            $finalLock->release();
        } finally {
            $status = proc_get_status($process);

            if ($status['running']) {
                proc_terminate($process, 9);
            }

            fclose($pipes[1]);
            fclose($pipes[2]);

            proc_close($process);
        }
    }
}
