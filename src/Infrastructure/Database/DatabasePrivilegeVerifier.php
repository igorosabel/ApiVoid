<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Database;

use Osumi\OsumiFramework\App\Config\DatabaseConfiguration;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Inspects the effective grants of an already initialized MariaDB session
 * and applies the strict ApiVoid database privilege policy.
 */
final class DatabasePrivilegeVerifier {
    /**
     * Verify the connected account using independent MariaDB metadata sources.
     *
     * DatabaseSession must have validated the connection and session first.
     * This method neither changes privileges nor initializes a connection.
     *
     * @param PDO $pdo Active and previously validated MariaDB connection.
     * @param DatabaseConfiguration $configuration Authorized database configuration.
     * @return void
     */
    public static function assertAuthorized(PDO $pdo, DatabaseConfiguration $configuration): void {
        $username = $configuration->getUsername();
        $grantee = "'$username'@'localhost'";

        $state = self::readRows(
            $pdo,
            'ADDITIONAL',
            'SELECT
                DATABASE() AS database_name,
                CURRENT_USER() AS effective_user,
                CURRENT_ROLE() AS `current_role`,
                (SELECT COUNT(*) FROM information_schema.TABLE_PRIVILEGES
                    WHERE BINARY GRANTEE = BINARY ?) AS table_privileges,
                (SELECT COUNT(*) FROM information_schema.COLUMN_PRIVILEGES
                    WHERE BINARY GRANTEE = BINARY ?) AS column_privileges,
                (SELECT COUNT(*) FROM information_schema.APPLICABLE_ROLES) AS applicable_roles,
                (SELECT COUNT(*) FROM information_schema.ENABLED_ROLES
                    WHERE ROLE_NAME IS NOT NULL) AS enabled_roles',
            PDO::FETCH_ASSOC,
            [$grantee, $grantee],
        );

        if (count($state) !== 1 || !is_array($state[0])) {
            throw new RuntimeException('DATABASE_PRIVILEGE_METADATA_INVALID');
        }

        $state = $state[0];

        if (
            ($state['database_name'] ?? null) !== $configuration->getDatabaseName() ||
            ($state['effective_user'] ?? null) !== $username . '@localhost'
        ) {
            throw new RuntimeException('DATABASE_PRIVILEGE_TARGET_INVALID');
        }

        if (
            !array_key_exists('current_role', $state) ||
            ($state['current_role'] !== null && !is_string($state['current_role']))
        ) {
            throw new RuntimeException('DATABASE_PRIVILEGE_METADATA_INVALID');
        }

        DatabasePrivilegePolicy::assertNoAdditionalPrivileges(
            self::readCount($state, 'table_privileges'),
            self::readCount($state, 'column_privileges'),
            self::readCount($state, 'applicable_roles'),
            self::readCount($state, 'enabled_roles'),
            $state['current_role'],
        );

        DatabasePrivilegePolicy::assertGlobalPrivileges(
            self::readRows(
                $pdo,
                'GLOBAL',
                'SELECT PRIVILEGE_TYPE, IS_GRANTABLE
                FROM information_schema.USER_PRIVILEGES
                WHERE BINARY GRANTEE = BINARY ?',
                PDO::FETCH_ASSOC,
                [$grantee],
            ),
        );

        DatabasePrivilegePolicy::assertSchemaPrivileges(
            $configuration,
            self::readRows(
                $pdo,
                'SCHEMA',
                'SELECT TABLE_SCHEMA, PRIVILEGE_TYPE, IS_GRANTABLE
                FROM information_schema.SCHEMA_PRIVILEGES
                WHERE BINARY GRANTEE = BINARY ?',
                PDO::FETCH_ASSOC,
                [$grantee],
            ),
        );

        // Native grant statements can contain authentication hashes.
        // Pass them directly to the policy without logging or returning them.
        DatabasePrivilegePolicy::assertDirectGrants(
            $configuration,
            self::readRows($pdo, 'DIRECT_GRANTS', 'SHOW GRANTS', PDO::FETCH_COLUMN),
        );

        DatabasePrivilegePolicy::assertNoPublicGrants(
            self::readRows($pdo, 'PUBLIC_GRANTS', 'SHOW GRANTS FOR PUBLIC', PDO::FETCH_COLUMN),
        );

        DatabasePrivilegePolicy::assertDatabaseVisibility(
            $configuration,
            self::readRows($pdo, 'VISIBILITY', 'SHOW DATABASES', PDO::FETCH_COLUMN),
        );
    }

