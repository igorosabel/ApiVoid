<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Infrastructure\Database;

use PDO;
use PDOException;
use RuntimeException;

/**
 * Represents an exclusive MariaDB advisory lock for the test schema.
 *
 * The lock belongs to a specific database connection and must be
 * released explicitly before allowing another test execution.
 *
 * Any uncertain acquisition, ownership or release condition requires
 * the caller to discard the affected database connection.
 */
final class DatabaseTestLock {
    public const NAME = 'apivoid.database.exclusive.void_test';

    private bool $usable = true;

    private bool $released = false;

    /**
     * Own a verified MariaDB test schema lock.
     *
     * @param PDO $pdo Original database connection.
     * @param int $connectionId Original MariaDB connection identifier.
     * @param string $effectiveUser Original effective database user.
     */
    private function __construct(
        private readonly PDO $pdo,
        private readonly int $connectionId,
        private readonly string $effectiveUser,
    ) {}

    /**
     * Prevent cloning an object that owns an acquired database lock.
     *
     * @return void
     */
    private function __clone(): void {}

    /**
     * Attempt to acquire the exclusive test schema lock without waiting.
     *
     * The connection must have previously passed the destructive
     * database preflight.
     *
     * @param PDO $pdo Previously validated test database connection.
     * @return self|null Acquired lock or null if occupied.
     */
    public static function tryAcquire(PDO $pdo): ?self {
        self::assertNoTransaction($pdo);

        $before = self::readState($pdo);

        if ($before['owner_id'] === $before['connection_id']) {
            throw new RuntimeException('DATABASE_TEST_LOCK_ALREADY_HELD');
        }

        $result = self::readResult($pdo, 'SELECT GET_LOCK(?, 0) AS lock_result');

        $after = self::readState($pdo);

        self::assertSameSession($after, $before['connection_id'], $before['effective_user']);

        if ($result === 0) {
            if ($after['owner_id'] === $before['connection_id']) {
                throw new RuntimeException('DATABASE_TEST_LOCK_RESULT_INVALID');
            }

            return null;
        }

        if ($after['owner_id'] !== $before['connection_id']) {
            throw new RuntimeException('DATABASE_TEST_LOCK_OWNERSHIP_LOST');
        }

        return new self($pdo, $before['connection_id'], $before['effective_user']);
    }

    /**
     * Verify that the original connection still owns the acquired lock.
     *
     * The supplied connection must be the one that will execute the
     * protected operation.
     *
     * @param PDO $pdo Database connection to be used by the caller.
     * @return void
     */
    public function assertHeld(PDO $pdo): void {
        if (!$this->usable || $this->released) {
            throw new RuntimeException('DATABASE_TEST_LOCK_INACTIVE');
        }

        try {
            if ($pdo !== $this->pdo) {
                throw new RuntimeException('DATABASE_TEST_LOCK_CONNECTION_MISMATCH');
            }

            $state = self::readState($pdo);

            self::assertSameSession($state, $this->connectionId, $this->effectiveUser);

            if ($state['owner_id'] !== $this->connectionId) {
                throw new RuntimeException('DATABASE_TEST_LOCK_OWNERSHIP_LOST');
            }
        } catch (RuntimeException $exception) {
            $this->usable = false;

            throw $exception;
        }
    }

    /**
     * Release the acquired lock explicitly.
     *
     * Repeated calls are safe only after a confirmed successful release.
     * If release cannot be confirmed, the connection must be discarded.
     *
     * @return void
     */
    public function release(): void {
        if ($this->released) {
            return;
        }

        $this->assertHeld($this->pdo);

        // A release attempt is terminal for this object.
        $this->usable = false;

        self::assertNoTransaction($this->pdo);

        $result = self::readResult($this->pdo, 'SELECT RELEASE_LOCK(?) AS lock_result');

        if ($result !== 1) {
            throw new RuntimeException('DATABASE_TEST_LOCK_RELEASE_FAILED');
        }

        $state = self::readState($this->pdo);

        self::assertSameSession($state, $this->connectionId, $this->effectiveUser);

        if ($state['owner_id'] === $this->connectionId) {
            throw new RuntimeException('DATABASE_TEST_LOCK_RELEASE_UNCONFIRMED');
        }

        $this->released = true;
    }

