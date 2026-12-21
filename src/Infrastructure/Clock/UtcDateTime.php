<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Clock;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Normalizes and serializes authoritative UTC timestamps.
 */
final class UtcDateTime {
    public const API_FORMAT = 'Y-m-d\TH:i:s.v\Z';
    public const DATABASE_FORMAT = 'Y-m-d H:i:s.v';

    /**
     * Convert an instant to UTC and truncate it to millisecond precision.
     *
     * @param DateTimeImmutable $instant Original instant.
     * @return DateTimeImmutable Normalized UTC instant.
     */
    public static function normalize(DateTimeImmutable $instant): DateTimeImmutable {
        $utc = $instant->setTimezone(new DateTimeZone('UTC'));

        $microseconds = (int) $utc->format('u');
        $milliseconds = intdiv($microseconds, 1000);

        return $utc->setTime(
            (int) $utc->format('H'),
            (int) $utc->format('i'),
            (int) $utc->format('s'),
            $milliseconds * 1000,
        );
    }

    /**
     * Serialize an instant using the REST and WebSocket timestamp format.
     *
     * @param DateTimeImmutable $instant Original instant.
     * @return string ISO 8601 UTC timestamp with three fractional digits.
     */
    public static function toIso8601(DateTimeImmutable $instant): string {
        return self::normalize($instant)->format(self::API_FORMAT);
    }

    /**
     * Serialize an instant for a MariaDB DATETIME(3) column.
     *
     * @param DateTimeImmutable $instant Original instant.
     * @return string UTC database timestamp with millisecond precision.
     */
    public static function toDatabase(DateTimeImmutable $instant): string {
        return self::normalize($instant)->format(self::DATABASE_FORMAT);
    }
}
