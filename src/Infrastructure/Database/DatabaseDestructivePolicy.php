<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Database;

use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use RuntimeException;

/**
 * Defines which destructive database testing operations may be
 * requested for an environment profile and database execution role.
 *
 * This policy does not access configuration files or MariaDB.
 * Passing this policy is a necessary condition, but does not
 * constitute complete destructive database authorization.
 */
final class DatabaseDestructivePolicy {
    /**
     * Verify that a destructive database testing operation is permitted
     * for the explicitly requested environment and execution role.
     *
     * @param EnvironmentProfile $profile Requested environment.
     * @param DatabaseRole $role Requested database execution role.
     * @param DatabaseDestructiveOperation $operation Requested operation.
     * @return void
     */
    public static function assertAllowed(
        EnvironmentProfile $profile,
        DatabaseRole $role,
        DatabaseDestructiveOperation $operation,
    ): void {
        if ($profile === EnvironmentProfile::BENCHMARK) {
            throw new RuntimeException('DATABASE_DESTRUCTIVE_PROFILE_NOT_ENABLED');
        }

        if ($profile !== EnvironmentProfile::TEST) {
            throw new RuntimeException('DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN');
        }

        if ($role !== $operation->getRequiredRole()) {
            throw new RuntimeException('DATABASE_DESTRUCTIVE_ROLE_INVALID');
        }
    }
}
