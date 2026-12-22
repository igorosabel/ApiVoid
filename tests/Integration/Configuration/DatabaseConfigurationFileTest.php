<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Integration\Configuration;

use Osumi\OsumiFramework\App\Config\ConfigurationGuard;
use Osumi\OsumiFramework\App\Config\DatabaseConfigurationFile;
use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Integration tests for private database configuration files.
 */
final class DatabaseConfigurationFileTest extends TestCase {
    private ?string $fixtureRoot = null;

    /**
     * Prepare an independent temporary directory.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $temporary = realpath(sys_get_temp_dir());

        self::assertIsString($temporary);

        $path = $temporary . '/apivoid-database-config-' . bin2hex(random_bytes(16));

        self::assertTrue(mkdir($path, 0700));

        $this->fixtureRoot = $path;
    }

    /**
     * Remove only files belonging to the synthetic installation.
     *
     * @return void
     */
    protected function tearDown(): void {
        try {
            if ($this->fixtureRoot !== null) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator(
                        $this->fixtureRoot,
                        RecursiveDirectoryIterator::SKIP_DOTS,
                    ),
                    RecursiveIteratorIterator::CHILD_FIRST,
                );

                foreach ($iterator as $entry) {
                    $path = $entry->getPathname();

                    if ($entry->isLink() || !$entry->isDir()) {
                        self::assertTrue(unlink($path));
                    } else {
                        self::assertTrue(rmdir($path));
                    }
                }

                self::assertTrue(rmdir($this->fixtureRoot));
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Provide every currently authorized database identity.
     *
     * @return iterable Authorized database profiles and roles.
     */
    public static function identityProvider(): iterable {
        foreach ([EnvironmentProfile::DEVELOPMENT, EnvironmentProfile::TEST] as $profile) {
            foreach (DatabaseRole::cases() as $role) {
                yield $profile->value . '-' . $role->value => [$profile, $role];
            }
        }
    }

    /**
     * Verify private file provisioning and subsequent reading.
     *
     * @param EnvironmentProfile $profile Database environment.
     * @param DatabaseRole $role Database execution role.
     * @return void
     */
    #[DataProvider('identityProvider')]
    public function testProvisionAndRead(EnvironmentProfile $profile, DatabaseRole $role): void {
        [$guard, $directory] = $this->provisionFixture($profile);

        $values = self::createValues($profile, $role);

        $created = DatabaseConfigurationFile::provision($guard, $role, $values);

        $path = $directory . '/' . $role->getConfigurationFilename();

        self::assertFileExists($path);

        clearstatcache(true, $path);

        $stat = lstat($path);

        self::assertIsArray($stat);
        self::assertSame(0600, $stat['mode'] & 07777);
        self::assertSame(posix_geteuid(), $stat['uid']);
        self::assertSame(1, $stat['nlink']);

        self::assertSame($values['db']['name'], $created->getDatabaseName());

        self::assertSame($values['db']['user'], $created->getUsername());

        $loaded = DatabaseConfigurationFile::read($guard, $role);

        $config = $guard->load();

        self::assertSame('', $config->getDB('pass'));

        $loaded->applyTo($config);

        foreach ($values['db'] as $key => $value) {
            self::assertSame($value, $config->getDB($key));
        }

        self::assertSame([], glob($directory . '/.database-config-*'));

        $otherRole =
            $role === DatabaseRole::APPLICATION
                ? DatabaseRole::MIGRATION
                : DatabaseRole::APPLICATION;

        self::assertFileDoesNotExist($directory . '/' . $otherRole->getConfigurationFilename());
    }

    /**
     * Verify that an existing database configuration cannot be replaced.
     *
     * @return void
     */
    public function testExistingFileCannotBeOverwritten(): void {
        $profile = EnvironmentProfile::DEVELOPMENT;
        $role = DatabaseRole::APPLICATION;

        [$guard, $directory] = $this->provisionFixture($profile);

        $values = self::createValues($profile, $role);

        DatabaseConfigurationFile::provision($guard, $role, $values);

        $path = $directory . '/' . $role->getConfigurationFilename();

        $hash = hash_file('sha256', $path);

        $values['db']['pass'] = 'another-synthetic-password';

        try {
            DatabaseConfigurationFile::provision($guard, $role, $values);

            self::fail('Existing file was overwritten.');
        } catch (RuntimeException $exception) {
            self::assertSame('DATABASE_FILE_ALREADY_EXISTS', $exception->getMessage());
        }

        self::assertSame($hash, hash_file('sha256', $path));
    }

    /**
     * Verify that dangling symbolic links cannot be replaced.
     *
     * @return void
     */
    public function testDanglingSymbolicLinkCannotBeOverwritten(): void {
        $profile = EnvironmentProfile::DEVELOPMENT;
        $role = DatabaseRole::APPLICATION;

        [$guard, $directory] = $this->provisionFixture($profile);

        $path = $directory . '/' . $role->getConfigurationFilename();

        $target = $directory . '/missing-target';

        self::assertTrue(symlink($target, $path));

        try {
            DatabaseConfigurationFile::provision(
                $guard,
                $role,
                self::createValues($profile, $role),
            );

            self::fail('Symbolic link was overwritten.');
        } catch (RuntimeException $exception) {
            self::assertSame('DATABASE_FILE_ALREADY_EXISTS', $exception->getMessage());
        }

        self::assertTrue(is_link($path));
        self::assertFileDoesNotExist($target);
    }

    /**
     * Provide invalid database configuration file states.
     *
     * @return iterable Invalid file states and error codes.
     */
    public static function invalidFileProvider(): iterable {
        yield 'missing' => ['missing', 'DATABASE_FILE_INVALID'];

        yield 'malformed JSON' => ['malformed', 'DATABASE_FILE_JSON_INVALID'];

        yield 'JSON list' => ['list', 'DATABASE_FILE_OBJECT_REQUIRED'];

        yield 'empty file' => ['empty', 'DATABASE_FILE_INVALID'];

        yield 'oversized file' => ['oversized', 'DATABASE_FILE_INVALID'];

        yield 'insecure permissions' => ['permissions', 'DATABASE_FILE_INVALID'];

        yield 'symbolic link' => ['symlink', 'DATABASE_FILE_INVALID'];

        yield 'hard link' => ['hardlink', 'DATABASE_FILE_INVALID'];

        yield 'incorrect role' => ['role', 'DATABASE_CONFIGURATION_IDENTITY_INVALID'];

        yield 'incorrect profile' => ['profile', 'DATABASE_CONFIGURATION_IDENTITY_INVALID'];

        yield 'incorrect target' => ['target', 'DATABASE_CONFIGURATION_TARGET_INVALID'];
    }

    /**
     * Verify rejection of unsafe database configuration files.
     *
     * @param string $state Invalid synthetic file state.
     * @param string $error Expected error code.
     * @return void
     */
    #[DataProvider('invalidFileProvider')]
    public function testInvalidFile(string $state, string $error): void {
        $profile = EnvironmentProfile::DEVELOPMENT;
        $role = DatabaseRole::APPLICATION;

        [$guard, $directory] = $this->provisionFixture($profile);

        $values = self::createValues($profile, $role);

        DatabaseConfigurationFile::provision($guard, $role, $values);

        $path = $directory . '/' . $role->getConfigurationFilename();

        switch ($state) {
            case 'missing':
                self::assertTrue(unlink($path));
                break;

            case 'malformed':
                self::assertNotFalse(file_put_contents($path, '{invalid'));
                break;

            case 'list':
                self::assertNotFalse(file_put_contents($path, '[1, 2, 3]'));
                break;

            case 'empty':
                self::assertSame(0, file_put_contents($path, ''));
                break;

            case 'oversized':
                self::assertNotFalse(file_put_contents($path, str_repeat('a', 65537)));
                break;

            case 'permissions':
                self::assertTrue(chmod($path, 0644));
                break;

            case 'symlink':
                self::assertTrue(rename($path, $path . '.original'));

                self::assertTrue(symlink($path . '.original', $path));
                break;

            case 'hardlink':
                self::assertTrue(link($path, $path . '.alias'));
                break;

            case 'role':
                $values['database_role'] = 'migration';

                self::writeValues($path, $values);
                break;

            case 'profile':
                $values['configuration_profile'] = 'test';

                self::writeValues($path, $values);
                break;

            case 'target':
                $values['db']['name'] = 'void_test';

                self::writeValues($path, $values);
                break;

            default:
                self::fail('Unknown synthetic file state.');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($error);

        DatabaseConfigurationFile::read($guard, $role);
    }

    /**
     * Verify that invalid data cannot publish a private file.
     *
     * @return void
     */
    public function testInvalidProvisioningLeavesNoFile(): void {
        $profile = EnvironmentProfile::DEVELOPMENT;
        $role = DatabaseRole::APPLICATION;

        [$guard, $directory] = $this->provisionFixture($profile);

        $values = self::createValues($profile, $role);

        $values['db']['user'] = 'root';

        try {
            DatabaseConfigurationFile::provision($guard, $role, $values);

            self::fail('Invalid credentials were provisioned.');
        } catch (RuntimeException $exception) {
            self::assertSame('DATABASE_CONFIGURATION_TARGET_INVALID', $exception->getMessage());
        }

        self::assertFileDoesNotExist($directory . '/' . $role->getConfigurationFilename());

        self::assertSame([], glob($directory . '/.database-config-*'));
    }

    /**
     * Verify that changes to the previously validated environment
     * prevent access to private database credentials.
     *
     * @return void
     */
    public function testChangedEnvironmentIsRejected(): void {
        $profile = EnvironmentProfile::DEVELOPMENT;
        $role = DatabaseRole::APPLICATION;

        [$guard, $directory] = $this->provisionFixture($profile);

        DatabaseConfigurationFile::provision($guard, $role, self::createValues($profile, $role));

        $overlay = $directory . '/Config_development.json';

        self::assertNotFalse(file_put_contents($overlay, PHP_EOL, FILE_APPEND));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CONFIG_CHANGED');

        DatabaseConfigurationFile::read($guard, $role);
    }

    /**
     * Create synthetic database configuration values.
     *
     * @param EnvironmentProfile $profile Database environment.
     * @param DatabaseRole $role Database execution role.
     * @return array Synthetic configuration values.
     */
    private static function createValues(EnvironmentProfile $profile, DatabaseRole $role): array {
        $database = $profile === EnvironmentProfile::DEVELOPMENT ? 'void_dev' : 'void_test';

        return [
            'configuration_version' => 1,
            'configuration_profile' => $profile->value,
            'database_role' => $role->value,
            'db' => [
                'driver' => 'mysql',
                'host' => 'localhost',
                'user' => $database . '_' . $role->getUserSuffix(),
                'pass' => 'synthetic-only-password',
                'name' => $database,
                'charset' => 'utf8mb4',
                'collate' => 'utf8mb4_uca1400_ai_ci',
            ],
        ];
    }

    /**
     * Write synthetic configuration values to an existing fixture file.
     *
     * @param string $path Synthetic file path.
     * @param array $values Synthetic configuration values.
     * @return void
     */
    private static function writeValues(string $path, array $values): void {
        self::assertNotFalse(file_put_contents($path, json_encode($values, JSON_THROW_ON_ERROR)));
    }

    /**
     * Provision an independent synthetic installation.
     *
     * @param EnvironmentProfile $profile Required environment.
     * @return array{ConfigurationGuard, string} Validated guard and config directory.
     */
    private function provisionFixture(EnvironmentProfile $profile): array {
        self::assertNotNull($this->fixtureRoot);

        $source = dirname(__DIR__, 3);

        $application = $this->fixtureRoot . '/application';

        $data = $this->fixtureRoot . '/data';

        self::assertTrue(mkdir($application . '/src/Config', 0700, true));

        self::assertTrue(mkdir($application . '/scripts', 0700));

        foreach (['scripts/provision-config.php', 'src/Config/EnvironmentProfile.php'] as $file) {
            self::assertTrue(copy($source . '/' . $file, $application . '/' . $file));
        }

        $templates = glob($source . '/src/Config/*.example.json');

        self::assertIsArray($templates);

        foreach ($templates as $template) {
            self::assertTrue(copy($template, $application . '/src/Config/' . basename($template)));
        }

        $process = proc_open(
            [PHP_BINARY, $application . '/scripts/provision-config.php', $profile->value, $data],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
        );

        self::assertIsResource($process);

        fclose($pipes[0]);

        stream_get_contents($pipes[1]);

        $error = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), (string) $error);

        return [
            ConfigurationGuard::inspect($application, $profile),
            $data . '/' . $profile->value . '/config',
        ];
    }
}
