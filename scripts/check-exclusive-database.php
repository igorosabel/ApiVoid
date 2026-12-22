<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructiveOperation;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseTestExecution;
use Osumi\OsumiFramework\ORM\ODB;
use Osumi\OsumiFramework\Core\OCore;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

umask(0077);

/**
 * Verify that an inactive execution context cannot provide
 * a database connection.
 *
 * @param DatabaseTestExecution $execution Completed execution context.
 * @param DatabaseDestructiveOperation $operation Authorized operation.
 * @return void
 */
function assertInactiveExecution(
    DatabaseTestExecution $execution,
    DatabaseDestructiveOperation $operation,
): void {
    try {
        $execution->getConnection($operation);
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() === 'DATABASE_TEST_EXECUTION_INACTIVE') {
            return;
        }

        throw $exception;
    }

    throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_CONTEXT_REUSED');
}

/**
 * Verify that an execution context cannot authorize
 * a different destructive operation.
 *
 * @param DatabaseTestExecution $execution Active execution context.
 * @param DatabaseDestructiveOperation $operation Authorized operation.
 * @return void
 */
function assertOperationMismatch(
    DatabaseTestExecution $execution,
    DatabaseDestructiveOperation $operation,
): void {
    $otherOperation = match ($operation) {
        DatabaseDestructiveOperation::FIXTURE_CLEANUP => DatabaseDestructiveOperation::SCHEMA_TEST,

        DatabaseDestructiveOperation::SCHEMA_TEST => DatabaseDestructiveOperation::FIXTURE_CLEANUP,
    };

    try {
        $execution->getConnection($otherOperation);
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() === 'DATABASE_TEST_EXECUTION_OPERATION_MISMATCH') {
            return;
        }

        throw $exception;
    }

    throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_OPERATION_ACCEPTED');
}

/**
 * Verify that the execution context cannot be serialized.
 *
 * @param DatabaseTestExecution $execution Active execution context.
 * @return void
 */
function assertSerializationRejected(DatabaseTestExecution $execution): void {
    try {
        serialize($execution);
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() === 'DATABASE_TEST_EXECUTION_SERIALIZATION_FORBIDDEN') {
            return;
        }

        throw $exception;
    }

    throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_SERIALIZATION_ACCEPTED');
}

if ($argc !== 5) {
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

    $mode = $argv[4];

    if (
        $profile === null ||
        $role === null ||
        $operation === null ||
        !in_array(
            $mode,
            ['success', 'callback-failure', 'active-transaction', 'session-drift'],
            true,
        )
    ) {
        fwrite(STDERR, 'ERROR: INVALID_ARGUMENTS' . PHP_EOL);

        exit(1);
    }

    $expectedFailure = match ($mode) {
        'success' => null,

        'callback-failure' => 'DATABASE_TEST_EXECUTION_PROBE_CALLBACK_FAILURE',

        'active-transaction' => 'DATABASE_TEST_EXECUTION_TRANSACTION_ACTIVE',

        'session-drift' => 'DATABASE_SESSION_TIMEZONE_INVALID',
    };

    $callbackExecuted = false;

    $capturedExecution = null;

    $observedFailure = null;

    try {
        DatabaseTestExecution::run($applicationRoot, $profile, $role, $operation, function (
            DatabaseTestExecution $execution,
        ) use ($operation, $mode, &$callbackExecuted, &$capturedExecution): void {
            $callbackExecuted = true;

            $capturedExecution = $execution;

            $pdo = $execution->getConnection($operation);

            if ($pdo !== ODB::getInstance()) {
                throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_CONNECTION_MISMATCH');
            }

            assertOperationMismatch($execution, $operation);

            assertSerializationRejected($execution);

            if ($execution->getConnection($operation) !== $pdo) {
                throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_CONNECTION_MISMATCH');
            }

            if ($mode === 'callback-failure') {
                throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_CALLBACK_FAILURE');
            }

            if ($mode === 'session-drift') {
                if ($pdo->exec("SET SESSION time_zone = '+01:00'") === false) {
                    throw new RuntimeException(
                        'DATABASE_TEST_EXECUTION_PROBE_SESSION_CHANGE_FAILED',
                    );
                }

                // Deliberately leave the session in an invalid state.
                // The final execution validation must reject it.
                return;
            }

            if (!$pdo->beginTransaction()) {
                throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_TRANSACTION_FAILED');
            }

            if ($execution->getConnection($operation) !== $pdo) {
                throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_CONNECTION_MISMATCH');
            }

            if ($mode === 'active-transaction') {
                // Deliberately leave an empty transaction active.
                // The execution context must roll it back and fail.
                return;
            }

            if ($mode === 'session-drift') {
                echo 'PASS: Unexpected session change rejected' . PHP_EOL;
            }

            if (!$pdo->rollBack()) {
                throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_TRANSACTION_FAILED');
            }

            if ($pdo->inTransaction()) {
                throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_TRANSACTION_FAILED');
            }
        });
    } catch (RuntimeException $exception) {
        if ($expectedFailure === null || $exception->getMessage() !== $expectedFailure) {
            throw $exception;
        }

        $observedFailure = $exception->getMessage();
    }

    if (!$callbackExecuted) {
        throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_CALLBACK_NOT_EXECUTED');
    }

    if ($observedFailure !== $expectedFailure) {
        throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_FAILURE_MISMATCH');
    }

    if (!($capturedExecution instanceof DatabaseTestExecution)) {
        throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_CONTEXT_MISSING');
    }

    assertInactiveExecution($capturedExecution, $operation);

    $core = $GLOBALS['core'] ?? null;

    if (!($core instanceof OCore) || $core->db_container !== null) {
        throw new RuntimeException('DATABASE_TEST_EXECUTION_PROBE_CONTAINER_NOT_CLOSED');
    }

    echo 'Profile: ' . $profile->value . PHP_EOL;
    echo 'Role: ' . $role->value . PHP_EOL;
    echo 'Operation: ' . $operation->value . PHP_EOL;
    echo 'Mode: ' . $mode . PHP_EOL;

    echo 'PASS: Protected callback executed' . PHP_EOL;
    echo 'PASS: Native ODB connection reused' . PHP_EOL;
    echo 'PASS: Operation mismatch rejected' . PHP_EOL;
    echo 'PASS: Context serialization rejected' . PHP_EOL;

    if ($mode === 'success') {
        echo 'PASS: Normal execution completed' . PHP_EOL;
    }

    if ($mode === 'callback-failure') {
        echo 'PASS: Callback failure propagated' . PHP_EOL;
    }

    if ($mode === 'active-transaction') {
        echo 'PASS: Abandoned transaction rejected' . PHP_EOL;
    }

    echo 'PASS: Exclusive lock released' . PHP_EOL;
    echo 'PASS: Completed context invalidated' . PHP_EOL;
    echo 'PASS: Native database container removed' . PHP_EOL;

    echo 'Exclusive database execution: OK' . PHP_EOL;
} catch (Throwable $exception) {
    $message = $exception->getMessage();

    if (
        !($exception instanceof RuntimeException) ||
        preg_match('/\A(?:DATABASE|CONFIG|BOOTSTRAP)_[A-Z0-9_]+\z/', $message) !== 1
    ) {
        $message = 'DATABASE_TEST_EXECUTION_PROBE_FAILED';
    }

    fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);

    exit(1);
}
