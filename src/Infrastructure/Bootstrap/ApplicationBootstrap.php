<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Bootstrap;

use Osumi\OsumiFramework\App\Config\ConfigurationGuard;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\CLI\CLI;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OCore;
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
