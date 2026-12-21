<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Unit\Infrastructure\Clock;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Osumi\OsumiFramework\App\Infrastructure\Clock\ClockInterface;
use Osumi\OsumiFramework\App\Infrastructure\Clock\MonotonicClock;
use Osumi\OsumiFramework\App\Infrastructure\Clock\SystemClock;
use Osumi\OsumiFramework\App\Infrastructure\Clock\UtcDateTime;
use Osumi\OsumiFramework\App\Tests\Support\Clock\TestClock;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for authoritative and monotonic clock foundations.
 */
final class ClockTest extends TestCase {
    /**
     * Verify timezone conversion without modifying the original instant.
     *
     * @return void
     */
    public function testNormalizationConvertsToUtc(): void {
        $original = new DateTimeImmutable('2026-12-21T14:30:15.123456+02:00');

        $normalized = UtcDateTime::normalize($original);

        self::assertSame('UTC', $normalized->getTimezone()->getName());

        self::assertSame('2026-12-21 12:30:15.123000', $normalized->format('Y-m-d H:i:s.u'));

        self::assertSame('2026-12-21 14:30:15.123456', $original->format('Y-m-d H:i:s.u'));
    }

    /**
     * Verify that normalization truncates instead of rounding.
     *
     * @return void
     */
    public function testNormalizationTruncatesMilliseconds(): void {
        $instant = new DateTimeImmutable('2026-12-21T23:59:59.999999Z');

        $normalized = UtcDateTime::normalize($instant);

        self::assertSame('2026-12-21T23:59:59.999Z', UtcDateTime::toIso8601($normalized));

        self::assertSame('999000', $normalized->format('u'));
    }

    /**
     * Verify truncation for an instant before the Unix epoch.
     *
     * @return void
     */
    public function testNormalizationBeforeUnixEpoch(): void {
        $instant = new DateTimeImmutable('1969-12-31T23:59:59.999999Z');

        self::assertSame('1969-12-31T23:59:59.999Z', UtcDateTime::toIso8601($instant));
    }

    /**
     * Verify the approved API and database timestamp formats.
     *
     * @return void
     */
    public function testTimestampSerialization(): void {
        $instant = new DateTimeImmutable('2026-12-21T15:15:30.007999+03:00');

        self::assertSame('2026-12-21T12:15:30.007Z', UtcDateTime::toIso8601($instant));

        self::assertSame('2026-12-21 12:15:30.007', UtcDateTime::toDatabase($instant));
    }

    /**
     * Verify that the system clock returns the real UTC system time.
     *
     * @return void
     */
    public function testSystemClockReturnsUtcMilliseconds(): void {
        $clock = new SystemClock();

        $timezone = new DateTimeZone('UTC');

        $before = UtcDateTime::normalize(new DateTimeImmutable('now', $timezone));

        $instant = $clock->now();

        $after = UtcDateTime::normalize(new DateTimeImmutable('now', $timezone));

        self::assertInstanceOf(ClockInterface::class, $clock);

        self::assertSame('UTC', $instant->getTimezone()->getName());

        self::assertSame(0, ((int) $instant->format('u')) % 1000);

        self::assertTrue($instant >= $before);
        self::assertTrue($instant <= $after);
    }

    /**
     * Verify that monotonic measurements do not move backward.
     *
     * @return void
     */
    public function testMonotonicClockDoesNotMoveBackward(): void {
        $clock = new MonotonicClock();

        $previous = $clock->nowNanoseconds();

        self::assertIsInt($previous);

        for ($i = 0; $i < 100; $i++) {
            $current = $clock->nowNanoseconds();

            self::assertGreaterThanOrEqual($previous, $current);

            $previous = $current;
        }
    }

    /**
     * Verify that the test clock normalizes its initial instant.
     *
     * @return void
     */
    public function testTestClockNormalizesInitialInstant(): void {
        $clock = new TestClock(new DateTimeImmutable('2026-12-21T14:00:00.123999+02:00'));

        self::assertInstanceOf(ClockInterface::class, $clock);

        self::assertSame('2026-12-21T12:00:00.123Z', UtcDateTime::toIso8601($clock->now()));
    }

    /**
     * Verify the exact millisecond expiration boundary.
     *
     * @return void
     */
    public function testExactExpirationBoundary(): void {
        $clock = new TestClock(new DateTimeImmutable('2026-12-21T12:00:00.000Z'));

        $scheduledEnd = new DateTimeImmutable('2026-12-21T12:00:45.000Z');

        $clock->advanceMilliseconds(44999);

        self::assertSame('2026-12-21T12:00:44.999Z', UtcDateTime::toIso8601($clock->now()));

        self::assertTrue($clock->now() < $scheduledEnd);

        $clock->advanceMilliseconds(1);

        self::assertEquals($scheduledEnd, $clock->now());

        $clock->advanceMilliseconds(1);

        self::assertTrue($clock->now() > $scheduledEnd);
    }

    /**
     * Verify that millisecond advancement handles calendar rollovers.
     *
     * @return void
     */
    public function testAdvanceAcrossYearBoundary(): void {
        $clock = new TestClock(new DateTimeImmutable('2026-12-31T23:59:59.999Z'));

        $clock->advanceMilliseconds(2);

        self::assertSame('2027-01-01T00:00:00.001Z', UtcDateTime::toIso8601($clock->now()));
    }

    /**
     * Verify deterministic backward clock adjustments.
     *
     * @return void
     */
    public function testTestClockCanSimulateBackwardAdjustment(): void {
        $clock = new TestClock(new DateTimeImmutable('2026-12-21T12:00:10.000Z'));

        $previous = $clock->now();

        $clock->setNow(new DateTimeImmutable('2026-12-21T12:00:09.123999Z'));

        self::assertTrue($clock->now() < $previous);

        self::assertSame('2026-12-21T12:00:09.123Z', UtcDateTime::toIso8601($clock->now()));
    }

    /**
     * Verify that advancing by zero preserves the current instant.
     *
     * @return void
     */
    public function testZeroAdvancePreservesInstant(): void {
        $clock = new TestClock(new DateTimeImmutable('2026-12-21T12:00:00.123Z'));

        $previous = $clock->now();

        $clock->advanceMilliseconds(0);

        self::assertEquals($previous, $clock->now());
    }

    /**
     * Verify that negative durations cannot be used to advance time.
     *
     * @return void
     */
    public function testNegativeAdvanceIsRejected(): void {
        $clock = new TestClock(new DateTimeImmutable('2026-12-21T12:00:00.000Z'));

        $this->expectException(InvalidArgumentException::class);

        $this->expectExceptionMessage('CLOCK_ADVANCE_MUST_BE_NON_NEGATIVE');

        $clock->advanceMilliseconds(-1);
    }
}
