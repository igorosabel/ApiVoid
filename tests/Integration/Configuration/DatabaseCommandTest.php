<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Integration\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Integration tests for the database validation command.
 *
 * Every test uses an independent synthetic installation.
 * No valid database credentials are provisioned.
 */
final class DatabaseCommandTest extends TestCase {
    private ?string $fixtureRoot = null;

    private string $application;

    private string $data;

    /**
     * Prepare an independent synthetic application.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $source = dirname(__DIR__, 3);

        $temporary = realpath(sys_get_temp_dir());

        self::assertIsString($temporary);

        $path = $temporary . '/apivoid-database-command-' . bin2hex(random_bytes(16));

        self::assertTrue(mkdir($path, 0700));

        $this->fixtureRoot = $path;

        $this->application = $path . '/application';
        $this->data = $path . '/data';

        self::assertTrue(mkdir($this->application . '/src/Config', 0700, true));

        self::assertTrue(mkdir($this->application . '/scripts', 0700));

        foreach (
            [
                'scripts/provision-config.php',
                'scripts/check-database.php',
                'scripts/check-exclusive-database-rejection.php',
                'src/Config/EnvironmentProfile.php',
            ]
            as $file
        ) {
            self::assertTrue(copy($source . '/' . $file, $this->application . '/' . $file));
        }

        $templates = glob($source . '/src/Config/*.example.json');

        self::assertIsArray($templates);

        foreach ($templates as $template) {
            self::assertTrue(
                copy($template, $this->application . '/src/Config/' . basename($template)),
            );
        }

        // Reuse Composer autoloading without copying credentials
        // or modifying the existing application installation.
        self::assertTrue(symlink($source . '/vendor', $this->application . '/vendor'));

        [$status, , $error] = $this->runCommand([
            PHP_BINARY,
            $this->application . '/scripts/provision-config.php',
            'test',
            $this->data,
        ]);

        self::assertSame(0, $status, $error);
    }

    /**
     * Remove the synthetic installation without following links.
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
     * Provide invalid database command arguments.
     *
     * @return iterable Invalid arguments and expected errors.
     */
    public static function invalidArgumentProvider(): iterable {
        yield 'missing arguments' => [
            [],
            'Usage: php scripts/check-database.php' . ' <profile> <role>',
        ];

        yield 'missing role' => [
            ['test'],
            'Usage: php scripts/check-database.php' . ' <profile> <role>',
        ];

        yield 'additional argument' => [
            ['test', 'application', 'unexpected'],
            'Usage: php scripts/check-database.php' . ' <profile> <role>',
        ];

        yield 'unknown profile' => [['unknown', 'application'], 'ERROR: INVALID_ARGUMENTS'];

        yield 'unknown role' => [['test', 'root'], 'ERROR: INVALID_ARGUMENTS'];
    }

    /**
     * Verify rejection of invalid database command arguments.
     *
     * @param array $arguments Command arguments.
     * @param string $error Expected error.
     * @return void
     */
    #[DataProvider('invalidArgumentProvider')]
    public function testInvalidArguments(array $arguments, string $error): void {
        $this->assertCommandRejected($arguments, $error);
    }

    /**
     * Provide profiles that do not match the synthetic test selector.
     *
     * @return iterable Forbidden environment profiles.
     */
    public static function incorrectProfileProvider(): iterable {
        yield 'development' => ['development'];
        yield 'benchmark' => ['benchmark'];
        yield 'private' => ['private'];
        yield 'production' => ['production'];
    }

    /**
     * Verify that the command cannot select a different profile.
     *
     * @param string $profile Incorrect environment.
     * @return void
     */
    #[DataProvider('incorrectProfileProvider')]
    public function testProfileMismatch(string $profile): void {
        $this->assertCommandRejected([$profile, 'application'], 'ERROR: CONFIG_PROFILE_MISMATCH');
    }

    /**
     * Verify that a missing local selector is rejected.
     *
     * @return void
     */
    public function testMissingSelector(): void {
        self::assertTrue(unlink($this->application . '/src/Config/Config.json'));

        $this->assertCommandRejected(['test', 'application'], 'ERROR: CONFIG_FILE_INVALID');
    }

    /**
     * Verify that a missing environment overlay is rejected.
     *
     * @return void
     */
    public function testMissingOverlay(): void {
        self::assertTrue(unlink($this->data . '/test/config/Config_test.json'));

        $this->assertCommandRejected(['test', 'application'], 'ERROR: CONFIG_FILE_INVALID');
    }

    /**
     * Verify rejection of missing application credentials.
     *
     * @return void
     */
    public function testMissingApplicationCredentials(): void {
        $this->assertCommandRejected(['test', 'application'], 'ERROR: DATABASE_FILE_INVALID');
    }

    /**
     * Verify rejection of missing migration credentials.
     *
     * @return void
     */
    public function testMissingMigrationCredentials(): void {
        $this->assertCommandRejected(['test', 'migration'], 'ERROR: DATABASE_FILE_INVALID');
    }

