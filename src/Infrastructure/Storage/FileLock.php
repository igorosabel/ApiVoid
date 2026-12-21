<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Storage;

use InvalidArgumentException;
use Osumi\OsumiFramework\App\Infrastructure\Clock\MonotonicClock;
use RuntimeException;

/**
 * Represents an acquired exclusive filesystem lock.
 */
final class FileLock {
    private const MAX_TIMEOUT_MS = 60000;
    private const RETRY_INTERVAL_NS = 10000000;

    /**
     * Own an acquired lock file handle.
     *
     * @param resource|null $handle Acquired lock file handle.
     */
    private function __construct(private mixed $handle) {}

    /**
     * Prevent cloning an object that owns an acquired lock.
     *
     * @return void
     */
    private function __clone(): void {}

    /**
     * Attempt to acquire an exclusive lock without waiting.
     *
     * Returns null only when another holder owns the lock.
     *
     * @param PrivateLockDirectory $directory Private lock directory.
     * @param string $name Logical lock name.
     * @return self|null Acquired lock or null if occupied.
     */
    public static function tryAcquire(PrivateLockDirectory $directory, string $name): ?self {
        $handle = $directory->open($name);

        $wouldBlock = 0;

        if (@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            return new self($handle);
        }

        fclose($handle);

        if ($wouldBlock === 1) {
            return null;
        }

        throw new RuntimeException('STORAGE_LOCK_ACQUIRE_FAILED');
    }

    /**
     * Attempt to acquire a lock within a bounded waiting period.
     *
     * @param PrivateLockDirectory $directory Private lock directory.
     * @param string $name Logical lock name.
     * @param int $timeoutMs Maximum contention waiting time.
     * @return self|null Acquired lock or null on timeout.
     */
    public static function acquire(
        PrivateLockDirectory $directory,
        string $name,
        int $timeoutMs,
    ): ?self {
        if ($timeoutMs < 0 || $timeoutMs > self::MAX_TIMEOUT_MS) {
            throw new InvalidArgumentException('STORAGE_LOCK_TIMEOUT_INVALID');
        }

        $clock = new MonotonicClock();

        $startedAt = $clock->nowNanoseconds();
        $timeoutNs = $timeoutMs * 1000000;

        $lock = self::tryAcquire($directory, $name);

        if ($lock !== null || $timeoutMs === 0) {
            return $lock;
        }

        while (true) {
            $elapsed = $clock->nowNanoseconds() - $startedAt;
            $remaining = $timeoutNs - $elapsed;

            if ($remaining <= 0) {
                return null;
            }

            $sleepNs = min($remaining, self::RETRY_INTERVAL_NS);

            usleep(max(1, intdiv($sleepNs, 1000)));

            if ($clock->nowNanoseconds() - $startedAt >= $timeoutNs) {
                return null;
            }

            $lock = self::tryAcquire($directory, $name);

            if ($lock !== null) {
                return $lock;
            }
        }
    }

    /**
     * Release the acquired lock without removing its file.
     *
     * Repeated release calls are safe.
     *
     * @return void
     */
    public function release(): void {
        if (!is_resource($this->handle)) {
            return;
        }

        @flock($this->handle, LOCK_UN);
        fclose($this->handle);

        $this->handle = null;
    }

    /**
     * Release the lock when its owner is destroyed.
     *
     * Explicit release in a finally block remains preferred.
     */
    public function __destruct() {
        $this->release();
    }
}
