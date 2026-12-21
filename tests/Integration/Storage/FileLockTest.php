<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Integration\Storage;

use InvalidArgumentException;
use Osumi\OsumiFramework\App\Infrastructure\Clock\MonotonicClock;
use Osumi\OsumiFramework\App\Infrastructure\Storage\FileLock;
use Osumi\OsumiFramework\App\Infrastructure\Storage\PrivateLockDirectory;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Integration tests for private filesystem locking.
 */
final class FileLockTest extends TestCase {
    private ?string $fixtureRoot = null;

    private PrivateLockDirectory $directory;

    /**
     * Create an independent private storage fixture.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $temporaryRoot = realpath(sys_get_temp_dir());

        self::assertIsString($temporaryRoot);

        $path = $temporaryRoot . '/apivoid-locks-' . bin2hex(random_bytes(16));

        self::assertTrue(mkdir($path, 0700));

        $this->fixtureRoot = $path;

        $this->directory = PrivateLockDirectory::fromStorageRoot($path);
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
     * Build the expected path of a fixture lock file.
     *
     * @param string $name Logical lock name.
     * @return string Lock file path.
     */
    private function lockPath(string $name): string {
        return $this->fixtureRoot . '/runtime/locks/' . $name . '.lock';
    }

    /**
     * Verify private directory and file permissions.
     *
     * @return void
     */
    public function testPrivatePermissions(): void {
        $lock = FileLock::tryAcquire($this->directory, 'permissions');

        self::assertNotNull($lock);

        try {
            clearstatcache(true);

            self::assertSame(0700, fileperms($this->fixtureRoot . '/runtime') & 0777);

            self::assertSame(0700, fileperms($this->fixtureRoot . '/runtime/locks') & 0777);

            self::assertSame(0600, fileperms($this->lockPath('permissions')) & 0777);

            self::assertSame(posix_geteuid(), fileowner($this->lockPath('permissions')));
        } finally {
            $lock->release();
        }
    }

    /**
     * Verify exclusion and subsequent reacquisition.
     *
     * @return void
     */
    public function testExclusiveAcquisitionAndRelease(): void {
        $first = FileLock::tryAcquire($this->directory, 'exclusive');

        self::assertNotNull($first);

        try {
            self::assertNull(FileLock::tryAcquire($this->directory, 'exclusive'));
        } finally {
            $first->release();
        }

        $second = FileLock::tryAcquire($this->directory, 'exclusive');

        self::assertNotNull($second);

        $second->release();
    }

    /**
     * Verify that independent lock names do not block each other.
     *
     * @return void
     */
    public function testIndependentLocks(): void {
        $first = FileLock::tryAcquire($this->directory, 'first');

        self::assertNotNull($first);

        try {
            $second = FileLock::tryAcquire($this->directory, 'second');

            self::assertNotNull($second);

            $second->release();
        } finally {
            $first->release();
        }
    }

    /**
     * Verify that releasing and reacquiring preserves the inode.
     *
     * @return void
     */
    public function testStableFileIdentity(): void {
        $lock = FileLock::tryAcquire($this->directory, 'stable');

        self::assertNotNull($lock);

        try {
            clearstatcache(true);

            $before = stat($this->lockPath('stable'));

            self::assertIsArray($before);
        } finally {
            $lock->release();
        }

        self::assertFileExists($this->lockPath('stable'));

        $lock = FileLock::tryAcquire($this->directory, 'stable');

        self::assertNotNull($lock);

        try {
            clearstatcache(true);

            $after = stat($this->lockPath('stable'));

            self::assertIsArray($after);

            self::assertSame($before['dev'], $after['dev']);

            self::assertSame($before['ino'], $after['ino']);
        } finally {
            $lock->release();
        }
    }

    /**
     * Verify that identifier traversal attempts are rejected.
     *
     * @return void
     */
    public function testInvalidLockNameIsRejected(): void {
        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('STORAGE_LOCK_NAME_INVALID');

        FileLock::tryAcquire($this->directory, '../outside');
    }

    /**
     * Verify that symbolic lock file links are rejected.
     *
     * @return void
     */
    public function testSymbolicFileLinkIsRejected(): void {
        $target = $this->fixtureRoot . '/target';

        self::assertNotFalse(file_put_contents($target, 'protected'));

        self::assertTrue(chmod($target, 0600));

        self::assertTrue(symlink($target, $this->lockPath('symbolic')));

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('STORAGE_LOCK_FILE_INVALID');

        FileLock::tryAcquire($this->directory, 'symbolic');
    }

