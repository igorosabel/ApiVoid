<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Database;

use Osumi\OsumiFramework\App\Config\DatabaseConfiguration;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Initializes and verifies an authorized MariaDB session.
 *
 * The connection must belong to the expected database identity
 * before any session configuration is applied.
 */
final class DatabaseSession {
    private const CHARSET = 'utf8mb4';

    private const COLLATION = 'utf8mb4_uca1400_ai_ci';

    private const TIMEZONE = '+00:00';

    private const ISOLATION = 'READ-COMMITTED';

    /**
     * Initialize a newly established MariaDB session.
     *
     * @param PDO $pdo Active database connection.
     * @param DatabaseConfiguration $configuration Authorized database configuration.
     * @return void
     */
    public static function initialize(PDO $pdo, DatabaseConfiguration $configuration): void {
        try {
            self::assertConnectionAttributes($pdo);

            if ($pdo->inTransaction()) {
                throw new RuntimeException('DATABASE_SESSION_TRANSACTION_ACTIVE');
            }

            // Verify the effective database and identity before
            // changing any session configuration.
            self::assertTarget(self::readTarget($pdo), $configuration);

            $pdo->exec('SET NAMES ' . self::CHARSET . ' COLLATE ' . self::COLLATION);

            $pdo->exec("SET SESSION time_zone = '" . self::TIMEZONE . "'");

            $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');

            self::assertEffective($pdo, $configuration);
        } catch (PDOException) {
            throw new RuntimeException('DATABASE_SESSION_INITIALIZATION_FAILED');
        }
    }

    /**
     * Verify the effective database session configuration.
     *
     * @param PDO $pdo Active database connection.
     * @param DatabaseConfiguration $configuration Authorized database configuration.
     * @return void
     */
    public static function assertEffective(PDO $pdo, DatabaseConfiguration $configuration): void {
        try {
            self::assertConnectionAttributes($pdo);

            self::assertTarget(self::readTarget($pdo), $configuration);

            $statement = $pdo->query(
                'SELECT
                    @@session.character_set_client AS client_charset,
                    @@session.character_set_connection AS connection_charset,
                    @@session.character_set_results AS results_charset,
                    @@session.character_set_database AS database_charset,
                    @@session.collation_connection AS connection_collation,
                    @@session.collation_database AS database_collation,
                    @@session.time_zone AS session_timezone,
                    @@session.transaction_isolation AS session_isolation,
                    @@session.foreign_key_checks AS foreign_key_checks,
                    @@session.check_constraint_checks AS constraint_checks,
                    @@session.innodb_strict_mode AS innodb_strict_mode,
                    @@session.autocommit AS autocommit,
                    @@session.sql_mode AS sql_mode',
            );

            $state = $statement->fetch(PDO::FETCH_ASSOC);

            $statement->closeCursor();

            if (!is_array($state)) {
                throw new RuntimeException('DATABASE_SESSION_STATE_UNAVAILABLE');
            }

            foreach (
                ['client_charset', 'connection_charset', 'results_charset', 'database_charset']
                as $field
            ) {
                if ($state[$field] !== self::CHARSET) {
                    throw new RuntimeException('DATABASE_SESSION_CHARSET_INVALID');
                }
            }

            foreach (['connection_collation', 'database_collation'] as $field) {
                if ($state[$field] !== self::COLLATION) {
                    throw new RuntimeException('DATABASE_SESSION_COLLATION_INVALID');
                }
            }

            if ($state['session_timezone'] !== self::TIMEZONE) {
                throw new RuntimeException('DATABASE_SESSION_TIMEZONE_INVALID');
            }

            if ($state['session_isolation'] !== self::ISOLATION) {
                throw new RuntimeException('DATABASE_SESSION_ISOLATION_INVALID');
            }

            foreach (
                ['foreign_key_checks', 'constraint_checks', 'innodb_strict_mode', 'autocommit']
                as $field
            ) {
                if ((int) $state[$field] !== 1) {
                    throw new RuntimeException('DATABASE_SESSION_INTEGRITY_INVALID');
                }
            }

            $sqlModes = explode(',', $state['sql_mode']);

            if (
                (!in_array('STRICT_TRANS_TABLES', $sqlModes, true) &&
                    !in_array('STRICT_ALL_TABLES', $sqlModes, true)) ||
                !in_array('NO_ENGINE_SUBSTITUTION', $sqlModes, true) ||
                !in_array('ERROR_FOR_DIVISION_BY_ZERO', $sqlModes, true)
            ) {
                throw new RuntimeException('DATABASE_SESSION_SQL_MODE_INVALID');
            }
        } catch (PDOException) {
            throw new RuntimeException('DATABASE_SESSION_VALIDATION_FAILED');
        }
    }

    /**
     * Verify the PDO connection attributes required by ApiVoid.
     *
     * @param PDO $pdo Active database connection.
     * @return void
     */
    private static function assertConnectionAttributes(PDO $pdo): void {
        if (
            $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql' ||
            (int) $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION ||
            (bool) $pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES) ||
            (bool) $pdo->getAttribute(PDO::ATTR_STRINGIFY_FETCHES) ||
            (bool) $pdo->getAttribute(PDO::ATTR_PERSISTENT)
        ) {
            throw new RuntimeException('DATABASE_CONNECTION_ATTRIBUTES_INVALID');
        }

        $connectionStatus = (string) $pdo->getAttribute(PDO::ATTR_CONNECTION_STATUS);

        if (stripos($connectionStatus, 'unix socket') === false) {
            throw new RuntimeException('DATABASE_CONNECTION_TRANSPORT_INVALID');
        }
    }

    /**
     * Read the effective database connection identity.
     *
     * @param PDO $pdo Active database connection.
     * @return array Effective database identity.
     */
    private static function readTarget(PDO $pdo): array {
        $statement = $pdo->query(
            'SELECT
                VERSION() AS server_version,
                DATABASE() AS database_name,
                USER() AS authenticated_user,
                CURRENT_USER() AS effective_user',
        );

        $target = $statement->fetch(PDO::FETCH_ASSOC);

        $statement->closeCursor();

        if (!is_array($target)) {
            throw new RuntimeException('DATABASE_CONNECTION_TARGET_UNAVAILABLE');
        }

        return $target;
    }

    /**
     * Verify that the effective connection belongs to the authorized
     * MariaDB database and account.
     *
     * @param array $target Effective database identity.
     * @param DatabaseConfiguration $configuration Authorized database configuration.
     * @return void
     */
    private static function assertTarget(
        array $target,
        DatabaseConfiguration $configuration,
    ): void {
        $expectedUser = $configuration->getUsername() . '@localhost';

        if (
            !str_contains(strtolower($target['server_version']), 'mariadb') ||
            $target['database_name'] !== $configuration->getDatabaseName() ||
            $target['authenticated_user'] !== $expectedUser ||
            $target['effective_user'] !== $expectedUser
        ) {
            throw new RuntimeException('DATABASE_CONNECTION_TARGET_INVALID');
        }
    }
}
