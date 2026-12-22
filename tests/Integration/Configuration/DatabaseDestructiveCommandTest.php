<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Integration\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests for the destructive database preflight command.
 *
 * Every test uses an independent synthetic installation without
 * an environment selector or database credentials.
 */
final class DatabaseDestructiveCommandTest extends TestCase {
    private ?string $application = null;

    /**
     * Prepare a synthetic installation without private configuration.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $source = dirname(__DIR__, 3);

        $temporary = realpath(sys_get_temp_dir());

        self::assertIsString($temporary);

        $path = $temporary . '/apivoid-destructive-command-' . bin2hex(random_bytes(16));

        self::assertTrue(mkdir($path, 0700));

        $this->application = $path;

        self::assertTrue(mkdir($this->application . '/scripts', 0700));

        self::assertTrue(
            copy(
                $source . '/scripts/check-destructive-database.php',
                $this->application . '/scripts/check-destructive-database.php',
            ),
        );

        // Reuse Composer autoloading without copying credentials
        // or modifying the existing application installation.
        self::assertTrue(symlink($source . '/vendor', $this->application . '/vendor'));
    }

    /**
     * Remove the synthetic installation without following symlinks.
     *
     * @return void
     */
    protected function tearDown(): void {
        try {
            if ($this->application !== null) {
                $script = $this->application . '/scripts/check-destructive-database.php';

                if (is_file($script)) {
                    self::assertTrue(unlink($script));
                }

                $vendor = $this->application . '/vendor';

                if (is_link($vendor)) {
                    self::assertTrue(unlink($vendor));
                }

                $scripts = $this->application . '/scripts';

                if (is_dir($scripts)) {
                    self::assertTrue(rmdir($scripts));
                }

                self::assertTrue(rmdir($this->application));
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Provide invalid destructive preflight command arguments.
     *
     * @return iterable Invalid arguments and expected responses.
     */
    public static function invalidArgumentProvider(): iterable {
        $usage =
            'Usage: php scripts/check-destructive-database.php' . ' <profile> <role> <operation>';

        yield 'missing arguments' => [[], $usage];

        yield 'missing operation' => [['test', 'application'], $usage];

        yield 'force option' => [['test', 'application', 'fixture-cleanup', '--force'], $usage];

        yield 'unknown profile' => [
            ['unknown', 'application', 'fixture-cleanup'],
            'ERROR: INVALID_ARGUMENTS',
        ];

        yield 'root role' => [['test', 'root', 'fixture-cleanup'], 'ERROR: INVALID_ARGUMENTS'];

        yield 'unknown operation' => [
            ['test', 'application', 'unknown'],
            'ERROR: INVALID_ARGUMENTS',
        ];
    }

    /**
     * Verify rejection of invalid command arguments.
     *
     * @param array $arguments Command arguments.
     * @param string $expected Expected diagnostic response.
     * @return void
     */
    #[DataProvider('invalidArgumentProvider')]
    public function testInvalidArguments(array $arguments, string $expected): void {
        $this->assertCommandRejected($arguments, $expected);
    }

    /**
     * Provide requests that must be rejected before attempting
     * to load any environment configuration.
     *
     * @return iterable Unauthorized requests and diagnostic responses.
     */
    public static function unauthorizedOperationProvider(): iterable {
        yield 'development fixture cleanup' => [
            ['development', 'application', 'fixture-cleanup'],
            'ERROR: DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN',
        ];

        yield 'benchmark schema test' => [
            ['benchmark', 'migration', 'schema-test'],
            'ERROR: DATABASE_DESTRUCTIVE_PROFILE_NOT_ENABLED',
        ];

        yield 'private schema test' => [
            ['private', 'migration', 'schema-test'],
            'ERROR: DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN',
        ];

        yield 'production fixture cleanup' => [
            ['production', 'application', 'fixture-cleanup'],
            'ERROR: DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN',
        ];

        yield 'application schema test' => [
            ['test', 'application', 'schema-test'],
            'ERROR: DATABASE_DESTRUCTIVE_ROLE_INVALID',
        ];

        yield 'migration fixture cleanup' => [
            ['test', 'migration', 'fixture-cleanup'],
            'ERROR: DATABASE_DESTRUCTIVE_ROLE_INVALID',
        ];
    }

    /**
     * Verify that the destructive operation policy is enforced
     * before configuration files are accessed.
     *
     * @param array $arguments Command arguments.
     * @param string $expected Expected diagnostic response.
     * @return void
     */
    #[DataProvider('unauthorizedOperationProvider')]
    public function testPolicyRejectedBeforeConfiguration(
        array $arguments,
        string $expected,
    ): void {
        self::assertNotNull($this->application);

        self::assertFileDoesNotExist($this->application . '/src/Config/Config.json');

        $this->assertCommandRejected($arguments, $expected);
    }

    /**
     * Provide permitted requests that must continue to the
     * ordinary database configuration guard.
     *
     * @return iterable Permitted destructive requests.
     */
    public static function permittedOperationProvider(): iterable {
        yield 'fixture cleanup' => [['test', 'application', 'fixture-cleanup']];

        yield 'schema test' => [['test', 'migration', 'schema-test']];
    }

    /**
     * Verify that passing the destructive operation policy does
     * not bypass the ordinary configuration validation.
     *
     * @param array $arguments Command arguments.
     * @return void
     */
    #[DataProvider('permittedOperationProvider')]
    public function testMissingConfigurationRejected(array $arguments): void {
        $this->assertCommandRejected($arguments, 'ERROR: CONFIG_FILE_INVALID');
    }

    /**
     * Execute the real destructive preflight command and verify
     * that it fails without exposing internal exceptions.
     *
     * @param array $arguments Command arguments.
     * @param string $expected Expected diagnostic response.
     * @return void
     */
    private function assertCommandRejected(array $arguments, string $expected): void {
        self::assertNotNull($this->application);

        $process = proc_open(
            [
                PHP_BINARY,
                $this->application . '/scripts/check-destructive-database.php',
                ...$arguments,
            ],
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

        self::assertSame(1, $status);
        self::assertSame('', $output);
        self::assertSame($expected . PHP_EOL, $error);

        self::assertStringNotContainsString('Stack trace', $error);
    }
}