    /**
     * Verify rejection of malformed private JSON.
     *
     * @return void
     */
    public function testMalformedCredentials(): void {
        $this->writeDatabaseFile('Database_application.json', '{invalid');

        $this->assertCommandRejected(['test', 'application'], 'ERROR: DATABASE_FILE_JSON_INVALID');
    }

    /**
     * Verify rejection of credentials with an unauthorized target.
     *
     * @return void
     */
    public function testIncorrectDatabaseTarget(): void {
        $values = [
            'configuration_version' => 1,
            'configuration_profile' => 'test',
            'database_role' => 'application',
            'db' => [
                'driver' => 'mysql',
                'host' => 'localhost',
                'user' => 'void_test_app',
                'pass' => 'synthetic-only-password',
                'name' => 'void_dev',
                'charset' => 'utf8mb4',
                'collate' => 'utf8mb4_uca1400_ai_ci',
            ],
        ];

        $this->writeDatabaseFile(
            'Database_application.json',
            json_encode($values, JSON_THROW_ON_ERROR),
        );

        $this->assertCommandRejected(
            ['test', 'application'],
            'ERROR: DATABASE_CONFIGURATION_TARGET_INVALID',
        );
    }

    /**
     * Verify that migration credentials cannot be loaded
     * as application credentials.
     *
     * @return void
     */
    public function testIncorrectDatabaseRole(): void {
        $values = [
            'configuration_version' => 1,
            'configuration_profile' => 'test',
            'database_role' => 'migration',
            'db' => [
                'driver' => 'mysql',
                'host' => 'localhost',
                'user' => 'void_test_migrate',
                'pass' => 'synthetic-only-password',
                'name' => 'void_test',
                'charset' => 'utf8mb4',
                'collate' => 'utf8mb4_uca1400_ai_ci',
            ],
        ];

        $this->writeDatabaseFile(
            'Database_application.json',
            json_encode($values, JSON_THROW_ON_ERROR),
        );

        $this->assertCommandRejected(
            ['test', 'application'],
            'ERROR: DATABASE_CONFIGURATION_IDENTITY_INVALID',
        );
    }

    /**
     * Provide unauthorized exclusive database execution requests.
     *
     * Every request must be rejected before the protected callback
     * is invoked.
     *
     * @return iterable Execution arguments, synthetic configuration
     *     states and expected diagnostic messages.
     */
    public static function exclusiveRejectionProvider(): iterable {
        yield 'development forbidden' => [
            ['development', 'application', 'fixture-cleanup'],
            'missing-selector',
            'DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN',
        ];

        yield 'benchmark not enabled' => [
            ['benchmark', 'migration', 'schema-test'],
            'missing-selector',
            'DATABASE_DESTRUCTIVE_PROFILE_NOT_ENABLED',
        ];

        yield 'private forbidden' => [
            ['private', 'migration', 'schema-test'],
            'missing-selector',
            'DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN',
        ];

        yield 'production forbidden' => [
            ['production', 'application', 'fixture-cleanup'],
            'missing-selector',
            'DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN',
        ];

        yield 'application schema test forbidden' => [
            ['test', 'application', 'schema-test'],
            'missing-selector',
            'DATABASE_DESTRUCTIVE_ROLE_INVALID',
        ];

        yield 'migration fixture cleanup forbidden' => [
            ['test', 'migration', 'fixture-cleanup'],
            'missing-selector',
            'DATABASE_DESTRUCTIVE_ROLE_INVALID',
        ];

        yield 'root role forbidden' => [
            ['test', 'root', 'schema-test'],
            'missing-selector',
            'INVALID_ARGUMENTS',
        ];

        yield 'force option forbidden' => [
            ['test', 'migration', 'schema-test', '--force'],
            'missing-selector',
            'INVALID_ARGUMENTS',
        ];

        yield 'missing application credentials' => [
            ['test', 'application', 'fixture-cleanup'],
            'missing',
            'DATABASE_FILE_INVALID',
        ];

        yield 'missing migration credentials' => [
            ['test', 'migration', 'schema-test'],
            'missing',
            'DATABASE_FILE_INVALID',
        ];

        yield 'missing selector' => [
            ['test', 'application', 'fixture-cleanup'],
            'missing-selector',
            'CONFIG_FILE_INVALID',
        ];

        yield 'missing profile overlay' => [
            ['test', 'migration', 'schema-test'],
            'missing-overlay',
            'CONFIG_FILE_INVALID',
        ];

        yield 'malformed database configuration' => [
            ['test', 'application', 'fixture-cleanup'],
            'malformed',
            'DATABASE_FILE_JSON_INVALID',
        ];

        yield 'incomplete database configuration' => [
            ['test', 'application', 'fixture-cleanup'],
            'incomplete',
            'DATABASE_CONFIGURATION_INVALID',
        ];

        yield 'incorrect database host' => [
            ['test', 'application', 'fixture-cleanup'],
            'incorrect-host',
            'DATABASE_CONFIGURATION_TARGET_INVALID',
        ];

        yield 'incorrect database username' => [
            ['test', 'application', 'fixture-cleanup'],
            'incorrect-user',
            'DATABASE_CONFIGURATION_TARGET_INVALID',
        ];

        yield 'development database target' => [
            ['test', 'application', 'fixture-cleanup'],
            'incorrect-database',
            'DATABASE_CONFIGURATION_TARGET_INVALID',
        ];

        yield 'incorrect credential role' => [
            ['test', 'application', 'fixture-cleanup'],
            'incorrect-role',
            'DATABASE_CONFIGURATION_IDENTITY_INVALID',
        ];
    }

