<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Database;

use Osumi\OsumiFramework\App\Config\DatabaseConfiguration;
use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use RuntimeException;
use SensitiveParameter;

/**
 * Defines the exact database privilege policy for authorized
 * ApiVoid database environments and execution roles.
 *
 * The policy does not access MariaDB directly.
 */
final class DatabasePrivilegePolicy {
    /**
     * Get the exact authorized schema privileges.
     *
     * @param DatabaseConfiguration $configuration Authorized database configuration.
     * @return array<int, string> Ordered authorized privilege names.
     */
    public static function getExpectedSchemaPrivileges(
        DatabaseConfiguration $configuration,
    ): array {
        $profile = $configuration->getProfile();
        $role = $configuration->getRole();

        $privileges = match ($profile) {
            EnvironmentProfile::DEVELOPMENT => match ($role) {
                DatabaseRole::APPLICATION => ['SELECT', 'INSERT', 'UPDATE'],
                DatabaseRole::MIGRATION => [
                    'SELECT',
                    'INSERT',
                    'UPDATE',
                    'DELETE',
                    'CREATE',
                    'ALTER',
                    'INDEX',
                ],
            },
            EnvironmentProfile::TEST => match ($role) {
                DatabaseRole::APPLICATION => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
                DatabaseRole::MIGRATION => [
                    'SELECT',
                    'INSERT',
                    'UPDATE',
                    'DELETE',
                    'CREATE',
                    'ALTER',
                    'DROP',
                    'INDEX',
                ],
            },
            default => throw new RuntimeException('DATABASE_PRIVILEGE_PROFILE_NOT_ENABLED'),
        };

        sort($privileges, SORT_STRING);

        return $privileges;
    }

    /**
     * Get the literal escaped schema grant scope.
     *
     * @param DatabaseConfiguration $configuration Authorized database configuration.
     * @return string Escaped MariaDB schema scope.
     */
    public static function getExpectedSchemaScope(DatabaseConfiguration $configuration): string {
        return str_replace(
            ['\\', '_', '%'],
            ['\\\\', '\\_', '\\%'],
            $configuration->getDatabaseName(),
        );
    }

    /**
     * Verify the global privileges reported by information_schema.
     *
     * Only a non-grantable USAGE privilege is permitted.
     *
     * @param array $privileges Global privilege records.
     * @return void
     */
    public static function assertGlobalPrivileges(array $privileges): void {
        if (count($privileges) !== 1) {
            throw new RuntimeException('DATABASE_GLOBAL_PRIVILEGES_INVALID');
        }

        $privilege = reset($privileges);

        if (
            !is_array($privilege) ||
            count($privilege) !== 2 ||
            ($privilege['PRIVILEGE_TYPE'] ?? null) !== 'USAGE' ||
            ($privilege['IS_GRANTABLE'] ?? null) !== 'NO'
        ) {
            throw new RuntimeException('DATABASE_GLOBAL_PRIVILEGES_INVALID');
        }
    }

    /**
     * Verify the exact schema privileges reported by information_schema.
     *
     * @param DatabaseConfiguration $configuration Authorized database configuration.
     * @param array $privileges Schema privilege records.
     * @return void
     */
    public static function assertSchemaPrivileges(
        DatabaseConfiguration $configuration,
        array $privileges,
    ): void {
        $expectedScope = self::getExpectedSchemaScope($configuration);

        $actual = [];

        foreach ($privileges as $privilege) {
            if (
                !is_array($privilege) ||
                count($privilege) !== 3 ||
                ($privilege['TABLE_SCHEMA'] ?? null) !== $expectedScope ||
                ($privilege['IS_GRANTABLE'] ?? null) !== 'NO' ||
                !is_string($privilege['PRIVILEGE_TYPE'] ?? null)
            ) {
                throw new RuntimeException('DATABASE_SCHEMA_PRIVILEGES_INVALID');
            }

            $actual[] = $privilege['PRIVILEGE_TYPE'];
        }

        sort($actual, SORT_STRING);

        if ($actual !== self::getExpectedSchemaPrivileges($configuration)) {
            throw new RuntimeException('DATABASE_SCHEMA_PRIVILEGES_INVALID');
        }
    }

    /**
     * Verify that no additional table, column or role privileges exist.
     *
     * @param int $tablePrivileges Number of table-level privileges.
     * @param int $columnPrivileges Number of column-level privileges.
     * @param int $applicableRoles Number of applicable roles.
     * @param int $enabledRoles Number of enabled roles.
     * @param string|null $currentRole Current database role.
     * @return void
     */
    public static function assertNoAdditionalPrivileges(
        int $tablePrivileges,
        int $columnPrivileges,
        int $applicableRoles,
        int $enabledRoles,
        ?string $currentRole,
    ): void {
        if (
            $tablePrivileges !== 0 ||
            $columnPrivileges !== 0 ||
            $applicableRoles !== 0 ||
            $enabledRoles !== 0 ||
            $currentRole !== null
        ) {
            throw new RuntimeException('DATABASE_ADDITIONAL_PRIVILEGES_INVALID');
        }
    }

