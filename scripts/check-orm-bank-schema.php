<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructiveOperation;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseTestExecution;
use Osumi\OsumiFramework\App\Tests\Support\Database\OrmBankCrudProbe;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

umask(0077);

/**
 * Read metadata using a fixed internal SQL statement.
 *
 * @param PDO $pdo Authorized database connection.
 * @param string $sql Internal metadata query.
 * @return array Metadata rows.
 */
function readOrmBankMetadata(PDO $pdo, string $sql): array {
    $statement = $pdo->query($sql);

    if ($statement === false) {
        throw new RuntimeException('ORM_BANK_METADATA_QUERY_FAILED');
    }

    try {
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    } finally {
        $statement->closeCursor();
    }
}

/**
 * Read the tables and views visible in the selected database.
 *
 * @param PDO $pdo Authorized database connection.
 * @return array Schema objects.
 */
function readOrmBankTables(PDO $pdo): array {
    return readOrmBankMetadata(
        $pdo,
        'SELECT
            TABLE_NAME,
            TABLE_TYPE,
            ENGINE,
            TABLE_COLLATION,
            TABLE_COMMENT
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = DATABASE()
        ORDER BY TABLE_NAME',
    );
}

/**
 * Verify that the test schema contains no tables or views.
 *
 * @param PDO $pdo Authorized database connection.
 * @return void
 */
function assertOrmBankSchemaEmpty(PDO $pdo): void {
    if (readOrmBankTables($pdo) !== []) {
        throw new RuntimeException('ORM_BANK_SCHEMA_NOT_EMPTY');
    }
}

/**
 * Verify the expected ORM bank table metadata.
 *
 * The expected values are declared independently of the
 * inspected MariaDB schema.
 *
 * @param PDO $pdo Authorized database connection.
 * @return void
 */
function assertOrmBankTable(PDO $pdo): void {
    $tables = readOrmBankTables($pdo);

    $expected = [
        [
            'TABLE_NAME' => 'orm_bank_records',
            'TABLE_TYPE' => 'BASE TABLE',
            'ENGINE' => 'InnoDB',
            'TABLE_COLLATION' => 'utf8mb4_uca1400_ai_ci',
            'TABLE_COMMENT' => 'Registros sintéticos del banco de validación ORM.',
        ],
    ];

    if ($tables !== $expected) {
        throw new RuntimeException('ORM_BANK_TABLE_METADATA_INVALID');
    }
}

/**
 * Verify the column metadata of the ORM bank table.
 *
 * @param PDO $pdo Authorized database connection.
 * @return void
 */