    /**
     * Verify that hard-linked lock files are rejected.
     *
     * @return void
     */
    public function testHardLinkIsRejected(): void {
        $target = $this->fixtureRoot . '/target';

        self::assertNotFalse(file_put_contents($target, 'protected'));

        self::assertTrue(chmod($target, 0600));

        self::assertTrue(link($target, $this->lockPath('hardlink')));

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('STORAGE_LOCK_FILE_INVALID');

        FileLock::tryAcquire($this->directory, 'hardlink');
    }

    /**
     * Verify that unsafe file permissions are rejected.
     *
     * @return void
     */
    public function testUnsafeFilePermissionsAreRejected(): void {
        $path = $this->lockPath('unsafe');

        self::assertNotFalse(file_put_contents($path, ''));

        self::assertTrue(chmod($path, 0644));

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('STORAGE_LOCK_FILE_INVALID');

        FileLock::tryAcquire($this->directory, 'unsafe');
    }

    /**
     * Verify that a non-private directory is rejected.
     *
     * @return void
     */
    public function testUnsafeDirectoryIsRejected(): void {
        $runtime = $this->fixtureRoot . '/runtime';

        self::assertTrue(chmod($runtime, 0755));

        try {
            $this->expectException(RuntimeException::class);

            $this->expectExceptionMessage('STORAGE_DIRECTORY_INVALID');

            FileLock::tryAcquire($this->directory, 'unsafe-directory');
        } finally {
            self::assertTrue(chmod($runtime, 0700));
        }
    }

    /**
     * Verify that contended acquisition returns null after waiting.
     *
     * @return void
     */
    public function testBoundedAcquisitionTimeout(): void {
        $first = FileLock::tryAcquire($this->directory, 'timeout');

        self::assertNotNull($first);

        $clock = new MonotonicClock();

        try {
            $startedAt = $clock->nowNanoseconds();

            $second = FileLock::acquire($this->directory, 'timeout', 30);

            $elapsed = $clock->nowNanoseconds() - $startedAt;

            self::assertNull($second);

            self::assertGreaterThanOrEqual(30000000, $elapsed);
        } finally {
            $first->release();
        }

        $lock = FileLock::acquire($this->directory, 'timeout', 30);

        self::assertNotNull($lock);

        $lock->release();
    }

    /**
     * Verify that negative waiting periods are rejected.
     *
     * @return void
     */
    public function testInvalidTimeoutIsRejected(): void {
        $this->expectException(InvalidArgumentException::class);

        $this->expectExceptionMessage('STORAGE_LOCK_TIMEOUT_INVALID');

        FileLock::acquire($this->directory, 'invalid-timeout', -1);
    }

    /**
     * Verify that repeated release calls are safe.
     *
     * @return void
     */
    public function testRepeatedReleaseIsSafe(): void {
        $first = FileLock::tryAcquire($this->directory, 'release');

        self::assertNotNull($first);

        $first->release();

        $second = FileLock::tryAcquire($this->directory, 'release');

        self::assertNotNull($second);

        try {
            $first->release();

            self::assertNull(FileLock::tryAcquire($this->directory, 'release'));
        } finally {
            $second->release();
        }
    }

    /**
     * Verify exclusion between independent PHP processes.
     *
     * @return void
     */
    public function testIndependentProcessExclusion(): void {
        $first = FileLock::tryAcquire($this->directory, 'process');

        self::assertNotNull($first);

        try {
            self::assertSame('BUSY', $this->runChild());
        } finally {
            $first->release();
        }

        self::assertSame('ACQUIRED', $this->runChild());
    }

    /**
     * Start a separate PHP process to attempt lock acquisition.
     *
     * @return string Child process result.
     */
    private function runChild(): string {
        $autoload = dirname(__DIR__, 3) . '/vendor/autoload.php';

        $code = <<<'PHP'
        require $argv[1];

        $directory =
            \Osumi\OsumiFramework\App\Infrastructure\Storage\PrivateLockDirectory
                ::fromStorageRoot($argv[2]);

        $lock =
            \Osumi\OsumiFramework\App\Infrastructure\Storage\FileLock
                ::tryAcquire($directory, 'process');

        if ($lock === null) {
            echo 'BUSY';
            exit(0);
        }

        try {
            echo 'ACQUIRED';
        } finally {
            $lock->release();
        }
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
            $output = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);

            $exitCode = proc_close($process);
        }

        self::assertSame(0, $exitCode);
        self::assertSame('', $errors);
        self::assertIsString($output);

        return trim($output);
    }
}
