<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Database;

use Osumi\OsumiFramework\App\Config\ConfigurationGuard;
use Osumi\OsumiFramework\App\Config\DatabaseConfiguration;
use Osumi\OsumiFramework\App\Config\DatabaseConfigurationFile;
use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Bootstrap\ApplicationBootstrap;
use Osumi\OsumiFramework\Core\OCore;
use Osumi\OsumiFramework\ORM\ODB;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

/**
 * Provides an authorized and exclusive execution context for
 * destructive database testing operations.
 *
 * Each execution must take place in a dedicated CLI process.
 * Database connections must not escape the protected callback.
 */
final class DatabaseTestExecution {
    /**
     * Create an execution context bound to an authorized operation
     * and an acquired MariaDB test schema lock.
     *
     * @param DatabaseDestructiveOperation $operation Authorized operation.
     * @param DatabaseConfiguration|null $configuration Validated configuration.
     * @param OCore|null $core Original framework core.
     * @param PDO|null $pdo Original database connection.
     * @param DatabaseTestLock|null $lock Acquired exclusive lock.
     */
    private function __construct(
        private readonly DatabaseDestructiveOperation $operation,
        private ?DatabaseConfiguration $configuration,
        private ?OCore $core,
        private ?PDO $pdo,
        private ?DatabaseTestLock $lock,
    ) {}

    /**
     * Prevent cloning an authorized execution context.
     *
     * @return void
     */
    private function __clone(): void {}

    /**
     * Prevent serialization of an execution context.
     *
     * @return array
     */
    public function __serialize(): array {
        throw new RuntimeException('DATABASE_TEST_EXECUTION_SERIALIZATION_FORBIDDEN');
    }

    /**
     * Prevent restoration of a serialized execution context.
     *
     * @param array $data Serialized object data.
     * @return void
     */
    public function __unserialize(array $data): void {
        throw new RuntimeException('DATABASE_TEST_EXECUTION_SERIALIZATION_FORBIDDEN');
    }

    /**
     * Execute a callback within an authorized and exclusively locked
     * database testing context.
     *
     * The callback is not invoked until all database authorization
     * and lock ownership checks have passed.
     *
     * @param string $applicationRoot Canonical application root.
     * @param EnvironmentProfile $profile Explicit environment profile.
     * @param DatabaseRole $role Explicit database execution role.
     * @param DatabaseDestructiveOperation $operation Requested operation.
     * @param callable(self): void $callback Protected execution callback.
     * @return void
     */
    public static function run(
        string $applicationRoot,
        EnvironmentProfile $profile,
        DatabaseRole $role,
        DatabaseDestructiveOperation $operation,
        callable $callback,
    ): void {
        global $core;

        ApplicationBootstrap::initializeDestructiveDatabaseCli(
            $applicationRoot,
            $profile,
            $role,
            $operation,
        );

        $initializedCore = $core;

        $container = $initializedCore->db_container;

        $pdo = null;
        $lock = null;
        $execution = null;

        try {
            $pdo = self::getNativeConnection();

            $lock = DatabaseTestLock::tryAcquire($pdo);

            if ($lock === null) {
                throw new RuntimeException('DATABASE_TEST_EXECUTION_LOCK_BUSY');
            }

            // Revalidate the private database configuration
            // while holding the exclusive test schema lock.
            $guard = ConfigurationGuard::inspect($applicationRoot, $profile);

            $configuration = DatabaseConfigurationFile::read($guard, $role);

            $execution = new self($operation, $configuration, $initializedCore, $pdo, $lock);

            // Verify all effective connection properties under the lock.
            $execution->getConnection($operation);

            $callback($execution);

            // A successful callback must leave the original
            // authorization and session intact.
            $execution->getConnection($operation);
        } finally {
            try {
                if ($lock !== null) {
                    self::finishLockedExecution($pdo, $lock);
                }
            } finally {
                $execution?->invalidate();

                try {
                    $container->closeAllConnections();
                } finally {
                    $initializedCore->db_container = null;

                    // Keep the initialized core without database access.
                    // A second bootstrap in this process remains forbidden.
                    $core = $initializedCore;

                    $execution = null;
                    $lock = null;
                    $pdo = null;
                }
            }
        }
    }

    /**
     * Get the original database connection for the authorized operation.
     *
     * Authorization, effective configuration, session properties,
     * privileges and exclusive lock ownership are checked again.
     *
     * @param DatabaseDestructiveOperation $operation Required operation.
     * @return PDO Verified and exclusively locked database connection.
     */
    public function getConnection(DatabaseDestructiveOperation $operation): PDO {
        global $core;

        if (
            $this->configuration === null ||
            $this->core === null ||
            $this->pdo === null ||
            $this->lock === null
        ) {
            throw new RuntimeException('DATABASE_TEST_EXECUTION_INACTIVE');
        }

        if ($operation !== $this->operation) {
            throw new RuntimeException('DATABASE_TEST_EXECUTION_OPERATION_MISMATCH');
        }

        if ($core !== $this->core || $core->db_container === null) {
            throw new RuntimeException('DATABASE_TEST_EXECUTION_CORE_INVALID');
        }

        DatabaseDestructivePolicy::assertAllowed(
            $this->configuration->getProfile(),
            $this->configuration->getRole(),
            $operation,
        );

        $this->configuration->assertEffective($core->config);

        $pdo = self::getNativeConnection();

        $this->lock->assertHeld($pdo);

        DatabaseSession::assertEffective($pdo, $this->configuration);

        DatabasePrivilegeVerifier::assertAuthorized($pdo, $this->configuration);

        $this->lock->assertHeld($pdo);

        return $pdo;
    }

    /**
     * Obtain the native framework database connection.
     *
     * Framework connection exceptions are not exposed or chained.
     *
     * @return PDO Native framework database connection.
     */
    private static function getNativeConnection(): PDO {
        try {
            return ODB::getInstance();
        } catch (Throwable) {
            throw new RuntimeException('DATABASE_TEST_EXECUTION_CONNECTION_FAILED');
        }
    }

    /**
     * Finalize the protected execution before releasing its lock.
     *
     * An unexpected active transaction is rolled back but still
     * causes the execution to fail.
     *
     * @param PDO $pdo Original database connection.
     * @param DatabaseTestLock $lock Acquired exclusive lock.
     * @return void
     */
    private static function finishLockedExecution(PDO $pdo, DatabaseTestLock $lock): void {
        $lock->assertHeld($pdo);

        try {
            $transactionActive = $pdo->inTransaction();

            if ($transactionActive && !$pdo->rollBack()) {
                throw new RuntimeException('DATABASE_TEST_EXECUTION_ROLLBACK_FAILED');
            }
        } catch (PDOException) {
            throw new RuntimeException('DATABASE_TEST_EXECUTION_ROLLBACK_FAILED');
        }

        $lock->release();

        if ($transactionActive) {
            throw new RuntimeException('DATABASE_TEST_EXECUTION_TRANSACTION_ACTIVE');
        }
    }

    /**
     * Invalidate the execution context and discard its references.
     *
     * @return void
     */
    private function invalidate(): void {
        $this->configuration = null;
        $this->core = null;
        $this->pdo = null;
        $this->lock = null;
    }

    /**
     * Return non-sensitive execution context information.
     *
     * @return array Safe debugging information.
     */
    public function __debugInfo(): array {
        return [
            'operation' => $this->operation->value,
            'active' => $this->lock !== null,
        ];
    }
}
