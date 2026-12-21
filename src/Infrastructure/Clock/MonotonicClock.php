<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Clock;

use RuntimeException;

/**
 * Provides monotonic timestamps for technical duration measurements.
 *
 * Monotonic timestamps are not calendar instants and must not be persisted
 * or used as authoritative game timestamps.
 */
final class MonotonicClock {
    /**
     * Return the current monotonic timestamp in nanoseconds.
     *
     * @return int Monotonic timestamp.
     *
     * @throws RuntimeException If an integer timestamp is unavailable.
     */
    public function nowNanoseconds(): int {
        $timestamp = hrtime(true);

        if (!is_int($timestamp)) {
            throw new RuntimeException('MONOTONIC_CLOCK_UNAVAILABLE');
        }

        return $timestamp;
    }
}
