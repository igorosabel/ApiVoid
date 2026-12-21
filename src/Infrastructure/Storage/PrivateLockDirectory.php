<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Storage;

use RuntimeException;

/**
 * Manages stable lock files inside a private profile storage directory.
 */
final readonly class PrivateLockDirectory {
    /**
     * Initialize a validated private lock directory.
     *
     * @param string $path Canonical lock directory path.
     */
    private function __construct(private string $path) {}

    /**
     * Prepare the private runtime lock directory.
     *
     * @param string $storageRoot Canonical profile storage root.
     * @return self Validated private lock directory.
     */
    public static function fromStorageRoot(string $storageRoot): self {
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
            throw new RuntimeException('STORAGE_RUNTIME_USER_INVALID');
        }

        $storageRoot = rtrim($storageRoot, '/');

        self::assertPrivateDirectory($storageRoot);

        $runtimeDirectory = $storageRoot . '/runtime';
        $lockDirectory = $runtimeDirectory . '/locks';

        self::ensurePrivateDirectory($runtimeDirectory);
        self::ensurePrivateDirectory($lockDirectory);

        return new self($lockDirectory);
    }

    /**
     * Create a private directory if it does not exist.
     *
     * Existing directories are validated without changing permissions.
     *
     * @param string $path Directory path.
     * @return void
     */
    private static function ensurePrivateDirectory(string $path): void {
        clearstatcache(true);

        if (@lstat($path) === false) {
            @mkdir($path, 0700);
        }

        self::assertPrivateDirectory($path);
    }

    /**
     * Verify a canonical private directory owned by the runtime user.
     *
     * @param string $path Directory path.
     * @return void
     */
    private static function assertPrivateDirectory(string $path): void {
        clearstatcache(true);

        $stat = @lstat($path);

        if (
            $path === '' ||
            !str_starts_with($path, '/') ||
            $stat === false ||
            is_link($path) ||
            !is_dir($path) ||
            realpath($path) !== $path ||
            ($stat['mode'] & 07777) !== 0700 ||
            $stat['uid'] !== posix_geteuid() ||
            !is_readable($path) ||
            !is_writable($path) ||
            !is_executable($path)
        ) {
            throw new RuntimeException('STORAGE_DIRECTORY_INVALID');
        }
    }

    /**
     * Verify the metadata of a private regular lock file.
     *
     * @param array $stat File metadata.
     * @return void
     */
    private static function assertPrivateFile(array $stat): void {
        if (
            ($stat['mode'] & 0177777) !== 0100600 ||
            $stat['uid'] !== posix_geteuid() ||
            $stat['nlink'] !== 1
        ) {
            throw new RuntimeException('STORAGE_LOCK_FILE_INVALID');
        }
    }

    /**
     * Open a stable private lock file without truncating or replacing it.
     *
     * The caller owns the returned resource and must close it.
     *
     * @param string $name Internal logical lock name without extension.
     * @return resource Open lock file handle.
     */
    public function open(string $name) {
        if (preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $name) !== 1) {
            throw new RuntimeException('STORAGE_LOCK_NAME_INVALID');
        }

        self::assertPrivateDirectory(dirname($this->path));

        self::assertPrivateDirectory($this->path);

        $path = $this->path . '/' . $name . '.lock';

        clearstatcache(true);

        $existing = @lstat($path);
        $handle = false;

        if ($existing === false) {
            // Create new lock files exclusively with private permissions.
            $previousUmask = umask(0077);

            try {
                $handle = @fopen($path, 'x+b');
            } finally {
                umask($previousUmask);
            }
        }

        if ($handle === false) {
            // Another process may have created the file concurrently.
            clearstatcache(true);

            $existing = @lstat($path);

            if ($existing === false || is_link($path) || realpath($path) !== $path) {
                throw new RuntimeException('STORAGE_LOCK_FILE_INVALID');
            }

            self::assertPrivateFile($existing);

            $handle = @fopen($path, 'r+b');
        }

        if ($handle === false) {
            throw new RuntimeException('STORAGE_LOCK_OPEN_FAILED');
        }

        try {
            clearstatcache(true);

            $opened = fstat($handle);
            $current = @lstat($path);

            if ($opened === false || $current === false || realpath($path) !== $path) {
                throw new RuntimeException('STORAGE_LOCK_FILE_INVALID');
            }

            self::assertPrivateFile($opened);
            self::assertPrivateFile($current);

            if ($opened['dev'] !== $current['dev'] || $opened['ino'] !== $current['ino']) {
                throw new RuntimeException('STORAGE_LOCK_IDENTITY_CHANGED');
            }
        } catch (\Throwable $exception) {
            fclose($handle);

            throw $exception;
        }

        return $handle;
    }
}
