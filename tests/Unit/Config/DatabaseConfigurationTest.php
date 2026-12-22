<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Unit\Config;

use Osumi\OsumiFramework\App\Config\DatabaseConfiguration;
use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\Core\OConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests database configuration identity and strict validation.
 */
final class DatabaseConfigurationTest extends TestCase {
    /**
     * Provide all currently authorized database identities.
     *
     * @return iterable Authorized database configurations.
     */
    public static function authorizedIdentities(): iterable {
        yield 'development application' => [
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::APPLICATION,
            'void_dev',
            'void_dev_app',
        ];

        yield 'development migration' => [
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::MIGRATION,
            'void_dev',
            'void_dev_migrate',
        ];

        yield 'test application' => [
            EnvironmentProfile::TEST,
            DatabaseRole::APPLICATION,
            'void_test',
            'void_test_app',
        ];

        yield 'test migration' => [
            EnvironmentProfile::TEST,
            DatabaseRole::MIGRATION,
            'void_test',
            'void_test_migrate',
        ];
    }

    /**
     * Verify an authorized database identity and its OConfig binding.
     *
     * @param EnvironmentProfile $profile Expected profile.
     * @param DatabaseRole $role Expected role.
     * @param string $database Expected database.
     * @param string $username Expected username.
     * @return void
     */
    #[DataProvider('authorizedIdentities')]
    public function testAuthorizedIdentity(
        EnvironmentProfile $profile,
        DatabaseRole $role,
        string $database,
        string $username,
    ): void {
        $values = self::createConfiguration($profile, $role, $database, $username);

        $configuration = DatabaseConfiguration::fromArray($profile, $role, $values);

        self::assertSame($profile, $configuration->getProfile());
        self::assertSame($role, $configuration->getRole());
        self::assertSame($database, $configuration->getDatabaseName());
        self::assertSame($username, $configuration->getUsername());

        $config = self::createOConfig($profile);

        $configuration->applyTo($config);

        foreach ($values['db'] as $key => $value) {
            self::assertSame($value, $config->getDB($key));
        }

        $configuration->assertEffective($config);
    }

    /**
     * Provide disabled database environments.
     *
     * @return iterable Disabled profiles.
     */
    public static function disabledProfiles(): iterable {
        yield 'benchmark' => [EnvironmentProfile::BENCHMARK];
        yield 'private' => [EnvironmentProfile::PRIVATE];
        yield 'production' => [EnvironmentProfile::PRODUCTION];
    }

    /**
     * Verify that unprovisioned environments are rejected.
     *
     * @param EnvironmentProfile $profile Disabled profile.
     * @return void
     */
    #[DataProvider('disabledProfiles')]
    public function testDisabledProfile(EnvironmentProfile $profile): void {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_PROFILE_NOT_ENABLED');

        DatabaseConfiguration::fromArray($profile, DatabaseRole::APPLICATION, []);
    }

    /**
     * Provide invalid top-level configuration values.
     *
     * @return iterable Invalid configuration fields.
     */
    public static function invalidIdentities(): iterable {
        yield 'invalid version' => ['configuration_version', 2];

        yield 'string version' => ['configuration_version', '1'];

        yield 'wrong profile' => ['configuration_profile', 'test'];

        yield 'wrong role' => ['database_role', 'migration'];

        yield 'unknown field' => ['unexpected', true];
    }

    /**
     * Verify rejection of invalid configuration identities.
     *
     * @param string $field Modified field.
     * @param mixed $value Invalid value.
     * @return void
     */
    #[DataProvider('invalidIdentities')]
    public function testInvalidIdentity(string $field, mixed $value): void {
        $values = self::createDevelopmentConfiguration();
        $values[$field] = $value;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_CONFIGURATION_IDENTITY_INVALID');

        DatabaseConfiguration::fromArray(
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::APPLICATION,
            $values,
        );
    }

    /**
     * Provide forbidden database destination values.
     *
     * @return iterable Invalid database fields.
     */
    public static function invalidTargets(): iterable {
        yield 'unsupported driver' => ['driver', 'sqlite'];
        yield 'remote host' => ['host', 'example.invalid'];
        yield 'TCP host' => ['host', '127.0.0.1'];
        yield 'wrong database' => ['name', 'void_test'];
        yield 'wrong role user' => ['user', 'void_dev_migrate'];
        yield 'wrong environment user' => ['user', 'void_test_app'];
        yield 'root user' => ['user', 'root'];
        yield 'wrong charset' => ['charset', 'utf8mb3'];
        yield 'wrong collation' => ['collate', 'utf8mb4_unicode_ci'];
        yield 'invalid field type' => ['host', true];
    }

    /**
     * Verify rejection of unauthorized database destinations.
     *
     * @param string $field Modified field.
     * @param mixed $value Invalid value.
     * @return void
     */
    #[DataProvider('invalidTargets')]
    public function testInvalidTarget(string $field, mixed $value): void {
        $values = self::createDevelopmentConfiguration();
        $values['db'][$field] = $value;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_CONFIGURATION_TARGET_INVALID');

        DatabaseConfiguration::fromArray(
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::APPLICATION,
            $values,
        );
    }

    /**
     * Provide invalid database passwords.
     *
     * @return iterable Invalid password values.
     */
    public static function invalidPasswords(): iterable {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'null byte' => ["synthetic\0password"];
        yield 'integer' => [123];
        yield 'null' => [null];
    }