    /**
     * Read a complete result from a fixed metadata query.
     *
     * Native PDO errors are deliberately not propagated or chained.
     *
     * @param PDO $pdo Active MariaDB connection.
     * @param string $inspection Fixed inspection identifier.
     * @param string $sql Fixed metadata statement.
     * @param int $fetchMode PDO fetch mode.
     * @param array<int, string> $parameters Bound account identifiers.
     * @return array Metadata rows.
     */
    private static function readRows(
        PDO $pdo,
        string $inspection,
        string $sql,
        int $fetchMode,
        array $parameters = [],
    ): array {
        $phase = $parameters === [] ? 'QUERY' : 'PREPARE';

        try {
            if ($parameters === []) {
                $statement = $pdo->query($sql);
            } else {
                $statement = $pdo->prepare($sql);
            }

            if ($statement === false) {
                throw new RuntimeException('DATABASE_PRIVILEGE_INSPECTION_FAILED');
            }

            try {
                if ($parameters !== []) {
                    $phase = 'EXECUTE';

                    if (!$statement->execute($parameters)) {
                        throw new RuntimeException('DATABASE_PRIVILEGE_INSPECTION_FAILED');
                    }
                }

                $phase = 'FETCH';

                $rows = $statement->fetchAll($fetchMode);
            } finally {
                try {
                    if (!$statement->closeCursor()) {
                        throw new RuntimeException('DATABASE_PRIVILEGE_INSPECTION_FAILED');
                    }
                } catch (Throwable $exception) {
                    $phase = 'CLOSE_CURSOR';

                    throw $exception;
                }
            }

            return $rows;
        } catch (PDOException $exception) {
            $errorInfo = $exception->errorInfo ?? [];
            $sqlState = $errorInfo[0] ?? $exception->getCode();
            $driverCode = $errorInfo[1] ?? null;

            if (!is_string($sqlState) || preg_match('/\A[A-Z0-9]{5}\z/', $sqlState) !== 1) {
                $sqlState = 'UNKNOWN';
            }

            if (
                (!is_int($driverCode) && !is_string($driverCode)) ||
                preg_match('/\A[0-9]{1,10}\z/', (string) $driverCode) !== 1
            ) {
                $driverCode = 'UNKNOWN';
            }

            // Do not preserve the original exception, its message or errorInfo text.
            throw new RuntimeException(
                'DATABASE_PRIVILEGE_INSPECTION_FAILED_' .
                    $inspection .
                    '_' .
                    $phase .
                    '_' .
                    $sqlState .
                    '_' .
                    $driverCode,
            );
        } catch (RuntimeException) {
            throw new RuntimeException(
                'DATABASE_PRIVILEGE_INSPECTION_FAILED_' . $inspection . '_' . $phase,
            );
        }
    }

    /**
     * Read a nonnegative integer count without silently coercing invalid data.
     *
     * @param array $state Metadata record.
     * @param string $field Required count field.
     * @return int Verified count.
     */
    private static function readCount(array $state, string $field): int {
        $value = $state[$field] ?? null;

        if (is_int($value) && $value >= 0) {
            return $value;
        }

        if (is_string($value) && (string) (int) $value === $value && (int) $value >= 0) {
            return (int) $value;
        }

        throw new RuntimeException('DATABASE_PRIVILEGE_METADATA_INVALID');
    }
}
