<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Unit\Infrastructure\Database;

use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseTestLock;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests the exclusive MariaDB test schema lock.
 *
 * No real database connection is required.
 */
final class DatabaseTestLockTest extends TestCase {
    /**
     * Provide both authorized database execution identities.
     *
     * @return iterable Authorized database users.
     */
    public static function userProvider(): iterable {
        yield 'application' => ['void_test_app@localhost'];

        yield 'migration' => ['void_test_migrate@localhost'];
    }

    /**
     * Verify acquisition, ownership and successful release.
     *
     * @param string $user Effective database user.
     * @return void
     */
    #[DataProvider('userProvider')]
    public function testCompleteLifecycle(string $user): void {
        $pdo = $this->createConnection([
            ['IS_USED_LOCK', self::state(null, user: $user)],
            ['GET_LOCK(?, 0)', [['lock_result' => 1]]],
            ['IS_USED_LOCK', self::state(42, user: $user)],
            ['IS_USED_LOCK', self::state(42, user: $user)],
            ['IS_USED_LOCK', self::state(42, user: $user)],
            ['RELEASE_LOCK', [['lock_result' => '1']]],
            ['IS_USED_LOCK', self::state(99, user: $user)],
        ]);

        $lock = DatabaseTestLock::tryAcquire($pdo);

        self::assertInstanceOf(DatabaseTestLock::class, $lock);

        $lock->assertHeld($pdo);

        $lock->release();

        // A successfully released lock can be released again
        // without executing any additional database statements.
        $lock->release();

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_TEST_LOCK_INACTIVE');

        $lock->assertHeld($pdo);
    }

    /**
     * Verify that another holder causes an immediate rejection
     * without throwing a database failure.
     *
     * @return void
     */
    public function testContention(): void {
        $pdo = $this->createConnection([
            ['IS_USED_LOCK', self::state(99)],
            ['GET_LOCK(?, 0)', [['lock_result' => '0']]],
            ['IS_USED_LOCK', self::state(99)],
        ]);

        self::assertNull(DatabaseTestLock::tryAcquire($pdo));
    }

    /**
     * Provide invalid acquisition conditions.
     *
     * @return iterable Acquisition states and expected diagnostics.
     */
    public static function invalidAcquisitionProvider(): iterable {
        yield 'development target' => [
            [['IS_USED_LOCK', self::state(null, database: 'void_dev')]],
            'DATABASE_TEST_LOCK_TARGET_INVALID',
        ];

        yield 'unauthorized user' => [
            [['IS_USED_LOCK', self::state(null, user: 'root@localhost')]],
            'DATABASE_TEST_LOCK_TARGET_INVALID',
        ];

        yield 'recursive acquisition' => [
            [['IS_USED_LOCK', self::state(42)]],
            'DATABASE_TEST_LOCK_ALREADY_HELD',
        ];

        $missingOwner = self::state(null);

        unset($missingOwner[0]['owner_id']);

        yield 'missing owner field' => [
            [['IS_USED_LOCK', $missingOwner]],
            'DATABASE_TEST_LOCK_RESULT_INVALID',
        ];

        yield 'native null result' => [
            [['IS_USED_LOCK', self::state(null)], ['GET_LOCK(?, 0)', [['lock_result' => null]]]],
            'DATABASE_TEST_LOCK_RESULT_INVALID',
        ];

        yield 'unexpected native result' => [
            [['IS_USED_LOCK', self::state(null)], ['GET_LOCK(?, 0)', [['lock_result' => 2]]]],
            'DATABASE_TEST_LOCK_RESULT_INVALID',
        ];

        yield 'connection changed during acquisition' => [
            [
                ['IS_USED_LOCK', self::state(null)],
                ['GET_LOCK(?, 0)', [['lock_result' => 1]]],
                ['IS_USED_LOCK', self::state(43, connectionId: 43)],
            ],
            'DATABASE_TEST_LOCK_CONNECTION_MISMATCH',
        ];

        yield 'ownership lost during acquisition' => [
            [
                ['IS_USED_LOCK', self::state(null)],
                ['GET_LOCK(?, 0)', [['lock_result' => 1]]],
                ['IS_USED_LOCK', self::state(99)],
            ],
            'DATABASE_TEST_LOCK_OWNERSHIP_LOST',
        ];

        yield 'inconsistent contention result' => [
            [
                ['IS_USED_LOCK', self::state(99)],
                ['GET_LOCK(?, 0)', [['lock_result' => 0]]],
                ['IS_USED_LOCK', self::state(42)],
            ],
            'DATABASE_TEST_LOCK_RESULT_INVALID',
        ];
    }

