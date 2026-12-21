<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Config;

/**
 * Supported ApiVoid execution environments.
 */
enum EnvironmentProfile: string {
    case DEVELOPMENT = 'development';
    case TEST = 'test';
    case BENCHMARK = 'benchmark';
    case PRIVATE = 'private';
    case PRODUCTION = 'production';

    /**
     * Get the initial logging level for this environment.
     *
     * @return string Osumi Framework logging level.
     */
    public function getDefaultLogLevel(): string {
        return match ($this) {
            self::DEVELOPMENT => 'DEBUG',
            self::TEST, self::BENCHMARK => 'ERROR',
            self::PRIVATE, self::PRODUCTION => 'INFO',
        };
    }
}
