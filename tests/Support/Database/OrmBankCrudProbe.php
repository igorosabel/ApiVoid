<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Support\Database;

use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructiveOperation;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseTestExecution;
use Osumi\OsumiFramework\App\Tests\Fixtures\Database\OrmBank\OrmBankRecord;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Verifies native ORM persistence and diagnoses plural table
 * mapping compatibility against MariaDB.
 *
 * Expected framework incompatibilities are reported separately
 * from successful persistence operations.
 */
final class OrmBankCrudProbe {
    /**
     * Execute the initial ORM persistence compatibility probe.
     *
     * @param DatabaseTestExecution $execution Authorized and locked context.
     * @return void
     */
    public static function run(DatabaseTestExecution $execution): void {
        $operation = DatabaseDestructiveOperation::SCHEMA_TEST;

        $label = "Registro sintético Ω O'Reilly";

        $updatedLabel = 'Updated synthetic record';

        $pdo = $execution->getConnection($operation);

        $record = OrmBankRecord::create([
            'label' => $label,
        ]);

        self::assertCondition($record->id === null, 'ORM_BANK_NEW_RECORD_ID_INVALID');

        self::assertCondition($record->label === $label, 'ORM_BANK_NEW_RECORD_LABEL_INVALID');

        $schema = $record->getModel();

        self::assertCondition(
            ($schema['table_name'] ?? null) === 'orm_bank_records',
            'ORM_BANK_MODEL_TABLE_INVALID',
        );

        self::assertCondition(
            ($schema['primary_key'] ?? null) === ['id'],
            'ORM_BANK_MODEL_PRIMARY_KEY_INVALID',
        );

        self::assertCondition(
            ($schema['created_at'] ?? null) === 'created_at' &&
                ($schema['updated_at'] ?? null) === 'updated_at',
            'ORM_BANK_MODEL_TIMESTAMP_METADATA_INVALID',
        );

        echo 'PASS: Namespaced ORM model instantiated' . PHP_EOL;

        echo 'PASS: Explicit plural table metadata verified' . PHP_EOL;

        echo 'PASS: Model primary key and timestamp metadata verified' . PHP_EOL;

        $pdo = $execution->getConnection($operation);

        self::assertCondition($record->save(), 'ORM_BANK_INSERT_FAILED');

        $id = $record->id;

        self::assertCondition(is_int($id) && $id > 0, 'ORM_BANK_INSERT_ID_INVALID');

        $row = self::readRecord($pdo, $id);

        self::assertCondition(
            $row !== null && $row['id'] === $id && $row['label'] === $label,
            'ORM_BANK_INSERT_PERSISTENCE_INVALID',
        );

        self::assertCondition(
            is_string($row['created_at']) && is_string($row['updated_at']),
            'ORM_BANK_INSERT_TIMESTAMPS_INVALID',
        );

        $createdAt = $row['created_at'];

        echo 'PASS: ORM create() and save() persisted the record' . PHP_EOL;

        echo 'PASS: Auto-increment primary key assigned' . PHP_EOL;

        echo 'PASS: Unicode and quoted text preserved' . PHP_EOL;

        echo 'PASS: PDO independently verified the ORM insert' . PHP_EOL;

        echo 'OBSERVED: Model created_at = ' . $record->created_at . PHP_EOL;

        echo 'OBSERVED: MariaDB created_at = ' . $row['created_at'] . PHP_EOL;

        echo 'OBSERVED: Model updated_at = ' . $record->updated_at . PHP_EOL;

        echo 'OBSERVED: MariaDB updated_at = ' . $row['updated_at'] . PHP_EOL;

        $compatibleReads = 0;

        $probes = [
            'findOne' => static fn(): bool => self::matchesRecord(
                OrmBankRecord::findOne([
                    'id' => $id,
                ]),
                $id,
                $label,
            ),

            'where' => static fn(): bool => self::matchesRecordList(
                OrmBankRecord::where([
                    'id' => $id,
                ]),
                $id,
                $label,
            ),

            'all' => static fn(): bool => self::matchesRecordList(
                OrmBankRecord::all(),
                $id,
                $label,
            ),

            'count' => static fn(): bool => OrmBankRecord::count() === 1,

            'count-filtered' => static fn(): bool => OrmBankRecord::count([
                'id' => $id,
            ]) === 1,
        ];

        foreach ($probes as $name => $probe) {
            $execution->getConnection($operation);

            if (self::probeRead($name, $probe)) {
                $compatibleReads++;
            }
        }

        $pdo = $execution->getConnection($operation);

        $record->label = $updatedLabel;

        self::assertCondition($record->save(), 'ORM_BANK_UPDATE_FAILED');

        $row = self::readRecord($pdo, $id);

        self::assertCondition(
            $row !== null && $row['id'] === $id && $row['label'] === $updatedLabel,
            'ORM_BANK_UPDATE_PERSISTENCE_INVALID',
        );

        self::assertCondition(
            $row['created_at'] === $createdAt,
            'ORM_BANK_UPDATE_CREATED_AT_CHANGED',
        );

        echo 'PASS: ORM save() updated the existing record' . PHP_EOL;

        echo 'PASS: PDO independently verified the ORM update' . PHP_EOL;

        echo 'PASS: Original creation timestamp preserved' . PHP_EOL;

        $pdo = $execution->getConnection($operation);

        self::assertCondition($record->delete(), 'ORM_BANK_DELETE_FAILED');

        self::assertCondition(
            self::readRecord($pdo, $id) === null,
            'ORM_BANK_DELETE_PERSISTENCE_INVALID',
        );

        echo 'PASS: ORM delete() removed the record' . PHP_EOL;

        echo 'PASS: PDO independently verified the ORM delete' . PHP_EOL;

        echo 'READ COMPATIBILITY: ' . $compatibleReads . '/' . count($probes) . PHP_EOL;

        if ($compatibleReads !== count($probes)) {
            echo 'OBSERVED: OFW plural table mapping incompatibility' . PHP_EOL;
        } else {
            echo 'PASS: All ORM read paths support plural table mapping' . PHP_EOL;
        }

        echo 'ORM bank CRUD diagnostic: COMPLETED' . PHP_EOL;
    }

