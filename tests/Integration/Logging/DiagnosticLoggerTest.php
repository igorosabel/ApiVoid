<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Integration\Logging;

use Osumi\OsumiFramework\App\Infrastructure\Logging\DiagnosticEvent;
use Osumi\OsumiFramework\App\Infrastructure\Logging\DiagnosticLogger;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OCore;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Integration tests for sanitized application diagnostics and native OLog.
 */
final class DiagnosticLoggerTest extends TestCase {
    private const REQUEST_ID = '8b28fd17-3c89-4fde-a607-895a774f6b8c';

    private ?string $fixtureRoot = null;

    private mixed $previousCore = null;

    private int $previousUmask;

    private string $previousTimezone;

    /**
     * Initialize a private and independent native OLog fixture.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $this->previousCore = $GLOBALS['core'] ?? null;
        $this->previousUmask = umask(0077);
        $this->previousTimezone = date_default_timezone_get();

        date_default_timezone_set('UTC');

        $temporaryRoot = realpath(sys_get_temp_dir());

        self::assertIsString($temporaryRoot);

        $path = $temporaryRoot . '/apivoid-diagnostics-' . bin2hex(random_bytes(16));

        self::assertTrue(mkdir($path, 0700));

        $this->fixtureRoot = $path;

        self::assertTrue(mkdir($path . '/logs', 0700));

        $core = new OCore();

        $core->config = new OConfig($path . '/');

        $core->config->setDir('ofw', $path . '/');
        $core->config->setDir('ofw_logs', $path . '/logs/');

        $core->config->setLog('name', 'diagnostic-test');
        $core->config->setLog('level', 'DEBUG');
        $core->config->setLog('max_file_size', 1);
        $core->config->setLog('max_num_files', 3);

        $GLOBALS['core'] = $core;
    }

    /**
     * Restore process state and remove only the temporary fixture.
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
     * Return the expected native log file path.
     *
     * @return string Fixture log file path.
     */
    private function logPath(): string {
        return $this->fixtureRoot . '/logs/diagnostic-test.log';
    }

    /**
     * Read the single expected structured diagnostic record.
     *
     * @param string $level Expected native logging level.
     * @return array Decoded diagnostic record.
     */
    private function readEntry(string $level): array {
        $lines = file($this->logPath(), FILE_IGNORE_NEW_LINES);

        self::assertIsArray($lines);
        self::assertCount(1, $lines);

        $line = $lines[0];

        self::assertStringContainsString('[' . $level . '] - [ApiVoid]', $line);

        $position = strpos($line, ' - {');

        self::assertNotFalse($position);

        $record = json_decode(substr($line, $position + 3), true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($record);

        self::assertMatchesRegularExpression(
            '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z\z/',
            $record['occurred_at'],
        );

        return $record;
    }

    /**
     * Verify a permitted debug event.
     *
     * @return void
     */
    public function testDebugEventIsWritten(): void {
        self::assertTrue(DiagnosticLogger::record(DiagnosticEvent::CliBootstrapCompleted));

        $record = $this->readEntry('DEBUG');

        self::assertSame('APIVOID_CLI_BOOTSTRAP_COMPLETED', $record['event']);

        self::assertSame(['event', 'occurred_at'], array_keys($record));
    }

    /**
     * Verify a CLI error event without arbitrary context.
     *
     * @return void
     */
    public function testCliErrorEventIsWritten(): void {
        self::assertTrue(DiagnosticLogger::record(DiagnosticEvent::CliCommandFailed));

        $record = $this->readEntry('ERROR');

        self::assertSame('APIVOID_CLI_COMMAND_FAILED', $record['event']);

        self::assertSame(['event', 'occurred_at'], array_keys($record));
    }

    /**
     * Verify correlation of an authorized HTTP error.
     *
     * @return void
     */
    public function testHttpEventIncludesRequestId(): void {
        self::assertTrue(
            DiagnosticLogger::record(DiagnosticEvent::HttpResponseFailed, self::REQUEST_ID),
        );

        $record = $this->readEntry('ERROR');

        self::assertSame('APIVOID_HTTP_RESPONSE_FAILED', $record['event']);

        self::assertSame(self::REQUEST_ID, $record['request_id']);

        self::assertSame(['event', 'occurred_at', 'request_id'], array_keys($record));
    }

    /**
     * Verify an HTTP failure before request identity generation.
     *
     * @return void
     */
    public function testHttpEventWithoutRequestId(): void {
        self::assertTrue(DiagnosticLogger::record(DiagnosticEvent::HttpResponseFailed));

        $record = $this->readEntry('ERROR');

        self::assertArrayNotHasKey('request_id', $record);
    }

    /**
     * Verify that malformed or injected request IDs are rejected.
     *
     * @return void
     */
    public function testInvalidRequestIdsAreRejected(): void {
        $invalidIds = [
            '',
            'not-a-uuid',
            '../private',
            "synthetic-token\nFORGED_LOG_ENTRY",
            self::REQUEST_ID . "\n",
            '8b28fd17-3c89-1fde-a607-895a774f6b8c',
            '8b28fd17-3c89-4fde-7607-895a774f6b8c',
            strtoupper(self::REQUEST_ID),
        ];

        foreach ($invalidIds as $requestId) {
            self::assertFalse(
                DiagnosticLogger::record(DiagnosticEvent::HttpResponseFailed, $requestId),
            );
        }

        self::assertFileDoesNotExist($this->logPath());
    }

    /**
     * Verify that CLI events reject unrelated request identifiers.
     *
     * @return void
     */
    public function testCliEventRejectsRequestId(): void {
        self::assertFalse(
            DiagnosticLogger::record(DiagnosticEvent::CliCommandFailed, self::REQUEST_ID),
        );

        self::assertFileDoesNotExist($this->logPath());
    }

    /**
     * Verify that native OLog filtering is preserved.
     *
     * @return void
     */
    public function testNativeLogLevelFiltering(): void {
        $GLOBALS['core']->config->setLog('level', 'INFO');

        self::assertFalse(DiagnosticLogger::record(DiagnosticEvent::CliBootstrapCompleted));

        self::assertFileDoesNotExist($this->logPath());

        self::assertTrue(DiagnosticLogger::record(DiagnosticEvent::CliCommandFailed));

        $record = $this->readEntry('ERROR');

        self::assertSame('APIVOID_CLI_COMMAND_FAILED', $record['event']);
    }

    /**
     * Verify safe handling of native OLog filesystem failures.
     *
     * @return void
     */
    public function testFilesystemFailureIsContained(): void {
        // A directory at the lock path prevents native lock file opening.
        self::assertTrue(mkdir($this->logPath() . '.lock', 0700));

        $externalWarnings = 0;

        set_error_handler(static function (int $severity) use (&$externalWarnings): bool {
            $externalWarnings++;

            return true;
        });

        try {
            self::assertFalse(DiagnosticLogger::record(DiagnosticEvent::CliCommandFailed));

            self::assertSame(0, $externalWarnings);

            // Verify that the previous handler was restored.
            trigger_error('Synthetic handler restoration probe', E_USER_WARNING);

            self::assertSame(1, $externalWarnings);
        } finally {
            restore_error_handler();
        }

        self::assertFileDoesNotExist($this->logPath());
    }

    /**
     * Verify safe diagnostic failure without an initialized core.
     *
     * @return void
     */
    public function testMissingFrameworkCoreIsContained(): void {
        $GLOBALS['core'] = null;

        self::assertFalse(DiagnosticLogger::record(DiagnosticEvent::CliCommandFailed));

        self::assertFileDoesNotExist($this->logPath());
    }
}
