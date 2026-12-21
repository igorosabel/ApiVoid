<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Osumi\OsumiFramework\Core\OConfig;
use Osumi\OsumiFramework\Core\OCore;
use Osumi\OsumiFramework\Log\OLog;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');

error_reporting(E_ALL);

umask(0077);

if ($argc !== 5) {
    fwrite(STDERR, 'ERROR: INVALID_PROBE_ARGUMENTS' . PHP_EOL);

    exit(1);
}

try {
    require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

    if (posix_geteuid() === 0) {
        throw new RuntimeException('PROBE_ROOT_FORBIDDEN');
    }

    $fixtureRoot = realpath($argv[1]);

    if (
        $fixtureRoot === false ||
        $fixtureRoot !== $argv[1] ||
        !str_starts_with(basename(dirname($fixtureRoot)), 'apivoid-olog-') ||
        !in_array(
            basename($fixtureRoot),
            ['serial', 'cold', 'rotation-1', 'rotation-2', 'rotation-3'],
            true,
        )
    ) {
        throw new RuntimeException('PROBE_FIXTURE_INVALID');
    }

    $workerId = filter_var($argv[2], FILTER_VALIDATE_INT);

    $count = filter_var($argv[3], FILTER_VALIDATE_INT);

    $payloadSize = filter_var($argv[4], FILTER_VALIDATE_INT);

    if (
        $workerId === false ||
        $workerId < 0 ||
        $workerId > 4 ||
        $count === false ||
        $count < 1 ||
        $count > 128 ||
        $payloadSize === false ||
        $payloadSize < 1 ||
        $payloadSize > 8192
    ) {
        throw new RuntimeException('PROBE_PARAMETERS_INVALID');
    }

    $logDirectory = $fixtureRoot . '/logs';

    foreach ([dirname($fixtureRoot), $fixtureRoot, $logDirectory] as $directory) {
        if (
            !is_dir($directory) ||
            realpath($directory) !== $directory ||
            fileowner($directory) !== posix_geteuid() ||
            (fileperms($directory) & 07777) !== 0700
        ) {
            throw new RuntimeException('PROBE_DIRECTORY_INVALID');
        }
    }

    date_default_timezone_set('UTC');

    // Load native OConfig against the synthetic application root.
    $core = new OCore();

    $core->config = new OConfig($fixtureRoot . '/');

    $core->config->setDir('ofw', $fixtureRoot . '/');

    $core->config->setDir('ofw_logs', $logDirectory . '/');

    $core->config->setLog('name', 'olog-probe');
    $core->config->setLog('level', 'DEBUG');
    $core->config->setLog('max_file_size', 1);
    $core->config->setLog('max_num_files', 3);

    $log = new OLog('OLogProbe');

    // Notify the controller that this writer is ready.
    $readyPath = $fixtureRoot . '/ready-' . $workerId;

    if (file_put_contents($readyPath, 'ready') === false) {
        throw new RuntimeException('PROBE_READY_FAILED');
    }

    $gatePath = $fixtureRoot . '/start';
    $deadline = hrtime(true) + 15000000000;

    // Wait until all writers are initialized.
    while (true) {
        clearstatcache(true, $gatePath);

        if (is_file($gatePath)) {
            break;
        }

        if (hrtime(true) >= $deadline) {
            throw new RuntimeException('PROBE_START_TIMEOUT');
        }

        usleep(1000);
    }

    $payload = str_repeat(chr(65 + $workerId), $payloadSize);

    $accepted = 0;
    $rejected = 0;
    $warnings = 0;
    $exceptions = 0;

    set_error_handler(static function (int $severity) use (&$warnings): bool {
        if ((error_reporting() & $severity) !== 0) {
            $warnings++;
        }

        return true;
    });

    try {
        for ($sequence = 1; $sequence <= $count; $sequence++) {
            $message = sprintf(
                'VOID-OLOG-PROBE worker=%d seq=%d payload=%s',
                $workerId,
                $sequence,
                $payload,
            );

            try {
                if ($log->info($message)) {
                    $accepted++;
                } else {
                    $rejected++;
                }
            } catch (Throwable) {
                $exceptions++;
            }
        }
    } finally {
        restore_error_handler();
    }

    echo json_encode(
        [
            'version' => InstalledVersions::getPrettyVersion('osumionline/framework'),
            'worker' => $workerId,
            'attempted' => $count,
            'accepted' => $accepted,
            'rejected' => $rejected,
            'warnings' => $warnings,
            'exceptions' => $exceptions,
        ],
        JSON_THROW_ON_ERROR,
    );

    echo PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, 'ERROR: OLOG_PROBE_WRITER_FAILED' . PHP_EOL);

    exit(1);
}