    /**
     * Verify that invalid acquisition conditions never return a lock.
     *
     * @param array $steps Expected database statements and results.
     * @param string $expected Expected diagnostic code.
     * @return void
     */
    #[DataProvider('invalidAcquisitionProvider')]
    public function testInvalidAcquisition(array $steps, string $expected): void {
        $pdo = $this->createConnection($steps);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expected);

        DatabaseTestLock::tryAcquire($pdo);
    }

    /**
     * Verify that losing ownership invalidates the lock object.
     *
     * @return void
     */
    public function testOwnershipLost(): void {
        $pdo = $this->createConnection([
            ['IS_USED_LOCK', self::state(null)],
            ['GET_LOCK(?, 0)', [['lock_result' => 1]]],
            ['IS_USED_LOCK', self::state(42)],
            ['IS_USED_LOCK', self::state(99)],
        ]);

        $lock = DatabaseTestLock::tryAcquire($pdo);

        self::assertInstanceOf(DatabaseTestLock::class, $lock);

        try {
            $lock->assertHeld($pdo);
            self::fail('Lost ownership was not detected.');
        } catch (RuntimeException $exception) {
            self::assertSame('DATABASE_TEST_LOCK_OWNERSHIP_LOST', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_TEST_LOCK_INACTIVE');

        $lock->release();
    }

    /**
     * Verify that another PDO object cannot be used to protect
     * operations through the original lock.
     *
     * @return void
     */
    public function testDifferentConnectionRejected(): void {
        $pdo = $this->createConnection([
            ['IS_USED_LOCK', self::state(null)],
            ['GET_LOCK(?, 0)', [['lock_result' => 1]]],
            ['IS_USED_LOCK', self::state(42)],
        ]);

        $other = $this->createConnection([]);

        $lock = DatabaseTestLock::tryAcquire($pdo);

        self::assertInstanceOf(DatabaseTestLock::class, $lock);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DATABASE_TEST_LOCK_CONNECTION_MISMATCH');

        $lock->assertHeld($other);
    }

    /**
     * Provide unsuccessful or unconfirmed lock releases.
     *
     * @return iterable Release results and expected diagnostics.
     */
    public static function invalidReleaseProvider(): iterable {
        yield 'release returned zero' => [
            [['RELEASE_LOCK', [['lock_result' => 0]]]],
            'DATABASE_TEST_LOCK_RELEASE_FAILED',
        ];

        yield 'release returned null' => [
            [['RELEASE_LOCK', [['lock_result' => null]]]],
            'DATABASE_TEST_LOCK_RESULT_INVALID',
        ];

        yield 'connection remains owner' => [
            [['RELEASE_LOCK', [['lock_result' => 1]]], ['IS_USED_LOCK', self::state(42)]],
            'DATABASE_TEST_LOCK_RELEASE_UNCONFIRMED',
        ];
    }

    /**
     * Verify that an unsuccessful release invalidates the lock object
     * and cannot be retried through that object.
     *
     * @param array $releaseSteps Expected release statements.
     * @param string $expected Expected diagnostic code.
     * @return void
     */
    #[DataProvider('invalidReleaseProvider')]
    public function testInvalidRelease(array $releaseSteps, string $expected): void {
        $pdo = $this->createConnection([
            ['IS_USED_LOCK', self::state(null)],
            ['GET_LOCK(?, 0)', [['lock_result' => 1]]],
            ['IS_USED_LOCK', self::state(42)],
            ['IS_USED_LOCK', self::state(42)],
            ...$releaseSteps,
        ]);

        $lock = DatabaseTestLock::tryAcquire($pdo);

        self::assertInstanceOf(DatabaseTestLock::class, $lock);

        try {
            $lock->release();
            self::fail('Invalid release was accepted.');
        } catch (RuntimeException $exception) {
            self::assertSame($expected, $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_TEST_LOCK_INACTIVE');

        $lock->release();
    }

    /**
     * Verify that acquisition is prohibited during an active transaction.
     *
     * @return void
     */
    public function testAcquisitionDuringTransaction(): void {
        $pdo = $this->createConnection([], [true]);

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_TEST_LOCK_TRANSACTION_ACTIVE');

        DatabaseTestLock::tryAcquire($pdo);
    }

    /**
     * Verify that release is prohibited during an active transaction.
     *
     * @return void
     */
    public function testReleaseDuringTransaction(): void {
        $pdo = $this->createConnection(
            [
                ['IS_USED_LOCK', self::state(null)],
                ['GET_LOCK(?, 0)', [['lock_result' => 1]]],
                ['IS_USED_LOCK', self::state(42)],
                ['IS_USED_LOCK', self::state(42)],
            ],
            [false, true],
        );

        $lock = DatabaseTestLock::tryAcquire($pdo);

        self::assertInstanceOf(DatabaseTestLock::class, $lock);

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_TEST_LOCK_TRANSACTION_ACTIVE');

        $lock->release();
    }

    /**
     * Verify that native PDO errors are not exposed or chained.
     *
     * @return void
     */
    public function testNativeExceptionSanitized(): void {
        $pdo = $this->createMock(PDO::class);

        $pdo->method('inTransaction')->willReturn(false);

        $pdo->expects($this->once())
            ->method('prepare')
            ->willThrowException(new PDOException('synthetic-sensitive-value'));

        try {
            DatabaseTestLock::tryAcquire($pdo);

            self::fail('Native database failure was accepted.');
        } catch (RuntimeException $exception) {
            self::assertSame('DATABASE_TEST_LOCK_QUERY_FAILED', $exception->getMessage());

            self::assertNull($exception->getPrevious());

            self::assertStringNotContainsString('synthetic-sensitive-value', (string) $exception);
        }
    }

    /**
     * Construct a synthetic MariaDB lock inspection result.
     *
     * @param int|null $owner Current lock owner.
     * @param int $connectionId Current connection identifier.
     * @param string $database Effective database name.
     * @param string $user Effective and authenticated database user.
     * @return array Synthetic result rows.
     */
    private static function state(
        ?int $owner,
        int $connectionId = 42,
        string $database = 'void_test',
        string $user = 'void_test_app@localhost',
    ): array {
        return [
            [
                'connection_id' => $connectionId,
                'database_name' => $database,
                'authenticated_user' => $user,
                'effective_user' => $user,
                'owner_id' => $owner,
            ],
        ];
    }

    /**
     * Construct a synthetic connection with an exact sequence
     * of expected read-only lock statements.
     *
     * @param array $steps Expected statements and results.
     * @param array $transactions Expected transaction state results.
     * @return PDO Mocked database connection.
     */
    private function createConnection(array $steps, array $transactions = [false]): PDO {
        $pdo = $this->createMock(PDO::class);

        if (count($transactions) === 1) {
            $pdo->method('inTransaction')->willReturn($transactions[0]);
        } else {
            $pdo->method('inTransaction')->willReturnOnConsecutiveCalls(...$transactions);
        }

        $pdo->expects($this->never())->method('exec');
        $pdo->expects($this->never())->method('beginTransaction');

        $pdo->expects($this->exactly(count($steps)))
            ->method('prepare')
            ->willReturnCallback(function (string $sql) use (&$steps): PDOStatement {
                [$expected, $rows] = array_shift($steps);

                self::assertStringContainsString($expected, $sql);

                $statement = $this->createMock(PDOStatement::class);

                $statement
                    ->expects($this->once())
                    ->method('execute')
                    ->with(['apivoid.database.exclusive.void_test'])
                    ->willReturn(true);

                $statement
                    ->expects($this->once())
                    ->method('fetchAll')
                    ->with(PDO::FETCH_ASSOC)
                    ->willReturn($rows);

                $statement->expects($this->once())->method('closeCursor')->willReturn(true);

                return $statement;
            });

        return $pdo;
    }
}
