<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Unit\Infrastructure\Database;

use Osumi\OsumiFramework\App\Config\DatabaseConfiguration;
use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabasePrivilegeVerifier;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests the privilege verifier's query and policy boundary
 * without requiring MariaDB credentials.
 */
final class DatabasePrivilegeVerifierTest extends TestCase {
    /**
     * Provide all authorized account matrices.
     *
     * @return iterable Authorized profile, role and privileges.
     */
    public static function accountProvider(): iterable {
        yield 'development application' => [
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::APPLICATION,
            ['SELECT', 'INSERT', 'UPDATE'],
        ];

        yield 'development migration' => [
            EnvironmentProfile::DEVELOPMENT,
            DatabaseRole::MIGRATION,
            ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'INDEX'],
        ];

        yield 'test application' => [
            EnvironmentProfile::TEST,
            DatabaseRole::APPLICATION,
            ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        ];

        yield 'test migration' => [
            EnvironmentProfile::TEST,
            DatabaseRole::MIGRATION,
            ['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'CREATE', 'ALTER', 'DROP', 'INDEX'],
        ];
    }

    /**
     * Verify that all metadata sources are checked for every account.
     *
     * @param EnvironmentProfile $profile Authorized profile.
     * @param DatabaseRole $role Authorized role.
     * @param array $privileges Authorized privilege names.
     * @return void
     */
    #[DataProvider('accountProvider')]
    public function testAuthorizedAccount(
        EnvironmentProfile $profile,
        DatabaseRole $role,
        array $privileges,
    ): void {
        $configuration = self::createConfiguration($profile, $role);
        $results = self::createResults($configuration, $privileges);

        $pdo = $this->createConnection($configuration, $results, true);

        DatabasePrivilegeVerifier::assertAuthorized($pdo, $configuration);
    }

    /**
     * Provide inconsistent results from each independent metadata source.
     *
     * @return iterable Inconsistent metadata and expected diagnostic.
     */
    public static function invalidMetadataProvider(): iterable {
        yield 'wrong target' => ['target', 'DATABASE_PRIVILEGE_TARGET_INVALID'];

        yield 'missing count' => ['missing-count', 'DATABASE_PRIVILEGE_METADATA_INVALID'];
        yield 'invalid count' => ['invalid-count', 'DATABASE_PRIVILEGE_METADATA_INVALID'];
        yield 'missing role field' => ['missing-role', 'DATABASE_PRIVILEGE_METADATA_INVALID'];
        yield 'table privilege' => ['table', 'DATABASE_ADDITIONAL_PRIVILEGES_INVALID'];
        yield 'column privilege' => ['column', 'DATABASE_ADDITIONAL_PRIVILEGES_INVALID'];
        yield 'applicable role' => ['applicable', 'DATABASE_ADDITIONAL_PRIVILEGES_INVALID'];
        yield 'enabled role' => ['enabled', 'DATABASE_ADDITIONAL_PRIVILEGES_INVALID'];
        yield 'current role' => ['current', 'DATABASE_ADDITIONAL_PRIVILEGES_INVALID'];
        yield 'global privilege' => ['global', 'DATABASE_GLOBAL_PRIVILEGES_INVALID'];
        yield 'schema privilege' => ['schema', 'DATABASE_SCHEMA_PRIVILEGES_INVALID'];
        yield 'direct grants' => ['direct', 'DATABASE_DIRECT_GRANTS_INVALID'];
        yield 'public grants' => ['public', 'DATABASE_PUBLIC_GRANTS_INVALID'];
        yield 'unexpected database' => ['visibility', 'DATABASE_VISIBILITY_INVALID'];
    }

