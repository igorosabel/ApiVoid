<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Clock;

use DateTimeImmutable;

/**
 * Provides the authoritative UTC time used by application services.
 */
interface ClockInterface {
    /**
     * Return the current UTC instant truncated to millisecond precision.
     *
     * @return DateTimeImmutable Current authoritative instant.
     */
    public function now(): DateTimeImmutable;
}