    /**
     * Verify a required probe condition.
     *
     * @param bool $condition Required condition.
     * @param string $error Safe diagnostic code.
     * @return void
     */
    private static function assertCondition(bool $condition, string $error): void {
        if (!$condition) {
            throw new RuntimeException($error);
        }
    }

    /**
     * Read a persisted synthetic record directly through PDO.
     *
     * @param PDO $pdo Authorized native database connection.
     * @param int $id Record identifier.
     * @return array|null Persisted row or null when absent.
     */
    private static function readRecord(PDO $pdo, int $id): ?array {
        $statement = $pdo->prepare(
            'SELECT
                id,
                label,
                created_at,
                updated_at
            FROM orm_bank_records
            WHERE id = :id',
        );

        if ($statement === false) {
            throw new RuntimeException('ORM_BANK_RECORD_PREPARE_FAILED');
        }

        try {
            $statement->bindValue(':id', $id, PDO::PARAM_INT);

            if (!$statement->execute()) {
                throw new RuntimeException('ORM_BANK_RECORD_READ_FAILED');
            }

            $row = $statement->fetch(PDO::FETCH_ASSOC);

            return $row === false ? null : $row;
        } finally {
            $statement->closeCursor();
        }
    }

    /**
     * Verify an ORM record returned by a native read operation.
     *
     * @param OrmBankRecord|null $record Observed model.
     * @param int $id Expected identifier.
     * @param string $label Expected label.
     * @return bool Whether the observed record matches.
     */
    private static function matchesRecord(?OrmBankRecord $record, int $id, string $label): bool {
        return $record !== null && $record->id === $id && $record->label === $label;
    }

    /**
     * Verify that an ORM query returns exactly the expected record.
     *
     * @param array $records Observed model records.
     * @param int $id Expected identifier.
     * @param string $label Expected label.
     * @return bool Whether the result list matches.
     */
    private static function matchesRecordList(array $records, int $id, string $label): bool {
        return count($records) === 1 &&
            isset($records[0]) &&
            $records[0] instanceof OrmBankRecord &&
            self::matchesRecord($records[0], $id, $label);
    }

    /**
     * Execute an ORM read operation and identify the specific
     * known singular table mapping incompatibility.
     *
     * Unexpected database errors are never accepted as a
     * compatibility diagnosis.
     *
     * @param string $name Internal probe name.
     * @param callable(): bool $probe Native read operation and verification.
     * @return bool Whether the ORM read operation is compatible.
     */
    private static function probeRead(string $name, callable $probe): bool {
        try {
            $validResult = $probe();
        } catch (PDOException $exception) {
            $sqlState = $exception->errorInfo[0] ?? null;

            $driverCode = $exception->errorInfo[1] ?? null;

            if (
                $sqlState !== '42S02' ||
                !in_array($driverCode, [1146, '1146'], true) ||
                !str_contains($exception->getMessage(), 'void_test.orm_bank_record')
            ) {
                throw new RuntimeException('ORM_BANK_READ_UNEXPECTED_DATABASE_ERROR');
            }

            echo 'INCOMPATIBLE: ' .
                $name .
                ' resolved the singular table' .
                ' (42S02/1146)' .
                PHP_EOL;

            return false;
        }

        self::assertCondition($validResult, 'ORM_BANK_READ_RESULT_INVALID');

        echo 'PASS: ORM ' . $name . ' returned the expected result' . PHP_EOL;

        return true;
    }
}