function assertOrmBankColumns(PDO $pdo): void {
    $columns = readOrmBankMetadata(
        $pdo,
        "SELECT
            COLUMN_NAME,
            DATA_TYPE,
            COLUMN_TYPE,
            IS_NULLABLE,
            COLUMN_DEFAULT,
            CHARACTER_MAXIMUM_LENGTH,
            DATETIME_PRECISION,
            CHARACTER_SET_NAME,
            COLLATION_NAME,
            EXTRA,
            COLUMN_COMMENT
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'orm_bank_records'
        ORDER BY ORDINAL_POSITION",
    );

    $expected = [
        [
            'COLUMN_NAME' => 'id',
            'DATA_TYPE' => 'int',
            'COLUMN_TYPE' => 'int unsigned',
            'IS_NULLABLE' => 'NO',
            'COLUMN_DEFAULT' => null,
            'CHARACTER_MAXIMUM_LENGTH' => null,
            'DATETIME_PRECISION' => null,
            'CHARACTER_SET_NAME' => null,
            'COLLATION_NAME' => null,
            'EXTRA' => 'auto_increment',
            'COLUMN_COMMENT' => 'Identificador del registro sintético.',
        ],
        [
            'COLUMN_NAME' => 'label',
            'DATA_TYPE' => 'varchar',
            'COLUMN_TYPE' => 'varchar(64)',
            'IS_NULLABLE' => 'NO',
            'COLUMN_DEFAULT' => null,
            'CHARACTER_MAXIMUM_LENGTH' => 64,
            'DATETIME_PRECISION' => null,
            'CHARACTER_SET_NAME' => 'utf8mb4',
            'COLLATION_NAME' => 'utf8mb4_uca1400_ai_ci',
            'EXTRA' => '',
            'COLUMN_COMMENT' => 'Etiqueta utilizada en las pruebas de persistencia.',
        ],
        [
            'COLUMN_NAME' => 'created_at',
            'DATA_TYPE' => 'datetime',
            'COLUMN_TYPE' => 'datetime(3)',
            'IS_NULLABLE' => 'NO',
            'COLUMN_DEFAULT' => null,
            'CHARACTER_MAXIMUM_LENGTH' => null,
            'DATETIME_PRECISION' => 3,
            'CHARACTER_SET_NAME' => null,
            'COLLATION_NAME' => null,
            'EXTRA' => '',
            'COLUMN_COMMENT' => 'Fecha y hora UTC de creación del registro.',
        ],
        [
            'COLUMN_NAME' => 'updated_at',
            'DATA_TYPE' => 'datetime',
            'COLUMN_TYPE' => 'datetime(3)',
            'IS_NULLABLE' => 'NO',
            'COLUMN_DEFAULT' => null,
            'CHARACTER_MAXIMUM_LENGTH' => null,
            'DATETIME_PRECISION' => 3,
            'CHARACTER_SET_NAME' => null,
            'COLLATION_NAME' => null,
            'EXTRA' => '',
            'COLUMN_COMMENT' => 'Fecha y hora UTC de la última modificación del registro.',
        ],
    ];

    foreach ($columns as &$column) {
        // MariaDB may include a legacy integer display width.
        $column['COLUMN_TYPE'] = preg_replace(
            '/\Aint\([0-9]+\) unsigned\z/',
            'int unsigned',
            $column['COLUMN_TYPE'],
        );

        foreach (['CHARACTER_MAXIMUM_LENGTH', 'DATETIME_PRECISION'] as $field) {
            if ($column[$field] !== null) {
                $column[$field] = (int) $column[$field];
            }
        }
    }

    unset($column);

    if ($columns !== $expected) {
        throw new RuntimeException('ORM_BANK_COLUMN_METADATA_INVALID');
    }
}

/**
 * Verify the primary key and absence of unexpected indexes.
 *
 * @param PDO $pdo Authorized database connection.
 * @return void
 */
function assertOrmBankIndexes(PDO $pdo): void {
    $indexes = readOrmBankMetadata(
        $pdo,
        "SELECT
            INDEX_NAME,
            NON_UNIQUE,
            SEQ_IN_INDEX,
            COLUMN_NAME,
            INDEX_TYPE
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'orm_bank_records'
        ORDER BY INDEX_NAME, SEQ_IN_INDEX",
    );

    $expected = [
        [
            'INDEX_NAME' => 'PRIMARY',
            'NON_UNIQUE' => 0,
            'SEQ_IN_INDEX' => 1,
            'COLUMN_NAME' => 'id',
            'INDEX_TYPE' => 'BTREE',
        ],
    ];

    foreach ($indexes as &$index) {
        $index['NON_UNIQUE'] = (int) $index['NON_UNIQUE'];

        $index['SEQ_IN_INDEX'] = (int) $index['SEQ_IN_INDEX'];
    }

    unset($index);

    if ($indexes !== $expected) {
        throw new RuntimeException('ORM_BANK_INDEX_METADATA_INVALID');
    }
}

/**
 * Verify the table constraints.
 *
 * @param PDO $pdo Authorized database connection.
 * @return void
 */
function assertOrmBankConstraints(PDO $pdo): void {
    $constraints = readOrmBankMetadata(
        $pdo,
        "SELECT
            CONSTRAINT_NAME,
            CONSTRAINT_TYPE
        FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'orm_bank_records'
        ORDER BY CONSTRAINT_NAME",
    );

    $expected = [
        [
            'CONSTRAINT_NAME' => 'PRIMARY',
            'CONSTRAINT_TYPE' => 'PRIMARY KEY',
        ],
    ];

    if ($constraints !== $expected) {
        throw new RuntimeException('ORM_BANK_CONSTRAINT_METADATA_INVALID');
    }
}

/**
 * Verify that the synthetic table contains no records.
 *
 * @param PDO $pdo Authorized database connection.
 * @return void
 */
