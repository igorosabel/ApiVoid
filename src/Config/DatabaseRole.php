<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Config;

/**
 * Supported database execution identities.
 */
enum DatabaseRole: string {
    case APPLICATION = 'application';
    case MIGRATION = 'migration';

    /**
     * Get the suffix of the associated database user.
     *
     * @return string Database username suffix.
     */
    public function getUserSuffix(): string {
        return match ($this) {
            self::APPLICATION => 'app',
            self::MIGRATION => 'migrate',
        };
    }

    /**
     * Get the associated private configuration filename.
     *
     * @return string Database configuration filename.
     */
    public function getConfigurationFilename(): string {
        return 'Database_' . $this->value . '.json';
    }
}