    /**
     * Verify that unauthorized exclusive execution requests never
     * invoke their protected callback.
     *
     * @param array $arguments Exclusive execution command arguments.
     * @param string $state Synthetic configuration state.
     * @param string $expected Expected diagnostic code.
     * @return void
     */
    #[DataProvider('exclusiveRejectionProvider')]
    public function testExclusiveExecutionRejected(
        array $arguments,
        string $state,
        string $expected,
    ): void {
        $this->prepareExclusiveRejectionFixture($state);

        [$status, $output, $error] = $this->runCommand([
            PHP_BINARY,
            $this->application . '/scripts/check-exclusive-database-rejection.php',
            ...$arguments,
        ]);

        self::assertSame(1, $status);

        self::assertSame('', $output);

        self::assertSame('ERROR: ' . $expected . PHP_EOL, $error);

        self::assertStringNotContainsString(
            'DATABASE_TEST_EXECUTION_REJECTION_CALLBACK_EXECUTED',
            $error,
        );

        self::assertStringNotContainsString('synthetic-only-password', $error);

        self::assertStringNotContainsString('Stack trace', $error);
    }

    /**
     * Prepare an invalid synthetic database configuration.
     *
     * None of these configurations may establish a database
     * connection.
     *
     * @param string $state Required synthetic configuration state.
     * @return void
     */
    private function prepareExclusiveRejectionFixture(string $state): void {
        switch ($state) {
            case 'missing':
                return;

            case 'missing-selector':
                self::assertTrue(unlink($this->application . '/src/Config/Config.json'));

                return;

            case 'missing-overlay':
                self::assertTrue(unlink($this->data . '/test/config/Config_test.json'));

                return;

            case 'malformed':
                $this->writeDatabaseFile('Database_application.json', '{invalid');

                return;
        }

        $values = [
            'configuration_version' => 1,
            'configuration_profile' => 'test',
            'database_role' => 'application',
            'db' => [
                'driver' => 'mysql',
                'host' => 'localhost',
                'user' => 'void_test_app',
                'pass' => 'synthetic-only-password',
                'name' => 'void_test',
                'charset' => 'utf8mb4',
                'collate' => 'utf8mb4_uca1400_ai_ci',
            ],
        ];

        switch ($state) {
            case 'incomplete':
                unset($values['db']['pass']);

                break;

            case 'incorrect-host':
                $values['db']['host'] = '127.0.0.1';

                break;

            case 'incorrect-user':
                $values['db']['user'] = 'void_dev_app';

                break;

            case 'incorrect-database':
                $values['db']['name'] = 'void_dev';

                break;

            case 'incorrect-role':
                $values['database_role'] = 'migration';

                break;

            default:
                self::fail('Unknown exclusive rejection fixture state.');
        }

        $this->writeDatabaseFile(
            'Database_application.json',
            json_encode($values, JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Write a private synthetic database configuration file.
     *
     * @param string $filename Synthetic filename.
     * @param string $content Synthetic file content.
     * @return void
     */
    private function writeDatabaseFile(string $filename, string $content): void {
        $path = $this->data . '/test/config/' . $filename;

        self::assertSame(strlen($content), file_put_contents($path, $content));

        self::assertTrue(chmod($path, 0600));
    }

    /**
     * Verify that the actual database command rejects an operation
     * without exposing internal exceptions or credentials.
     *
     * @param array $arguments Database command arguments.
     * @param string $expected Expected diagnostic response.
     * @return void
     */
    private function assertCommandRejected(array $arguments, string $expected): void {
        [$status, $output, $error] = $this->runCommand([
            PHP_BINARY,
            $this->application . '/scripts/check-database.php',
            ...$arguments,
        ]);

        self::assertSame(1, $status);
        self::assertSame('', $output);
        self::assertSame($expected . PHP_EOL, $error);

        self::assertStringNotContainsString('synthetic-only-password', $error);

        self::assertStringNotContainsString('Stack trace', $error);
    }

    /**
     * Execute a PHP command in the synthetic installation.
     *
     * @param array $command Command and arguments.
     * @return array{int, string, string} Exit status, output and error.
     */
    private function runCommand(array $command): array {
        $process = proc_open(
            $command,
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $this->application,
        );

        self::assertIsResource($process);

        fclose($pipes[0]);

        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $status = proc_close($process);

        self::assertIsString($output);
        self::assertIsString($error);

        return [$status, $output, $error];
    }
}
