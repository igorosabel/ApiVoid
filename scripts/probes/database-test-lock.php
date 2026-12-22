<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Bootstrap\ApplicationBootstrap;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructiveOperation;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseTestLock;
use Osumi\OsumiFramework\ORM\ODB;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

umask(0077);

/**
 * Validate a native MariaDB connection identifier.
 *
 * @param mixed $value Native MariaDB identifier.
 * @return int Verified positive connection identifier.
 */
function readProbeConnectionId(mixed $value): int {
    if (is_int($value) && $value > 0) {
        return $value;
    }

    if (is_string($value) && (string) (int) $value === $value && (int) $value > 0) {
        return (int) $value;
    }

    throw new RuntimeException('DATABASE_TEST_LOCK_PROBE_CONNECTION_ID_INVALID');
}

/**
 * Publish a structured lock probe event to the coordinating process.
 *
 * @param string $event Probe event name.
 * @param DatabaseRole $role Effective database execution role.
 * @param int $connectionId MariaDB connection identifier.
 * @param int|null $ownerId Observed lock owner when occupied.
 * @return void
 */
function emitLockProbeEvent(
    string $event,
    DatabaseRole $role,
    int $connectionId,
    ?int $ownerId = null,
): void {
    $message = [
        'event' => $event,
        'role' => $role->value,
        'connection_id' => $connectionId,
    ];

    if ($event === 'busy') {
        $message['owner_id'] = $ownerId;
    }

    echo json_encode($message, JSON_THROW_ON_ERROR) . PHP_EOL;

    fflush(STDOUT);
}

/**
 * Verify that recursive acquisition is rejected.
 *
 * @param PDO $pdo Original database connection.
 * @return void
 */
function assertRecursiveAcquisitionRejected(PDO $pdo): void {
    try {
        DatabaseTestLock::tryAcquire($pdo);
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() === 'DATABASE_TEST_LOCK_ALREADY_HELD') {
            return;
        }

        throw $exception;
    }

    throw new RuntimeException('DATABASE_TEST_LOCK_PROBE_RECURSION_ACCEPTED');
}

/**
 * Verify that empty transactions do not release the acquired lock.
 *
 * @param PDO $pdo Original database connection.
 * @param DatabaseTestLock $lock Acquired exclusive lock.
 * @return void
 */
function assertTransactionIndependence(PDO $pdo, DatabaseTestLock $lock): void {
    if (!$pdo->beginTransaction()) {
        throw new RuntimeException('DATABASE_TEST_LOCK_PROBE_TRANSACTION_FAILED');
    }

    $lock->assertHeld(ODB::getInstance());

    if (!$pdo->commit()) {
        throw new RuntimeException('DATABASE_TEST_LOCK_PROBE_TRANSACTION_FAILED');
    }

    $lock->assertHeld(ODB::getInstance());

    if (!$pdo->beginTransaction()) {
        throw new RuntimeException('DATABASE_TEST_LOCK_PROBE_TRANSACTION_FAILED');
    }

    $lock->assertHeld(ODB::getInstance());

    if (!$pdo->rollBack()) {
        throw new RuntimeException('DATABASE_TEST_LOCK_PROBE_TRANSACTION_FAILED');
    }

    $lock->assertHeld(ODB::getInstance());
}

if ($argc !== 5) {
    fwrite(STDERR, 'ERROR: INVALID_ARGUMENTS' . PHP_EOL);

    exit(1);
}

try {
    $applicationRoot = realpath(dirname(__DIR__, 2));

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
        !in_array($mode, ['hold', 'attempt'], true)
    ) {
        fwrite(STDERR, 'ERROR: INVALID_ARGUMENTS' . PHP_EOL);

        exit(1);
    }

    ApplicationBootstrap::initializeDestructiveDatabaseCli(
        $applicationRoot,
        $profile,
        $role,
        $operation,
    );

    $pdo = ODB::getInstance();

    $statement = $pdo->query('SELECT CONNECTION_ID()');

    $connectionId = readProbeConnectionId($statement->fetchColumn());

    $statement->closeCursor();

    $lock = DatabaseTestLock::tryAcquire($pdo);

    if ($lock === null) {
        $statement = $pdo->prepare('SELECT IS_USED_LOCK(?)');

        $statement->execute([DatabaseTestLock::NAME]);

        $owner = $statement->fetchColumn();

        $statement->closeCursor();

        emitLockProbeEvent(
            'busy',
            $role,
            $connectionId,
            $owner === null ? null : readProbeConnectionId($owner),
        );

        exit(0);
    }

    $lock->assertHeld(ODB::getInstance());

    if ($mode === 'attempt') {
        $lock->release();

        emitLockProbeEvent('acquired_released', $role, $connectionId);

        exit(0);
    }

    assertRecursiveAcquisitionRejected($pdo);

    $lock->assertHeld(ODB::getInstance());

    assertTransactionIndependence($pdo, $lock);

    emitLockProbeEvent('held', $role, $connectionId);

    // Wait for the coordinating process to request normal release.
    // The timeout prevents an abandoned probe from holding the lock
    // indefinitely.
    $read = [STDIN];
    $write = null;
    $except = null;

    if (stream_select($read, $write, $except, 45) !== 1 || fgets(STDIN, 64) !== "release\n") {
        throw new RuntimeException('DATABASE_TEST_LOCK_PROBE_RELEASE_COMMAND_INVALID');
    }

    $lock->assertHeld(ODB::getInstance());

    $lock->release();

    emitLockProbeEvent('released', $role, $connectionId);
} catch (Throwable $exception) {
    $message = $exception->getMessage();

    if (
        !($exception instanceof RuntimeException) ||
        preg_match('/\A(?:DATABASE|CONFIG|BOOTSTRAP)_[A-Z0-9_]+\z/', $message) !== 1
    ) {
        $message = 'DATABASE_TEST_LOCK_PROBE_FAILED';
    }

    fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);

    exit(1);
}