    /**
     * Verify rejection of invalid database passwords.
     *
     * @param mixed $password Invalid password.
     * @return void
     */
    #[DataProvider('invalidPasswords')]
    public function testInvalidPassword(mixed $password): void {
        $values = self::createDevelopmentConfiguration();
        $values['db']['pass'] = $password;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_CONFIGURATION_PASSWORD_INVALID');

        DatabaseConfiguration::fromArray(
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::APPLICATION,
            $values,
        );
    }

    /**
     * Verify rejection of incomplete database configuration.
     *
     * @return void
     */
    public function testMissingDatabaseField(): void {
        $values = self::createDevelopmentConfiguration();

        unset($values['db']['name']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_CONFIGURATION_INVALID');

        DatabaseConfiguration::fromArray(
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::APPLICATION,
            $values,
        );
    }

    /**
     * Verify rejection of additional database configuration fields.
     *
     * @return void
     */
    public function testUnexpectedDatabaseField(): void {
        $values = self::createDevelopmentConfiguration();
        $values['db']['port'] = 3306;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_CONFIGURATION_INVALID');

        DatabaseConfiguration::fromArray(
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::APPLICATION,
            $values,
        );
    }

    /**
     * Verify that configuration cannot be applied to another profile.
     *
     * @return void
     */
    public function testCannotApplyToDifferentProfile(): void {
        $configuration = self::createValidatedConfiguration();
        $config = self::createOConfig(EnvironmentProfile::TEST);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_CONFIGURATION_PROFILE_MISMATCH');

        $configuration->applyTo($config);
    }

    /**
     * Verify that an existing database configuration is not replaced.
     *
     * @return void
     */
    public function testCannotReplaceExistingDatabase(): void {
        $configuration = self::createValidatedConfiguration();

        $config = self::createOConfig(EnvironmentProfile::DEVELOPMENT);

        $config->setDB('host', 'existing-host');

        try {
            $configuration->applyTo($config);

            self::fail('Existing database configuration was replaced.');
        } catch (RuntimeException $exception) {
            self::assertSame('DATABASE_CONFIGURATION_ALREADY_PRESENT', $exception->getMessage());
        }

        self::assertSame('existing-host', $config->getDB('host'));

        self::assertSame('', $config->getDB('user'));
        self::assertSame('', $config->getDB('pass'));
        self::assertSame('', $config->getDB('name'));
    }

    /**
     * Verify that effective configuration changes are detected.
     *
     * @return void
     */
    public function testEffectiveConfigurationMismatch(): void {
        $configuration = self::createValidatedConfiguration();

        $config = self::createOConfig(EnvironmentProfile::DEVELOPMENT);

        $configuration->applyTo($config);

        $config->setDB('name', 'void_test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_EFFECTIVE_CONFIGURATION_INVALID');

        $configuration->assertEffective($config);
    }

    /**
     * Verify that debug information excludes the database password.
     *
     * @return void
     */
    public function testDebugInformationHidesPassword(): void {
        $configuration = self::createValidatedConfiguration();

        ob_start();

        try {
            var_dump($configuration);

            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertStringNotContainsString('synthetic-only-password', $output);

        self::assertStringContainsString('[HIDDEN]', $output);
    }

    /**
     * Verify mapping between database roles and filenames.
     *
     * @return void
     */
    public function testDatabaseRoleMappings(): void {
        self::assertSame('app', DatabaseRole::APPLICATION->getUserSuffix());

        self::assertSame('migrate', DatabaseRole::MIGRATION->getUserSuffix());

        self::assertSame(
            'Database_application.json',
            DatabaseRole::APPLICATION->getConfigurationFilename(),
        );

        self::assertSame(
            'Database_migration.json',
            DatabaseRole::MIGRATION->getConfigurationFilename(),
        );
    }

    /**
     * Create a synthetic database configuration.
     *
     * @param EnvironmentProfile $profile Environment profile.
     * @param DatabaseRole $role Database role.
     * @param string $database Database name.
     * @param string $username Database username.
     * @return array Synthetic configuration.
     */
    private static function createConfiguration(
        EnvironmentProfile $profile,
        DatabaseRole $role,
        string $database,
        string $username,
    ): array {
        return [
            'configuration_version' => 1,
            'configuration_profile' => $profile->value,
            'database_role' => $role->value,
            'db' => [
                'driver' => 'mysql',
                'host' => 'localhost',
                'user' => $username,
                'pass' => 'synthetic-only-password',
                'name' => $database,
                'charset' => 'utf8mb4',
                'collate' => 'utf8mb4_uca1400_ai_ci',
            ],
        ];
    }

    /**
     * Create a synthetic development application configuration.
     *
     * @return array Synthetic configuration.
     */
    private static function createDevelopmentConfiguration(): array {
        return self::createConfiguration(
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::APPLICATION,
            'void_dev',
            'void_dev_app',
        );
    }

    /**
     * Create a validated synthetic database configuration.
     *
     * @return DatabaseConfiguration Database configuration.
     */
    private static function createValidatedConfiguration(): DatabaseConfiguration {
        return DatabaseConfiguration::fromArray(
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::APPLICATION,
            self::createDevelopmentConfiguration(),
        );
    }

    /**
     * Create an independent native OConfig instance without reading
     * the private application configuration.
     *
     * @param EnvironmentProfile $profile Synthetic environment.
     * @return OConfig Native framework configuration.
     */
    private static function createOConfig(EnvironmentProfile $profile): OConfig {
        $root = sys_get_temp_dir() . '/apivoid-config-' . bin2hex(random_bytes(16)) . '/';

        $config = new OConfig($root);

        $config->setEnvironment($profile->value);

        $config->setExtra('configuration_profile', $profile->value);

        return $config;
    }
}
