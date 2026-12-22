<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Infrastructure\Bootstrap\ApplicationBootstrap;
use Osumi\OsumiFramework\App\Infrastructure\Clock\SystemClock;
use Osumi\OsumiFramework\App\Infrastructure\Clock\UtcDateTime;
use Osumi\OsumiFramework\App\Infrastructure\Logging\DiagnosticEvent;
use Osumi\OsumiFramework\App\Infrastructure\Logging\DiagnosticLogger;

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

error_reporting(E_ALL);

umask(0077);

http_response_code(503);

$initialBufferLevel = ob_get_level();
$bootstrapFailed = false;

ob_start();

set_error_handler(static function (int $severity): bool {
    if ((error_reporting() & $severity) === 0) {
        return true;
    }

    throw new ErrorException('APIVOID_HTTP_RUNTIME_ERROR', 0, $severity);
});

try {
    require_once dirname(__DIR__) . '/vendor/autoload.php';

    $applicationRoot = realpath(dirname(__DIR__));

    if ($applicationRoot === false) {
        throw new RuntimeException('BOOTSTRAP_APPLICATION_ROOT_INVALID');
    }

    ApplicationBootstrap::initializeHttp($applicationRoot);
} catch (Throwable) {
    $bootstrapFailed = true;
} finally {
    restore_error_handler();

    while (ob_get_level() > $initialBufferLevel) {
        ob_end_clean();
    }
}

header_remove();

http_response_code(503);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');

try {
    // Generate a server-side UUID v4 without trusting client headers.
    $randomBytes = random_bytes(16);

    $randomBytes[6] = chr((ord($randomBytes[6]) & 0x0f) | 0x40);
    $randomBytes[8] = chr((ord($randomBytes[8]) & 0x3f) | 0x80);

    $hex = bin2hex($randomBytes);

    $requestId = sprintf(
        '%s-%s-%s-%s-%s',
        substr($hex, 0, 8),
        substr($hex, 8, 4),
        substr($hex, 12, 4),
        substr($hex, 16, 4),
        substr($hex, 20, 12),
    );

    if ($bootstrapFailed) {
        // Emergency response must not depend on Composer autoloading.
        $serverTime = new DateTimeImmutable('now', new DateTimeZone('UTC'))->format(
            'Y-m-d\TH:i:s.v\Z',
        );
    } else {
        $clock = new SystemClock();

        $serverTime = UtcDateTime::toIso8601($clock->now());
    }

    $body = json_encode(
        [
            'error' => [
                'code' => 'SERVICE_UNAVAILABLE',
                'message' => 'Service unavailable.',
                'details' => new stdClass(),
            ],
            'meta' => [
                'requestId' => $requestId,
                'serverTime' => $serverTime,
            ],
        ],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
    );

    header('X-Request-ID: ' . $requestId);

    if ($bootstrapFailed) {
        error_log('APIVOID_HTTP_BOOTSTRAP_FAILED request_id=' . $requestId);
    }

    // HEAD responses must not contain a message body.
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
        echo $body;
    }
} catch (Throwable) {
    $logged = false;

    if (!$bootstrapFailed) {
        try {
            $logged = DiagnosticLogger::record(
                DiagnosticEvent::HttpResponseFailed,
                $requestId ?? null,
            );
        } catch (Throwable) {
            // Emergency diagnostics must remain independent of OLog.
        }
    }

    if (!$logged) {
        @error_log('APIVOID_HTTP_RESPONSE_FAILED');
    }
}
