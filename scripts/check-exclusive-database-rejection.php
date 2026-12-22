<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructiveOperation;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseTestExecution;
use Osumi\OsumiFramework\Core\OCore;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

umask(0077);

if ($argc !== 4) {
    fwrite(STDERR, 'ERROR: INVALID_ARGUMENTS' . PHP_EOL);

    exit(1);
}

try {
    $applicationRoot = realpath(dirname(__DIR__));

    if ($applicationRoot === false) {
        throw new RuntimeException('BOOTSTRAP_APPLICATION_ROOT_INVALID');
    }

    require_once $applicationRoot . '/vendor/autoload.php';

    $profile = EnvironmentProfile::tryFrom($argv[1]);

    $role = DatabaseRole::tryFrom($argv[2]);

    $operation = DatabaseDestructiveOperation::tryFrom($argv[3]);

    if ($profile === null || $role === null || $operation === null) {
        fwrite(STDERR, 'ERROR: INVALID_ARGUMENTS' . PHP_EOL);

        exit(1);
    }

    $callbackExecuted = false;

    $failure = null;

    try {
        DatabaseTestExecution::run($applicationRoot, $profile, $role, $operation, function (
            DatabaseTestExecution $execution,
        ) use (&$callbackExecuted): void {
            $callbackExecuted = true;

            throw new RuntimeException('DATABASE_TEST_EXECUTION_REJECTION_CALLBACK_EXECUTED');
        });
    } catch (RuntimeException $exception) {
        $failure = $exception;
    }

    if ($callbackExecuted) {
        throw new RuntimeException('DATABASE_TEST_EXECUTION_REJECTION_CALLBACK_EXECUTED');
    }

    if ($failure === null) {
        throw new RuntimeException('DATABASE_TEST_EXECUTION_REJECTION_UNEXPECTED_SUCCESS');
    }

    $core = $GLOBALS['core'] ?? null;

    if ($core !== null) {
        if (!($core instanceof OCore) || $core->db_container !== null) {
            throw new RuntimeException('DATABASE_TEST_EXECUTION_REJECTION_CONTAINER_ACTIVE');
        }
    }

    if (
        $failure->getMessage() === 'DATABASE_TEST_EXECUTION_LOCK_BUSY' &&
        !($core instanceof OCore)
    ) {
        throw new RuntimeException('DATABASE_TEST_EXECUTION_REJECTION_CORE_MISSING');
    }

    throw $failure;
} catch (Throwable $exception) {
    $message = $exception->getMessage();

    if (
        !($exception instanceof RuntimeException) ||
        preg_match('/\A(?:DATABASE|CONFIG|BOOTSTRAP)_[A-Z0-9_]+\z/', $message) !== 1
    ) {
        $message = 'DATABASE_TEST_EXECUTION_REJECTION_FAILED';
    }

    fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);

    exit(1);
}