    /**
     * Prevent acquisition or release while a transaction is active.
     *
     * @param PDO $pdo Active database connection.
     * @return void
     */
    private static function assertNoTransaction(PDO $pdo): void {
        try {
            if ($pdo->inTransaction()) {
                throw new RuntimeException('DATABASE_TEST_LOCK_TRANSACTION_ACTIVE');
            }
        } catch (PDOException) {
            throw new RuntimeException('DATABASE_TEST_LOCK_QUERY_FAILED');
        }
    }

    /**
     * Read and validate the effective session and lock ownership.
     *
     * @param PDO $pdo Active database connection.
     * @return array{
     *     connection_id: int,
     *     effective_user: string,
     *     owner_id: int|null
     * } Verified lock state.
     */
    private static function readState(PDO $pdo): array {
        $row = self::readRow(
            $pdo,
            'SELECT
                CONNECTION_ID() AS connection_id,
                DATABASE() AS database_name,
                USER() AS authenticated_user,
                CURRENT_USER() AS effective_user,
                IS_USED_LOCK(?) AS owner_id',
        );

        $user = $row['effective_user'] ?? null;

        if (
            ($row['database_name'] ?? null) !== 'void_test' ||
            !in_array($user, ['void_test_app@localhost', 'void_test_migrate@localhost'], true) ||
            ($row['authenticated_user'] ?? null) !== $user
        ) {
            throw new RuntimeException('DATABASE_TEST_LOCK_TARGET_INVALID');
        }

        if (!array_key_exists('owner_id', $row)) {
            throw new RuntimeException('DATABASE_TEST_LOCK_RESULT_INVALID');
        }

        return [
            'connection_id' => self::readConnectionId($row['connection_id'] ?? null),
            'effective_user' => $user,
            'owner_id' =>
                $row['owner_id'] === null ? null : self::readConnectionId($row['owner_id']),
        ];
    }

    /**
     * Verify that the inspected state belongs to the original session.
     *
     * @param array $state Verified lock state.
     * @param int $connectionId Expected connection identifier.
     * @param string $effectiveUser Expected effective database user.
     * @return void
     */
    private static function assertSameSession(
        array $state,
        int $connectionId,
        string $effectiveUser,
    ): void {
        if (
            $state['connection_id'] !== $connectionId ||
            $state['effective_user'] !== $effectiveUser
        ) {
            throw new RuntimeException('DATABASE_TEST_LOCK_CONNECTION_MISMATCH');
        }
    }

    /**
     * Read a positive MariaDB connection identifier without
     * silently coercing invalid values.
     *
     * @param mixed $value Native MariaDB identifier.
     * @return int Verified connection identifier.
     */
    private static function readConnectionId(mixed $value): int {
        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && (string) (int) $value === $value && (int) $value > 0) {
            return (int) $value;
        }

        throw new RuntimeException('DATABASE_TEST_LOCK_RESULT_INVALID');
    }

    /**
     * Read a native GET_LOCK or RELEASE_LOCK result.
     *
     * Only the exact values zero and one are accepted.
     *
     * @param PDO $pdo Active database connection.
     * @param string $sql Fixed lock statement.
     * @return int Verified lock operation result.
     */
    private static function readResult(PDO $pdo, string $sql): int {
        $row = self::readRow($pdo, $sql);

        return match ($row['lock_result'] ?? null) {
            0, '0' => 0,
            1, '1' => 1,
            default => throw new RuntimeException('DATABASE_TEST_LOCK_RESULT_INVALID'),
        };
    }

    /**
     * Execute a fixed lock statement using the canonical lock name.
     *
     * Native PDO exceptions are not exposed or chained.
     *
     * @param PDO $pdo Active database connection.
     * @param string $sql Fixed lock statement.
     * @return array Single verified result row.
     */
    private static function readRow(PDO $pdo, string $sql): array {
        try {
            $statement = $pdo->prepare($sql);

            if ($statement === false) {
                throw new RuntimeException('DATABASE_TEST_LOCK_QUERY_FAILED');
            }

            try {
                if (!$statement->execute([self::NAME])) {
                    throw new RuntimeException('DATABASE_TEST_LOCK_QUERY_FAILED');
                }

                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            } finally {
                if (!$statement->closeCursor()) {
                    throw new RuntimeException('DATABASE_TEST_LOCK_QUERY_FAILED');
                }
            }
        } catch (PDOException | RuntimeException) {
            throw new RuntimeException('DATABASE_TEST_LOCK_QUERY_FAILED');
        }

        if (count($rows) !== 1 || !is_array($rows[0])) {
            throw new RuntimeException('DATABASE_TEST_LOCK_RESULT_INVALID');
        }

        return $rows[0];
    }
}
