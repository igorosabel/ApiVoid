<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Logging;

/**
 * Defines explicitly authorized application diagnostic events.
 */
enum DiagnosticEvent: string {
    case CliBootstrapCompleted = 'APIVOID_CLI_BOOTSTRAP_COMPLETED';
    case CliCommandFailed = 'APIVOID_CLI_COMMAND_FAILED';
    case HttpResponseFailed = 'APIVOID_HTTP_RESPONSE_FAILED';

    /**
     * Return the native OLog level assigned to this event.
     *
     * @return string Diagnostic severity.
     */
    public function getLevel(): string {
        return match ($this) {
            self::CliBootstrapCompleted => 'DEBUG',
            self::CliCommandFailed => 'ERROR',
            self::HttpResponseFailed => 'ERROR',
        };
    }

    /**
     * Determine whether a server-generated request ID is permitted.
     *
     * @return bool Whether request correlation is supported.
     */
    public function allowsRequestId(): bool {
        return match ($this) {
            self::HttpResponseFailed => true,
            default => false,
        };
    }
}
