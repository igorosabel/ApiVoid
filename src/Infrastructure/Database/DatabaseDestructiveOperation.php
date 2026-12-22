<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Database;

use Osumi\OsumiFramework\App\Config\DatabaseRole;

/**
 * Supported destructive database testing operations.
 *
 * Each operation requires a specific database execution role.
 * These operations do not represent ordinary application access
 * or ordinary schema migrations.
 */
enum DatabaseDestructiveOperation: string {
    case FIXTURE_CLEANUP = 'fixture-cleanup';
    case SCHEMA_TEST = 'schema-test';

    /**
     * Get the database execution role required by this operation.
     *
     * @return DatabaseRole Required database execution role.
     */
    public function getRequiredRole(): DatabaseRole {
        return match ($this) {
            self::FIXTURE_CLEANUP => DatabaseRole::APPLICATION,
            self::SCHEMA_TEST => DatabaseRole::MIGRATION,
        };
    }
}
