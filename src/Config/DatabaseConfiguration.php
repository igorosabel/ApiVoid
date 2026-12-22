<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Config;

use Osumi\OsumiFramework\Core\OConfig;
use RuntimeException;
use SensitiveParameter;

/**
 * Represents a validated database configuration for an explicit
 * environment profile and database execution role.
 */
final readonly class DatabaseConfiguration {
    private const CONFIGURATION_VERSION = 1;

    private const DRIVER = 'mysql';

    private const HOST = 'localhost';

    private const CHARSET = 'utf8mb4';

    private const COLLATION = 'utf8mb4_uca1400_ai_ci';

    /**
     * Create a validated database configuration.
     *
     * @param EnvironmentProfile $profile Authorized environment.
     * @param DatabaseRole $role Authorized database identity.
     * @param array<string, string> $database Database configuration.
     */
    private function __construct(
        private EnvironmentProfile $profile,
        private DatabaseRole $role,
        #[SensitiveParameter] private array $database,
    ) {}

    /**
     * Validate a database configuration against the authorized
     * environment and execution role.
     *
     * @param EnvironmentProfile $profile Expected environment.
     * @param DatabaseRole $role Expected database role.
     * @param array $configuration Private configuration values.
     * @return self Validated database configuration.
     */
    public static function fromArray(
        EnvironmentProfile $profile,
        DatabaseRole $role,
        #[SensitiveParameter] array $configuration,
    ): self {
        $databaseName = self::getAuthorizedDatabaseName($profile);

        if (
            count($configuration) !== 4 ||
            ($configuration['configuration_version'] ?? null) !== self::CONFIGURATION_VERSION ||
            ($configuration['configuration_profile'] ?? null) !== $profile->value ||
            ($configuration['database_role'] ?? null) !== $role->value
        ) {
            throw new RuntimeException('DATABASE_CONFIGURATION_IDENTITY_INVALID');
        }

        $database = $configuration['db'] ?? null;

        if (!is_array($database) || array_is_list($database) || count($database) !== 7) {
            throw new RuntimeException('DATABASE_CONFIGURATION_INVALID');
        }

        $expected = [
            'driver' => self::DRIVER,
            'host' => self::HOST,
            'user' => $databaseName . '_' . $role->getUserSuffix(),
            'name' => $databaseName,
            'charset' => self::CHARSET,
            'collate' => self::COLLATION,
        ];

        foreach ($expected as $key => $value) {
            if (($database[$key] ?? null) !== $value) {
                throw new RuntimeException('DATABASE_CONFIGURATION_TARGET_INVALID');
            }
        }

        $password = $database['pass'] ?? null;

        if (!is_string($password) || trim($password) === '' || str_contains($password, "\0")) {
            throw new RuntimeException('DATABASE_CONFIGURATION_PASSWORD_INVALID');
        }

        $expected['pass'] = $password;

        return new self($profile, $role, $expected);
    }

    /**
     * Resolve the authorized database for an environment profile.
     *
     * Only provisioned database environments are currently admitted.
     *
     * @param EnvironmentProfile $profile Requested environment.
     * @return string Authorized database name.
     */
    private static function getAuthorizedDatabaseName(EnvironmentProfile $profile): string {
        return match ($profile) {
            EnvironmentProfile::DEVELOPMENT => 'void_dev',
            EnvironmentProfile::TEST => 'void_test',
            default => throw new RuntimeException('DATABASE_PROFILE_NOT_ENABLED'),
        };
    }

    /**
     * Get the authorized environment profile.
     *
     * @return EnvironmentProfile Environment profile.
     */
    public function getProfile(): EnvironmentProfile {
        return $this->profile;
    }

    /**
     * Get the authorized database execution role.
     *
     * @return DatabaseRole Database role.
     */
    public function getRole(): DatabaseRole {
        return $this->role;
    }

    /**
     * Get the authorized database name.
     *
     * @return string Database name.
     */
    public function getDatabaseName(): string {
        return $this->database['name'];
    }

    /**
     * Get the authorized database username.
     *
     * @return string Database username.
     */
    public function getUsername(): string {
        return $this->database['user'];
    }

    /**
     * Apply the validated database configuration to a matching
     * native OConfig instance without existing database credentials.
     *
     * This method does not initialize OCore or open a connection.
     *
     * @param OConfig $config Native framework configuration.
     * @return void
     */
    public function applyTo(OConfig $config): void {
        $this->assertProfile($config);

        foreach (['host', 'user', 'pass', 'name'] as $field) {
            if ($config->getDB($field) !== '') {
                throw new RuntimeException('DATABASE_CONFIGURATION_ALREADY_PRESENT');
            }
        }

        foreach ($this->database as $key => $value) {
            $config->setDB($key, $value);
        }

        $this->assertEffective($config);
    }

    /**
     * Verify the database configuration effectively stored in OConfig.
     *
     * @param OConfig $config Native framework configuration.
     * @return void
     */
    public function assertEffective(OConfig $config): void {
        $this->assertProfile($config);

        foreach ($this->database as $key => $value) {
            if ($config->getDB($key) !== $value) {
                throw new RuntimeException('DATABASE_EFFECTIVE_CONFIGURATION_INVALID');
            }
        }
    }

    /**
     * Verify that the native configuration belongs to the expected
     * explicit environment.
     *
     * @param OConfig $config Native framework configuration.
     * @return void
     */
    private function assertProfile(OConfig $config): void {
        if (
            $config->getEnvironment() !== $this->profile->value ||
            $config->getExtra('configuration_profile') !== $this->profile->value
        ) {
            throw new RuntimeException('DATABASE_CONFIGURATION_PROFILE_MISMATCH');
        }
    }

    /**
     * Return non-sensitive information for debugging.
     *
     * @return array Safe database configuration information.
     */
    public function __debugInfo(): array {
        return [
            'profile' => $this->profile->value,
            'role' => $this->role->value,
            'database' => $this->getDatabaseName(),
            'user' => $this->getUsername(),
            'password' => '[HIDDEN]',
        ];
    }
}
