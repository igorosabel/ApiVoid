<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Integration\Logging;

use Osumi\OsumiFramework\App\Config\ConfigurationGuard;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Logging\DiagnosticEvent;
use Osumi\OsumiFramework\App\Infrastructure\Logging\DiagnosticLogger;
use Osumi\OsumiFramework\Core\OCore;
use Osumi\OsumiFramework\Log\OLog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Verifies native logging and application diagnostics using the
 * actual provisioned configuration of every environment profile.
 */
final class LoggingProfileTest extends TestCase {
    private const REQUEST_ID = '8b28fd17-3c89-4fde-a607-895a774f6b8c';

    private ?string $fixtureRoot = null;

    private mixed $previousCore = null;

    private int $previousUmask;

    private string $previousTimezone;

    /**
     * Prepare an independent temporary application fixture.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $this->previousCore = $GLOBALS['core'] ?? null;
        $this->previousUmask = umask(0077);
        $this->previousTimezone = date_default_timezone_get();

        $temporaryRoot = realpath(sys_get_temp_dir());

        self::assertIsString($temporaryRoot);

        $path = $temporaryRoot . '/apivoid-logging-profile-' . bin2hex(random_bytes(16));

        self::assertTrue(mkdir($path, 0700));

        $this->fixtureRoot = $path;
    }

    /**
     * Restore process state and remove the temporary fixture.
     *
     * @return void
     */
    protected function tearDown(): void {
        try {
            $GLOBALS['core'] = $this->previousCore;

            umask($this->previousUmask);

            date_default_timezone_set($this->previousTimezone);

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
     * Provide the approved logging matrix independently of the
     * implementation of EnvironmentProfile.
     *
     * @return iterable<string, array{
     *     EnvironmentProfile,
     *     string,
     *     bool,
     *     bool
     * }>
     */
    public static function profileProvider(): iterable {
        yield 'development' => [EnvironmentProfile::DEVELOPMENT, 'DEBUG', true, true];

        yield 'test' => [EnvironmentProfile::TEST, 'ERROR', false, false];

        yield 'benchmark' => [EnvironmentProfile::BENCHMARK, 'ERROR', false, false];

        yield 'private' => [EnvironmentProfile::PRIVATE, 'INFO', false, true];

        yield 'production' => [EnvironmentProfile::PRODUCTION, 'INFO', false, true];
    }

    /**
     * Verify the effective logging policy of one provisioned profile.
     *
     * @param EnvironmentProfile $profile Environment under test.
     * @param string $expectedLevel Approved minimum logging level.
     * @param bool $debugAllowed Whether DEBUG records are permitted.
     * @param bool $infoAllowed Whether INFO records are permitted.
     * @return void
     */
    #[DataProvider('profileProvider')]
    public function testProvisionedProfileLogging(
        EnvironmentProfile $profile,
        string $expectedLevel,
        bool $debugAllowed,
        bool $infoAllowed,
    ): void {
        $application = $this->provisionFixture($profile);

        $guard = ConfigurationGuard::inspect($application, $profile);

        $config = $guard->load();

        self::assertSame($profile->value, $config->getEnvironment());

        self::assertSame($expectedLevel, $config->getLog('level'));

        self::assertSame('apivoid', $config->getLog('name'));

        self::assertSame(10, $config->getLog('max_file_size'));

        self::assertSame(3, $config->getLog('max_num_files'));

        self::assertSame('UTC', $config->getTimezone());

        date_default_timezone_set($config->getTimezone());

        $core = new OCore();

        $core->config = $config;

        $GLOBALS['core'] = $core;

        $logDirectory = $config->getDir('ofw_logs');

        self::assertIsString($logDirectory);

        $logPath = $logDirectory . 'apivoid.log';
        $lockPath = $logPath . '.lock';

        self::assertFileDoesNotExist($logPath);
        self::assertFileDoesNotExist($lockPath);

        $log = new OLog('LoggingProfileProbe');

        // Verify application diagnostics under the native profile policy.
        self::assertSame(
            $debugAllowed,
            DiagnosticLogger::record(DiagnosticEvent::CliBootstrapCompleted),
        );

        // Verify all relevant native logging levels.
        self::assertSame($debugAllowed, $log->debug('PROFILE_PROBE_DEBUG'));

        self::assertSame($infoAllowed, $log->info('PROFILE_PROBE_INFO'));

        if (!$debugAllowed && !$infoAllowed) {
            self::assertFileDoesNotExist($logPath);
            self::assertFileDoesNotExist($lockPath);
        }

        self::assertTrue($log->error('PROFILE_PROBE_ERROR'));

        clearstatcache(true);

        self::assertFileExists($logPath);
        self::assertFileExists($lockPath);

        $initialLockStat = stat($lockPath);

        self::assertIsArray($initialLockStat);

        // Verify structured correlation at ERROR level in every profile.
        self::assertTrue(
            DiagnosticLogger::record(DiagnosticEvent::HttpResponseFailed, self::REQUEST_ID),
        );

        clearstatcache(true);

        $finalLockStat = stat($lockPath);

        self::assertIsArray($finalLockStat);

        self::assertSame($initialLockStat['dev'], $finalLockStat['dev']);

        self::assertSame($initialLockStat['ino'], $finalLockStat['ino']);

        self::assertSame(1, $finalLockStat['nlink']);

        self::assertSame(0700, fileperms(rtrim($logDirectory, '/')) & 0777);

        self::assertSame(0600, fileperms($logPath) & 0777);

        self::assertSame(0600, fileperms($lockPath) & 0777);

        self::assertSame(posix_geteuid(), fileowner($logPath));

        self::assertSame(posix_geteuid(), fileowner($lockPath));

        $lines = file($logPath, FILE_IGNORE_NEW_LINES);

        self::assertIsArray($lines);

        $expectedCount = 2;

        if ($debugAllowed) {
            $expectedCount += 2;
        }

        if ($infoAllowed) {
            $expectedCount++;
        }

        self::assertCount($expectedCount, $lines);

        $content = implode("\n", $lines);

        if ($debugAllowed) {
            self::assertStringContainsString('APIVOID_CLI_BOOTSTRAP_COMPLETED', $content);

            self::assertStringContainsString('PROFILE_PROBE_DEBUG', $content);
        } else {
            self::assertStringNotContainsString('APIVOID_CLI_BOOTSTRAP_COMPLETED', $content);

            self::assertStringNotContainsString('PROFILE_PROBE_DEBUG', $content);
        }

        if ($infoAllowed) {
            self::assertStringContainsString('PROFILE_PROBE_INFO', $content);
        } else {
            self::assertStringNotContainsString('PROFILE_PROBE_INFO', $content);
        }

        self::assertStringContainsString('PROFILE_PROBE_ERROR', $content);

        $lastLine = $lines[count($lines) - 1];

        self::assertStringContainsString('[ERROR] - [ApiVoid]', $lastLine);

        $position = strpos($lastLine, ' - {');

        self::assertNotFalse($position);

        $record = json_decode(substr($lastLine, $position + 3), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($record);

        self::assertSame(['event', 'occurred_at', 'request_id'], array_keys($record));

        self::assertSame('APIVOID_HTTP_RESPONSE_FAILED', $record['event']);

        self::assertSame(self::REQUEST_ID, $record['request_id']);

        self::assertMatchesRegularExpression(
            '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/',
            $record['occurred_at'],
        );
    }

    /**
     * Provision a synthetic application using the real provisioning tool
     * and committed environment templates.
     *
     * @param EnvironmentProfile $profile Environment to provision.
     * @return string Synthetic application root.
     */
    private function provisionFixture(EnvironmentProfile $profile): string {
        self::assertNotNull($this->fixtureRoot);

        $sourceRoot = dirname(__DIR__, 3);

        $application = $this->fixtureRoot . '/application';
        $data = $this->fixtureRoot . '/data';

        self::assertTrue(mkdir($application . '/src/Config', 0700, true));

        self::assertTrue(mkdir($application . '/scripts', 0700));

        $files = [
            'scripts/provision-config.php',
            'src/Config/EnvironmentProfile.php',
            'src/Config/Config.example.json',
            'src/Config/Config_' . $profile->value . '.example.json',
        ];

        foreach ($files as $file) {
            self::assertTrue(copy($sourceRoot . '/' . $file, $application . '/' . $file));
        }

        $process = proc_open(
            [PHP_BINARY, $application . '/scripts/provision-config.php', $profile->value, $data],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $application,
        );

        self::assertIsResource($process);

        fclose($pipes[0]);

        try {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);

            $status = proc_close($process);
        }

        self::assertSame(0, $status);
        self::assertSame('', $error);
        self::assertIsString($output);

        self::assertStringContainsString('Provisioning completed.', $output);

        return $application;
    }
}
