<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Logging;

use ErrorException;
use Osumi\OsumiFramework\App\Infrastructure\Clock\SystemClock;
use Osumi\OsumiFramework\App\Infrastructure\Clock\UtcDateTime;
use Osumi\OsumiFramework\Log\OLog;
use Throwable;

/**
 * Writes explicitly authorized and sanitized application diagnostics
 * using the native Osumi Framework logger.
 */
final class DiagnosticLogger {
    private const REQUEST_ID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    /**
     * Record an authorized application diagnostic event.
     *
     * Request IDs must originate from the server and not directly from
     * request headers or other untrusted client input.
     *
     * Diagnostic failures must not alter the outcome of an application
     * operation.
     *
     * @param DiagnosticEvent $event Authorized event.
     * @param string|null $requestId Optional server-generated request ID.
     * @return bool Whether OLog successfully wrote the event.
     */
    public static function record(DiagnosticEvent $event, ?string $requestId = null): bool {
        if (
            $requestId !== null &&
            (!$event->allowsRequestId() || preg_match(self::REQUEST_ID_PATTERN, $requestId) !== 1)
        ) {
            return false;
        }

        // Do not allow native filesystem warnings to expose diagnostics.
        set_error_handler(static function (int $severity): bool {
            if ((error_reporting() & $severity) === 0) {
                return true;
            }

            throw new ErrorException('APIVOID_DIAGNOSTIC_RUNTIME_ERROR', 0, $severity);
        });

        try {
            $clock = new SystemClock();

            $context = [
                'event' => $event->value,
                'occurred_at' => UtcDateTime::toIso8601($clock->now()),
            ];

            if ($requestId !== null) {
                $context['request_id'] = $requestId;
            }

            $message = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

            $log = new OLog('ApiVoid');

            return match ($event->getLevel()) {
                'DEBUG' => $log->debug($message),
                'INFO' => $log->info($message),
                'ERROR' => $log->error($message),
                default => false,
            };
        } catch (Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }
}
