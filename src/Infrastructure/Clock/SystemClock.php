<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Clock;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Provides the authoritative time from the operating system clock.
 */
final class SystemClock implements ClockInterface {
    /**
     * Return the current system time in UTC with millisecond precision.
     *
     * @return DateTimeImmutable Current authoritative instant.
     */
    public function now(): DateTimeImmutable {
        return UtcDateTime::normalize(new DateTimeImmutable('now', new DateTimeZone('UTC')));
    }
}