    /**
     * Verify that one unacceptable source is enough to reject an account.
     *
     * @param string $change Synthetic metadata change.
     * @param string $expected Expected diagnostic code.
     * @return void
     */
    #[DataProvider('invalidMetadataProvider')]
    public function testInvalidMetadata(string $change, string $expected): void {
        $configuration = self::createConfiguration(
            EnvironmentProfile::TEST,
            DatabaseRole::APPLICATION,
        );

        $results = self::createResults($configuration, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        switch ($change) {
            case 'target':
                $results['state'][0]['database_name'] = 'void_dev';
                break;
            case 'missing-count':
                unset($results['state'][0]['table_privileges']);
                break;
            case 'invalid-count':
                $results['state'][0]['table_privileges'] = 'invalid';
                break;
            case 'missing-role':
                unset($results['state'][0]['current_role']);
                break;
            case 'table':
                $results['state'][0]['table_privileges'] = 1;
                break;
            case 'column':
                $results['state'][0]['column_privileges'] = 1;
                break;
            case 'applicable':
                $results['state'][0]['applicable_roles'] = 1;
                break;
            case 'enabled':
                $results['state'][0]['enabled_roles'] = 1;
                break;
            case 'current':
                $results['state'][0]['current_role'] = 'unexpected_role';
                break;
            case 'global':
                $results['global'][0]['PRIVILEGE_TYPE'] = 'SELECT';
                break;
            case 'schema':
                array_pop($results['schema']);
                break;
            case 'direct':
                $results['direct'][1] .= ' WITH GRANT OPTION';
                break;
            case 'public':
                $results['public'][] = 'GRANT SELECT ON void_dev.* TO PUBLIC';
                break;
            case 'visibility':
                $results['visibility'][] = 'void_prod';
                break;
            default:
                self::fail('Unknown synthetic state.');
        }

        $pdo = $this->createConnection($configuration, $results);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($expected);

        DatabasePrivilegeVerifier::assertAuthorized($pdo, $configuration);
    }

    /**
     * Provide metadata retrieval failure modes.
     *
     * @return iterable Failure modes.
     */
    public static function inspectionFailureProvider(): iterable {
        yield 'prepare failure' => [
            'prepare',
            'DATABASE_PRIVILEGE_INSPECTION_FAILED_ADDITIONAL_PREPARE',
        ];

        yield 'native prepare exception' => [
            'prepare-exception',
            'DATABASE_PRIVILEGE_INSPECTION_FAILED_ADDITIONAL_PREPARE_42000_1064',
        ];

        yield 'execute failure' => [
            'execute',
            'DATABASE_PRIVILEGE_INSPECTION_FAILED_ADDITIONAL_EXECUTE',
        ];

        yield 'fetch failure' => [
            'fetch',
            'DATABASE_PRIVILEGE_INSPECTION_FAILED_ADDITIONAL_FETCH_UNKNOWN_UNKNOWN',
        ];

        yield 'cursor failure' => [
            'cursor',
            'DATABASE_PRIVILEGE_INSPECTION_FAILED_ADDITIONAL_CLOSE_CURSOR',
        ];

        yield 'native cursor exception' => [
            'cursor-exception',
            'DATABASE_PRIVILEGE_INSPECTION_FAILED_ADDITIONAL_CLOSE_CURSOR_HY000_2014',
        ];

        yield 'query failure' => [
            'query',
            'DATABASE_PRIVILEGE_INSPECTION_FAILED_PUBLIC_GRANTS_QUERY',
        ];

        yield 'native PDO exception with invalid diagnostic metadata' => [
            'exception',
            'DATABASE_PRIVILEGE_INSPECTION_FAILED_DIRECT_GRANTS_QUERY_UNKNOWN_UNKNOWN',
        ];
    }

    /**
     * Verify that unavailable metadata is never interpreted as authorization
     * and native exceptions are not chained or exposed.
     *
     * @param string $failure Failure mode.
     * @param string $expected Expected sanitized diagnostic code.
     * @return void
     */
    #[DataProvider('inspectionFailureProvider')]
    public function testInspectionFailure(string $failure, string $expected): void {
        $configuration = self::createConfiguration(
            EnvironmentProfile::TEST,
            DatabaseRole::APPLICATION,
        );

        $results = self::createResults($configuration, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        $pdo = $this->createConnection($configuration, $results, false, $failure);

        try {
            DatabasePrivilegeVerifier::assertAuthorized($pdo, $configuration);

            self::fail('Inspection failure must reject authorization.');
        } catch (RuntimeException $exception) {
            self::assertSame($expected, $exception->getMessage());
            self::assertNull($exception->getPrevious());
            self::assertStringNotContainsString('synthetic-sensitive-value', (string) $exception);
        }
    }

    /**
     * Create a validated synthetic database configuration.
     *
     * @param EnvironmentProfile $profile Database environment.
     * @param DatabaseRole $role Database execution role.
     * @return DatabaseConfiguration Synthetic configuration.
     */
    private static function createConfiguration(
        EnvironmentProfile $profile,
        DatabaseRole $role,
    ): DatabaseConfiguration {
        $database = $profile === EnvironmentProfile::DEVELOPMENT ? 'void_dev' : 'void_test';

        return DatabaseConfiguration::fromArray($profile, $role, [
            'configuration_version' => 1,
            'configuration_profile' => $profile->value,
            'database_role' => $role->value,
            'db' => [
                'driver' => 'mysql',
                'host' => 'localhost',
                'user' => $database . '_' . $role->getUserSuffix(),
                'pass' => 'synthetic-only-password',
                'name' => $database,
                'charset' => 'utf8mb4',
                'collate' => 'utf8mb4_uca1400_ai_ci',
            ],
        ]);
    }

    /**
     * Construct independent synthetic metadata for the six inspections.
     *
     * @param DatabaseConfiguration $configuration Synthetic configuration.
     * @param array $privileges Expected schema privileges.
     * @return array Synthetic metadata.
     */
    private static function createResults(
        DatabaseConfiguration $configuration,
        array $privileges,
    ): array {
        $database = $configuration->getDatabaseName();
        $username = $configuration->getUsername();
        $scope = str_replace('_', '\\_', $database);
        $account = "`$username`@`localhost`";

        return [
            'state' => [
                [
                    'database_name' => $database,
                    'effective_user' => $username . '@localhost',
                    'current_role' => null,
                    'table_privileges' => 0,
                    'column_privileges' => '0',
                    'applicable_roles' => 0,
                    'enabled_roles' => 0,
                ],
            ],
            'global' => [['PRIVILEGE_TYPE' => 'USAGE', 'IS_GRANTABLE' => 'NO']],
            'schema' => array_map(
                static fn(string $privilege): array => [
                    'TABLE_SCHEMA' => $scope,
                    'PRIVILEGE_TYPE' => $privilege,
                    'IS_GRANTABLE' => 'NO',
                ],
                $privileges,
            ),
            'direct' => [
                'GRANT USAGE ON *.* TO ' .
                $account .
                " IDENTIFIED BY PASSWORD '*" .
                str_repeat('A', 40) .
                "'",
                'GRANT ' . implode(', ', $privileges) . ' ON `' . $scope . '`.* TO ' . $account,
            ],
            'public' => [],
            'visibility' => ['information_schema', $database],
        ];
    }

    /**
     * Simulate the read-only MariaDB inspection interface.
     *
     * @param DatabaseConfiguration $configuration Synthetic account.
     * @param array $results Synthetic result sets.
     * @param bool $complete Require every inspection to execute.
     * @param string|null $failure Optional native retrieval failure.
     * @return PDO Mocked PDO connection.
     */
    private function createConnection(
        DatabaseConfiguration $configuration,
        array $results,
        bool $complete = false,
        ?string $failure = null,
    ): PDO {
        $pdo = $this->createMock(PDO::class);
        $username = $configuration->getUsername();
        $grantee = "'$username'@'localhost'";

        $pdo->expects($this->never())->method('exec');
        $pdo->expects($this->never())->method('beginTransaction');

        $prepare = $complete ? $pdo->expects($this->exactly(3)) : $pdo;

        $prepare
            ->method('prepare')
            ->willReturnCallback(function (string $sql) use (
                $results,
                $grantee,
                $failure,
            ): PDOStatement|false {
                if (str_contains($sql, 'information_schema.TABLE_PRIVILEGES')) {
                    $key = 'state';
                    $parameters = [$grantee, $grantee];

                    self::assertStringContainsString('ROLE_NAME IS NOT NULL', $sql);
                    self::assertStringContainsString('CURRENT_ROLE() AS `current_role`', $sql);

                    if ($failure === 'prepare') {
                        return false;
                    }

                    if ($failure === 'prepare-exception') {
                        $exception = new PDOException('synthetic-sensitive-value');
                        $exception->errorInfo = ['42000', 1064, 'synthetic-sensitive-value'];

                        throw $exception;
                    }
                } elseif (str_contains($sql, 'information_schema.USER_PRIVILEGES')) {
                    $key = 'global';
                    $parameters = [$grantee];
                } elseif (str_contains($sql, 'information_schema.SCHEMA_PRIVILEGES')) {
                    $key = 'schema';
                    $parameters = [$grantee];
                } else {
                    self::fail('Unexpected prepared SQL.');
                }

                self::assertStringContainsString('BINARY GRANTEE = BINARY ?', $sql);

                $statement = $this->createStatement(
                    $results[$key],
                    PDO::FETCH_ASSOC,
                    $key === 'state' ? $failure : null,
                );

                $statement
                    ->expects($this->once())
                    ->method('execute')
                    ->with($parameters)
                    ->willReturn($key !== 'state' || $failure !== 'execute');

                return $statement;
            });

        $query = $complete ? $pdo->expects($this->exactly(3)) : $pdo;

        $query
            ->method('query')
            ->willReturnCallback(function (string $sql) use (
                $results,
                $failure,
            ): PDOStatement|false {
                $key = match ($sql) {
                    'SHOW GRANTS' => 'direct',
                    'SHOW GRANTS FOR PUBLIC' => 'public',
                    'SHOW DATABASES' => 'visibility',
                    default => self::fail('Unexpected direct SQL.'),
                };

                if ($key === 'public' && $failure === 'query') {
                    return false;
                }

                if ($key === 'direct' && $failure === 'exception') {
                    $exception = new PDOException('synthetic-sensitive-value');
                    $exception->errorInfo = [
                        'synthetic-sensitive-value',
                        'synthetic-sensitive-value',
                        'synthetic-sensitive-value',
                    ];

                    throw $exception;
                }

                return $this->createStatement($results[$key], PDO::FETCH_COLUMN);
            });

        return $pdo;
    }

    /**
     * Construct a metadata statement and verify cursor cleanup.
     *
     * @param array $rows Synthetic metadata records.
     * @param int $mode Expected fetch mode.
     * @param string|null $failure Optional statement failure.
     * @return PDOStatement Mocked statement.
     */
    private function createStatement(
        array $rows,
        int $mode,
        ?string $failure = null,
    ): PDOStatement {
        $statement = $this->createMock(PDOStatement::class);

        $statement
            ->expects($failure === 'execute' ? $this->never() : $this->once())
            ->method('fetchAll')
            ->with($mode)
            ->willReturnCallback(static function () use ($rows, $failure): array {
                if ($failure === 'fetch') {
                    throw new PDOException('synthetic-sensitive-value');
                }

                return $rows;
            });

        $statement
            ->expects($this->once())
            ->method('closeCursor')
            ->willReturnCallback(static function () use ($failure): bool {
                if ($failure === 'cursor-exception') {
                    $exception = new PDOException('synthetic-sensitive-value');
                    $exception->errorInfo = ['HY000', 2014, 'synthetic-sensitive-value'];

                    throw $exception;
                }

                return $failure !== 'cursor';
            });

        return $statement;
    }
}
