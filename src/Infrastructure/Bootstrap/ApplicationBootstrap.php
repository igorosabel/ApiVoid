<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Bootstrap;

use Osumi\OsumiFramework\App\Config\ConfigurationGuard;
use Osumi\OsumiFramework\App\Config\DatabaseConfigurationFile;
use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabasePrivilegeVerifier;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseSession;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructiveOperation;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructivePolicy;
use Osumi\OsumiFramework\CLI\CLI;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OCore;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\ORM\ODBContainer;
use RuntimeException;
use Throwable;

/**
 * Initializes Osumi Framework using the validated ApiVoid configuration.
 */
final class ApplicationBootstrap {
    /**
     * Initialize the framework for HTTP execution.
     *
     * @param string $applicationRoot Canonical application root.
     * @param EnvironmentProfile|null $expectedProfile Expected environment.
     * @return OCore Initialized and verified framework core.
     */
    public static function initializeHttp(
        string $applicationRoot,
        ?EnvironmentProfile $expectedProfile = null,
    ): OCore {
        global $core;

        self::assertNotInitialized();

        $guard = ConfigurationGuard::inspect($applicationRoot, $expectedProfile);

        try {
            $core = new OCore();

            $core->load(false);

            self::assertInitializedCore($core, $guard, $applicationRoot);

            return $core;
        } catch (Throwable $exception) {
            $core = null;

            throw $exception;
        }
    }

    /**
     * Initialize the native Osumi Framework command line interface.
     *
     * The CLI constructor initializes its own global OCore instance.
     * Database access is not enabled by this initialization method.
     *
     * @param string $applicationRoot Canonical application root.
     * @param EnvironmentProfile|null $expectedProfile Expected environment.
     * @return CLI Initialized and verified framework CLI.
     */
    public static function initializeCli(
        string $applicationRoot,
        ?EnvironmentProfile $expectedProfile = null,
    ): CLI {
        global $core;

        self::assertNotInitialized();

        $guard = ConfigurationGuard::inspect($applicationRoot, $expectedProfile);

        try {
            $cli = new CLI();

            self::assertInitializedCore($core, $guard, $applicationRoot);

            return $cli;
        } catch (Throwable $exception) {
            $core = null;

            throw $exception;
        }
    }

    /**
     * Initialize a CLI process with an explicitly authorized
     * database environment and execution role.
     *
     * The framework is initialized without database access first.
     * Validated credentials are then applied to its native OConfig
     * and a native ODBContainer is initialized.
     *
     * @param string $applicationRoot Canonical application root.
     * @param EnvironmentProfile $expectedProfile Required environment.
     * @param DatabaseRole $role Required database execution role.
     * @return CLI Initialized framework CLI with verified database access.
     */
    public static function initializeDatabaseCli(
        string $applicationRoot,
        EnvironmentProfile $expectedProfile,
        DatabaseRole $role,
    ): CLI {
        global $core;

        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('DATABASE_BOOTSTRAP_CLI_REQUIRED');
        }

        self::assertNotInitialized();

        $guard = ConfigurationGuard::inspect($applicationRoot, $expectedProfile);

        $database = DatabaseConfigurationFile::read($guard, $role);

        try {
            $cli = new CLI();

            self::assertInitializedCore($core, $guard, $applicationRoot);

            $database->applyTo($core->config);

            $core->db_container = new ODBContainer();

            try {
                $pdo = ODB::getInstance();
            } catch (Throwable) {
                throw new RuntimeException('DATABASE_BOOTSTRAP_CONNECTION_FAILED');
            }

            DatabaseSession::initialize($pdo, $database);

            $database->assertEffective($core->config);

            try {
                $reused = ODB::getInstance();
            } catch (Throwable) {
                throw new RuntimeException('DATABASE_BOOTSTRAP_CONNECTION_FAILED');
            }

            if ($reused !== $pdo) {
                throw new RuntimeException('DATABASE_BOOTSTRAP_CONNECTION_MISMATCH');
            }

            DatabasePrivilegeVerifier::assertAuthorized($reused, $database);

            return $cli;
        } catch (Throwable $exception) {
            try {
                if ($core instanceof OCore && $core->db_container !== null) {
                    $core->db_container->closeAllConnections();
                    $core->db_container = null;
                }
            } finally {
                $core = null;
            }

            throw $exception;
        }
    }

    /**
     * Initialize a CLI process for an explicitly authorized destructive
     * database testing operation.
     *
     * The destructive operation policy is evaluated before reading
     * environment configuration or database credentials.
     *
     * All ordinary database bootstrap validations remain mandatory.
     * This method does not execute destructive SQL or acquire the
     * exclusive database testing lock.
     *
     * @param string $applicationRoot Canonical application root.
     * @param EnvironmentProfile $expectedProfile Required environment.
     * @param DatabaseRole $role Required database execution role.
     * @param DatabaseDestructiveOperation $operation Requested operation.
     * @return CLI Initialized framework CLI with verified database access.
     */
    public static function initializeDestructiveDatabaseCli(
        string $applicationRoot,
        EnvironmentProfile $expectedProfile,
        DatabaseRole $role,
        DatabaseDestructiveOperation $operation,
    ): CLI {
        DatabaseDestructivePolicy::assertAllowed($expectedProfile, $role, $operation);

        return self::initializeDatabaseCli($applicationRoot, $expectedProfile, $role);
    }

    /**
     * Prevent repeated framework initialization in the same execution.
     *
     * @return void
     */
    private static function assertNotInitialized(): void {
        if (isset($GLOBALS['core'])) {
            throw new RuntimeException('BOOTSTRAP_ALREADY_INITIALIZED');
        }
    }

    /**
     * Verify the initialized framework core and its effective configuration.
     *
     * @param mixed $core Framework core instance.
     * @param ConfigurationGuard $guard Validated configuration snapshot.
     * @param string $applicationRoot Expected application root.
     * @return void
     */
    private static function assertInitializedCore(
        mixed $core,
        ConfigurationGuard $guard,
        string $applicationRoot,
    ): void {
        if (!($core instanceof OCore) || !($core->config instanceof OConfig)) {
            throw new RuntimeException('BOOTSTRAP_CORE_INVALID');
        }

        if ($core->config->getDir('base') !== $applicationRoot . '/') {
            throw new RuntimeException('BOOTSTRAP_APPLICATION_ROOT_MISMATCH');
        }

        $guard->assertEffective($core->config);

        if (date_default_timezone_get() !== 'UTC') {
            throw new RuntimeException('BOOTSTRAP_TIMEZONE_INVALID');
        }

        if ($core->translate === null || $core->cache_container === null) {
            throw new RuntimeException('BOOTSTRAP_FRAMEWORK_DEPENDENCY_INVALID');
        }

        if ($core->db_container !== null || $core->session !== null) {
            throw new RuntimeException('BOOTSTRAP_UNEXPECTED_CAPABILITY');
        }
    }
}