function assertOrmBankTableEmpty(PDO $pdo): void {
    $rows = readOrmBankMetadata(
        $pdo,
        'SELECT COUNT(*) AS record_count
        FROM orm_bank_records',
    );

    if (count($rows) !== 1 || !in_array($rows[0]['record_count'] ?? null, [0, '0'], true)) {
        throw new RuntimeException('ORM_BANK_TABLE_NOT_EMPTY');
    }
}

if ($argc !== 4 || $argv[1] !== 'test' || $argv[2] !== 'migration' || $argv[3] !== 'schema-test') {
    fwrite(STDERR, 'ERROR: INVALID_ARGUMENTS' . PHP_EOL);

    exit(1);
}

try {
    $applicationRoot = realpath(dirname(__DIR__));

    if ($applicationRoot === false) {
        throw new RuntimeException('BOOTSTRAP_APPLICATION_ROOT_INVALID');
    }

    require_once $applicationRoot . '/vendor/autoload.php';

    $ddlPath =
        $applicationRoot . '/database/fixtures/orm-bank/' . '001_create_orm_bank_records.sql';

    $ddl = @file_get_contents($ddlPath);

    if ($ddl === false || trim($ddl) === '') {
        throw new RuntimeException('ORM_BANK_DDL_FILE_INVALID');
    }

    DatabaseTestExecution::run(
        $applicationRoot,
        EnvironmentProfile::TEST,
        DatabaseRole::MIGRATION,
        DatabaseDestructiveOperation::SCHEMA_TEST,
        function (DatabaseTestExecution $execution) use ($ddl): void {
            $operation = DatabaseDestructiveOperation::SCHEMA_TEST;

            $pdo = $execution->getConnection($operation);

            assertOrmBankSchemaEmpty($pdo);

            echo 'PASS: Initial test schema is empty' . PHP_EOL;

            $pdo = $execution->getConnection($operation);

            if ($pdo->exec($ddl) === false) {
                throw new RuntimeException('ORM_BANK_TABLE_CREATION_FAILED');
            }

            echo 'PASS: Synthetic ORM bank table created' . PHP_EOL;

            $pdo = $execution->getConnection($operation);

            assertOrmBankTable($pdo);

            echo 'PASS: Table engine, collation and comment verified' . PHP_EOL;

            assertOrmBankColumns($pdo);

            echo 'PASS: All four column definitions verified' . PHP_EOL;

            assertOrmBankIndexes($pdo);

            echo 'PASS: Auto-increment primary key verified' . PHP_EOL;

            assertOrmBankConstraints($pdo);

            echo 'PASS: Table constraints verified' . PHP_EOL;

            assertOrmBankTableEmpty($pdo);

            echo 'PASS: Synthetic table is empty' . PHP_EOL;

            echo PHP_EOL;
            echo '---------- NATIVE ORM CRUD PROBE ----------' . PHP_EOL;

            OrmBankCrudProbe::run($execution);

            echo '---------- END ORM CRUD PROBE ----------' . PHP_EOL;
            echo PHP_EOL;

            // Do not attempt cleanup if ownership, schema
            // verification or any previous operation failed.
            $pdo = $execution->getConnection($operation);

            assertOrmBankTable($pdo);

            assertOrmBankTableEmpty($pdo);

            if ($pdo->exec('DROP TABLE orm_bank_records') === false) {
                throw new RuntimeException('ORM_BANK_TABLE_REMOVAL_FAILED');
            }

            echo 'PASS: Synthetic ORM bank table removed' . PHP_EOL;

            $pdo = $execution->getConnection($operation);

            assertOrmBankSchemaEmpty($pdo);

            echo 'PASS: Final test schema is empty' . PHP_EOL;
        },
    );

    echo 'PASS: Exclusive database execution completed' . PHP_EOL;

    echo 'ORM bank schema validation: OK' . PHP_EOL;
} catch (Throwable $exception) {
    $message = $exception->getMessage();

    if (
        !($exception instanceof RuntimeException) ||
        preg_match('/\A(?:ORM_BANK|DATABASE|CONFIG|BOOTSTRAP)_[A-Z0-9_]+\z/', $message) !== 1
    ) {
        $message = 'ORM_BANK_SCHEMA_VALIDATION_FAILED';
    }

    fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);

    exit(1);
}
