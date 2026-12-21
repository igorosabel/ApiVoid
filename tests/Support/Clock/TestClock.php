<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Support\Clock;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use Osumi\OsumiFramework\App\Infrastructure\Clock\ClockInterface;
use Osumi\OsumiFramework\App\Infrastructure\Clock\UtcDateTime;

/**
 * Provides a deterministic and manually controlled clock for tests.
 *
 * This implementation must never be selected by production code.
 */
final class TestClock implements ClockInterface {
    private DateTimeImmutable $instant;

    /**
     * Initialize the clock at a deterministic instant.
     *
     * @param DateTimeImmutable $instant Initial instant.
     */
    public function __construct(DateTimeImmutable $instant) {
        $this->instant = UtcDateTime::normalize($instant);
    }

    /**
     * Return the current simulated instant.
     *
     * @return DateTimeImmutable Current simulated instant.
     */
    public function now(): DateTimeImmutable {
        return $this->instant;
    }

    /**
     * Replace the current simulated instant.
     *
     * This method can also simulate backward clock adjustments.
     *
     * @param DateTimeImmutable $instant New simulated instant.
     * @return void
     */
    public function setNow(DateTimeImmutable $instant): void {
        $this->instant = UtcDateTime::normalize($instant);
    }

    /**
     * Advance the simulated clock by a non-negative duration.
     *
     * @param int $milliseconds Duration in milliseconds.
     * @return void
     *
     * @throws InvalidArgumentException If the duration is negative.
     */
    public function advanceMilliseconds(int $milliseconds): void {
        if ($milliseconds < 0) {
            throw new InvalidArgumentException('CLOCK_ADVANCE_MUST_BE_NON_NEGATIVE');
        }

        $seconds = intdiv($milliseconds, 1000);
        $remainingMilliseconds = $milliseconds % 1000;

        $next = $this->instant;

        if ($seconds > 0) {
            $next = $next->add(new DateInterval('PT' . $seconds . 'S'));
        }

        if ($remainingMilliseconds > 0) {
            $next = $next->modify('+' . $remainingMilliseconds . ' milliseconds');
        }

        $this->instant = UtcDateTime::normalize($next);
    }
}