    /**
     * Verify the direct native MariaDB grant statements.
     *
     * Only one global USAGE statement and one exact schema
     * privilege statement are permitted.
     *
     * Grant statements may contain authentication information.
     * Their original values must never be exposed in diagnostics.
     *
     * @param DatabaseConfiguration $configuration Authorized database configuration.
     * @param array $grants Native MariaDB grant statements.
     * @return void
     */
    public static function assertDirectGrants(
        DatabaseConfiguration $configuration,
        #[SensitiveParameter] array $grants,
    ): void {
        if (count($grants) !== 2) {
            throw new RuntimeException('DATABASE_DIRECT_GRANTS_INVALID');
        }

        $username = $configuration->getUsername();

        $scope = self::getExpectedSchemaScope($configuration);

        $account = "`$username`@`localhost`";

        $usagePrefix = 'GRANT USAGE ON *.* TO ' . $account;

        $schemaSuffix = ' ON `' . $scope . '`.* TO ' . $account;

        $usageFound = false;
        $schemaFound = false;

        foreach ($grants as $grant) {
            if (!is_string($grant)) {
                throw new RuntimeException('DATABASE_DIRECT_GRANTS_INVALID');
            }

            if (str_starts_with($grant, $usagePrefix)) {
                if ($usageFound) {
                    throw new RuntimeException('DATABASE_DIRECT_GRANTS_INVALID');
                }

                $suffix = substr($grant, strlen($usagePrefix));

                self::assertAuthenticationClause($suffix);

                $usageFound = true;

                continue;
            }

            if (str_starts_with($grant, 'GRANT ') && str_ends_with($grant, $schemaSuffix)) {
                if ($schemaFound) {
                    throw new RuntimeException('DATABASE_DIRECT_GRANTS_INVALID');
                }

                $privilegeList = substr($grant, strlen('GRANT '), -strlen($schemaSuffix));

                $privileges = explode(', ', $privilegeList);

                sort($privileges, SORT_STRING);

                if ($privileges !== self::getExpectedSchemaPrivileges($configuration)) {
                    throw new RuntimeException('DATABASE_DIRECT_GRANTS_INVALID');
                }

                $schemaFound = true;

                continue;
            }

            throw new RuntimeException('DATABASE_DIRECT_GRANTS_INVALID');
        }

        if (!$usageFound || !$schemaFound) {
            throw new RuntimeException('DATABASE_DIRECT_GRANTS_INVALID');
        }
    }

    /**
     * Verify the permitted authentication clause of a global USAGE grant.
     *
     * Authentication data is never included in an exception.
     *
     * @param string $suffix Native grant authentication clause.
     * @return void
     */
    private static function assertAuthenticationClause(#[SensitiveParameter] string $suffix): void {
        if ($suffix === '') {
            return;
        }

        $patterns = [
            "~\\A IDENTIFIED BY PASSWORD '\\*[0-9A-Fa-f]{40}'\\z~",
            "~\\A IDENTIFIED VIA mysql_native_password USING '\\*[0-9A-Fa-f]{40}'\\z~",
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $suffix) === 1) {
                return;
            }
        }

        throw new RuntimeException('DATABASE_DIRECT_GRANTS_INVALID');
    }

    /**
     * Verify that no privileges have been granted to PUBLIC.
     *
     * @param array $grants Native PUBLIC grant statements.
     * @return void
     */
    public static function assertNoPublicGrants(#[SensitiveParameter] array $grants): void {
        if ($grants !== []) {
            throw new RuntimeException('DATABASE_PUBLIC_GRANTS_INVALID');
        }
    }

    /**
     * Verify that no unexpected databases are visible.
     *
     * @param DatabaseConfiguration $configuration Authorized database configuration.
     * @param array $databases Visible database names.
     * @return void
     */
    public static function assertDatabaseVisibility(
        DatabaseConfiguration $configuration,
        array $databases,
    ): void {
        $database = $configuration->getDatabaseName();

        $allowed = [$database, 'information_schema'];

        if (!in_array($database, $databases, true)) {
            throw new RuntimeException('DATABASE_VISIBILITY_INVALID');
        }

        foreach ($databases as $visible) {
            if (!in_array($visible, $allowed, true)) {
                throw new RuntimeException('DATABASE_VISIBILITY_INVALID');
            }
        }
    }
}
