<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Unit\Infrastructure\Database;

use Osumi\OsumiFramework\App\Config\DatabaseConfiguration;
use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabasePrivilegePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests the strict database privilege authorization policy.
 */
final class DatabasePrivilegePolicyTest extends TestCase {
    /**
     * Provide every currently authorized privilege matrix.
     *
     * @return iterable Expected database privilege configurations.
     */
    public static function privilegeProvider(): iterable {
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
     * Verify an authorized privilege matrix and its native grants.
     *
     * @param EnvironmentProfile $profile Database environment.
     * @param DatabaseRole $role Database execution role.
     * @param array $privileges Expected privilege names.
     * @return void
     */
    #[DataProvider('privilegeProvider')]
    public function testAuthorizedPrivilegeMatrix(
        EnvironmentProfile $profile,
        DatabaseRole $role,
        array $privileges,
    ): void {
        $configuration = self::createConfiguration($profile, $role);

        $expected = $privileges;

        sort($expected, SORT_STRING);

        self::assertSame(
            $expected,
            DatabasePrivilegePolicy::getExpectedSchemaPrivileges($configuration),
        );

        DatabasePrivilegePolicy::assertGlobalPrivileges([
            [
                'PRIVILEGE_TYPE' => 'USAGE',
                'IS_GRANTABLE' => 'NO',
            ],
        ]);

        DatabasePrivilegePolicy::assertSchemaPrivileges(
            $configuration,
            self::createSchemaRecords($configuration, $privileges),
        );

        DatabasePrivilegePolicy::assertDirectGrants(
            $configuration,
            self::createGrants($configuration, $privileges),
        );

        DatabasePrivilegePolicy::assertNoAdditionalPrivileges(0, 0, 0, 0, null);

        DatabasePrivilegePolicy::assertNoPublicGrants([]);

        DatabasePrivilegePolicy::assertDatabaseVisibility($configuration, [
            'information_schema',
            $configuration->getDatabaseName(),
        ]);
    }

    /**
     * Verify native grant statement order independence.
     *
     * @return void
     */
    public function testGrantOrderIndependent(): void {
        $configuration = self::createTestApplication();

        $grants = self::createGrants($configuration, ['UPDATE', 'DELETE', 'SELECT', 'INSERT']);

        DatabasePrivilegePolicy::assertDirectGrants($configuration, array_reverse($grants));

        $this->addToAssertionCount(1);
    }

    /**
     * Provide invalid direct grant states.
     *
     * @return iterable Invalid grant modifications.
     */
    public static function invalidGrantProvider(): iterable {
        yield 'missing schema grant' => ['missing'];
        yield 'extra grant' => ['extra'];
        yield 'duplicate usage' => ['duplicate-usage'];
        yield 'duplicate schema' => ['duplicate-schema'];
        yield 'wildcard underscore' => ['wildcard'];
        yield 'wildcard percent' => ['percent'];
        yield 'other database' => ['database'];
        yield 'other user' => ['user'];
        yield 'remote host' => ['host'];
        yield 'grant option' => ['grant-option'];
        yield 'extra privilege' => ['privilege'];
        yield 'missing privilege' => ['missing-privilege'];
        yield 'duplicate privilege' => ['duplicate-privilege'];
        yield 'all privileges' => ['all'];
        yield 'global privilege' => ['global'];
        yield 'table privilege' => ['table'];
        yield 'role assignment' => ['role'];
        yield 'proxy grant' => ['proxy'];
        yield 'routine grant' => ['routine'];
        yield 'invalid authentication suffix' => ['authentication'];
        yield 'global grant option' => ['global-grant-option'];
        yield 'non-string grant' => ['type'];
    }

    /**
     * Verify that unexpected native grants are rejected.
     *
     * @param string $state Invalid grant state.
     * @return void
     */
    #[DataProvider('invalidGrantProvider')]
    public function testInvalidDirectGrants(string $state): void {
        $configuration = self::createTestApplication();

        $grants = self::createGrants($configuration, ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);

        $account = '`void_test_app`@`localhost`';

        switch ($state) {
            case 'missing':
                array_pop($grants);
                break;

            case 'extra':
                $grants[] = $grants[1];
                break;

            case 'duplicate-usage':
                $grants[1] = $grants[0];
                break;

            case 'duplicate-schema':
                $grants[0] = $grants[1];
                break;

            case 'wildcard':
                $grants[1] = str_replace('`void\\_test`', '`void_test`', $grants[1]);
                break;

            case 'percent':
                $grants[1] = str_replace('`void\\_test`', '`void%`', $grants[1]);
                break;

            case 'database':
                $grants[1] = str_replace('`void\\_test`', '`void\\_dev`', $grants[1]);
                break;

            case 'user':
                $grants[1] = str_replace('`void_test_app`', '`void_dev_app`', $grants[1]);
                break;

            case 'host':
                $grants[1] = str_replace('`localhost`', '`%`', $grants[1]);
                break;

            case 'grant-option':
                $grants[1] .= ' WITH GRANT OPTION';
                break;

            case 'privilege':
                $grants[1] = str_replace('DELETE ON', 'DELETE, CREATE ON', $grants[1]);
                break;

            case 'missing-privilege':
                $grants[1] = str_replace(', DELETE', '', $grants[1]);
                break;

            case 'duplicate-privilege':
                $grants[1] = str_replace('DELETE ON', 'DELETE, SELECT ON', $grants[1]);
                break;

            case 'all':
                $grants[1] = 'GRANT ALL PRIVILEGES ON `void\\_test`.* TO ' . $account;
                break;

            case 'global':
                $grants[0] = 'GRANT SELECT ON *.* TO ' . $account;
                break;

            case 'table':
                $grants[1] = 'GRANT SELECT ON `void_test`.`fixture` TO ' . $account;
                break;

            case 'role':
                $grants[1] = 'GRANT `additional_role` TO ' . $account;
                break;

            case 'proxy':
                $grants[1] = 'GRANT PROXY ON `root`@`localhost` TO ' . $account;
                break;

            case 'routine':
                $grants[1] = 'GRANT EXECUTE ON PROCEDURE `void_test`.`probe` TO ' . $account;
                break;

            case 'authentication':
                $grants[0] =
                    'GRANT USAGE ON *.* TO ' . $account . " IDENTIFIED BY PASSWORD 'invalid'";
                break;

            case 'global-grant-option':
                $grants[0] .= ' WITH GRANT OPTION';
                break;

            case 'type':
                $grants[1] = null;
                break;

            default:
                self::fail('Unknown synthetic grant state.');
        }

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_DIRECT_GRANTS_INVALID');

        DatabasePrivilegePolicy::assertDirectGrants($configuration, $grants);
    }

    /**
     * Provide invalid global privilege records.
     *
     * @return iterable Invalid global privileges.
     */
    public static function invalidGlobalProvider(): iterable {
        yield 'missing' => [[]];

        yield 'global select' => [
            [
                [
                    'PRIVILEGE_TYPE' => 'SELECT',
                    'IS_GRANTABLE' => 'NO',
                ],
            ],
        ];

        yield 'grantable usage' => [
            [
                [
                    'PRIVILEGE_TYPE' => 'USAGE',
                    'IS_GRANTABLE' => 'YES',
                ],
            ],
        ];

        yield 'multiple privileges' => [
            [
                [
                    'PRIVILEGE_TYPE' => 'USAGE',
                    'IS_GRANTABLE' => 'NO',
                ],
                [
                    'PRIVILEGE_TYPE' => 'SUPER',
                    'IS_GRANTABLE' => 'NO',
                ],
            ],
        ];
    }

    /**
     * Verify rejection of unexpected global privileges.
     *
     * @param array $privileges Invalid privilege records.
     * @return void
     */
    #[DataProvider('invalidGlobalProvider')]
    public function testInvalidGlobalPrivileges(array $privileges): void {
        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_GLOBAL_PRIVILEGES_INVALID');

        DatabasePrivilegePolicy::assertGlobalPrivileges($privileges);
    }

    /**
     * Provide invalid schema privilege states.
     *
     * @return iterable Invalid schema states.
     */
    public static function invalidSchemaProvider(): iterable {
        yield 'missing privilege' => ['missing'];
        yield 'extra privilege' => ['extra'];
        yield 'duplicate privilege' => ['duplicate'];
        yield 'unescaped scope' => ['scope'];
        yield 'wrong database' => ['database'];
        yield 'grantable privilege' => ['grantable'];
        yield 'invalid privilege type' => ['type'];
    }

    /**
     * Verify rejection of invalid schema privilege records.
     *
     * @param string $state Invalid schema state.
     * @return void
     */
    #[DataProvider('invalidSchemaProvider')]
    public function testInvalidSchemaPrivileges(string $state): void {
        $configuration = self::createTestApplication();

        $records = self::createSchemaRecords($configuration, [
            'SELECT',
            'INSERT',
            'UPDATE',
            'DELETE',
        ]);

        switch ($state) {
            case 'missing':
                array_pop($records);
                break;

            case 'extra':
                $records[] = [
                    'TABLE_SCHEMA' => 'void\\_test',
                    'PRIVILEGE_TYPE' => 'CREATE',
                    'IS_GRANTABLE' => 'NO',
                ];
                break;

            case 'duplicate':
                $records[] = $records[0];
                break;

            case 'scope':
                $records[0]['TABLE_SCHEMA'] = 'void_test';
                break;

            case 'database':
                $records[0]['TABLE_SCHEMA'] = 'void\\_dev';
                break;

            case 'grantable':
                $records[0]['IS_GRANTABLE'] = 'YES';
                break;

            case 'type':
                $records[0]['PRIVILEGE_TYPE'] = 1;
                break;

            default:
                self::fail('Unknown schema privilege state.');
        }

        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_SCHEMA_PRIVILEGES_INVALID');

        DatabasePrivilegePolicy::assertSchemaPrivileges($configuration, $records);
    }

    /**
     * Provide unexpected additional privilege states.
     *
     * @return iterable Invalid additional privileges.
     */
    public static function additionalPrivilegeProvider(): iterable {
        yield 'table privileges' => [1, 0, 0, 0, null];

        yield 'column privileges' => [0, 1, 0, 0, null];

        yield 'applicable roles' => [0, 0, 1, 0, null];

        yield 'enabled roles' => [0, 0, 0, 1, null];

        yield 'active role' => [0, 0, 0, 0, 'unexpected_role'];
    }

    /**
     * Verify rejection of any additional authorization.
     *
     * @param int $tablePrivileges Table-level privileges.
     * @param int $columnPrivileges Column-level privileges.
     * @param int $applicableRoles Applicable roles.
     * @param int $enabledRoles Enabled roles.
     * @param string|null $currentRole Current role.
     * @return void
     */
    #[DataProvider('additionalPrivilegeProvider')]
    public function testAdditionalPrivilegesRejected(
        int $tablePrivileges,
        int $columnPrivileges,
        int $applicableRoles,
        int $enabledRoles,
        ?string $currentRole,
    ): void {
        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_ADDITIONAL_PRIVILEGES_INVALID');

        DatabasePrivilegePolicy::assertNoAdditionalPrivileges(
            $tablePrivileges,
            $columnPrivileges,
            $applicableRoles,
            $enabledRoles,
            $currentRole,
        );
    }

    /**
     * Verify that PUBLIC grants are not admitted.
     *
     * @return void
     */
    public function testPublicGrantsRejected(): void {
        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_PUBLIC_GRANTS_INVALID');

        DatabasePrivilegePolicy::assertNoPublicGrants(['GRANT SELECT ON `void_dev`.* TO PUBLIC']);
    }

    /**
     * Provide invalid database visibility states.
     *
     * @return iterable Invalid database lists.
     */
    public static function invalidVisibilityProvider(): iterable {
        yield 'missing database' => [['information_schema']];

        yield 'development visible' => [['information_schema', 'void_test', 'void_dev']];

        yield 'production visible' => [['information_schema', 'void_test', 'void_prod']];

        yield 'administrative database visible' => [['information_schema', 'void_test', 'mysql']];

        yield 'invalid database name' => [['information_schema', 'void_test', null]];
    }

    /**
     * Verify that unauthorized database visibility is rejected.
     *
     * @param array $databases Visible database names.
     * @return void
     */
    #[DataProvider('invalidVisibilityProvider')]
    public function testInvalidVisibility(array $databases): void {
        $this->expectException(RuntimeException::class);

        $this->expectExceptionMessage('DATABASE_VISIBILITY_INVALID');

        DatabasePrivilegePolicy::assertDatabaseVisibility(
            self::createTestApplication(),
            $databases,
        );
    }

    /**
     * Create a synthetic database configuration.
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
     * Create a synthetic test application configuration.
     *
     * @return DatabaseConfiguration Test application configuration.
     */
    private static function createTestApplication(): DatabaseConfiguration {
        return self::createConfiguration(EnvironmentProfile::TEST, DatabaseRole::APPLICATION);
    }

    /**
     * Create synthetic schema privilege metadata.
     *
     * @param DatabaseConfiguration $configuration Database configuration.
     * @param array $privileges Privilege names.
     * @return array Synthetic schema privileges.
     */
    private static function createSchemaRecords(
        DatabaseConfiguration $configuration,
        array $privileges,
    ): array {
        $scope = str_replace('_', '\\_', $configuration->getDatabaseName());

        return array_map(
            static fn(string $privilege): array => [
                'TABLE_SCHEMA' => $scope,
                'PRIVILEGE_TYPE' => $privilege,
                'IS_GRANTABLE' => 'NO',
            ],
            $privileges,
        );
    }

    /**
     * Create synthetic native grant statements.
     *
     * The authentication hash is a fabricated test value.
     *
     * @param DatabaseConfiguration $configuration Database configuration.
     * @param array $privileges Privilege names.
     * @return array Synthetic grant statements.
     */
    private static function createGrants(
        DatabaseConfiguration $configuration,
        array $privileges,
    ): array {
        $username = $configuration->getUsername();

        $account = "`$username`@`localhost`";

        $scope = str_replace('_', '\\_', $configuration->getDatabaseName());

        return [
            'GRANT USAGE ON *.* TO ' .
            $account .
            " IDENTIFIED BY PASSWORD '*" .
            str_repeat('A', 40) .
            "'",
            'GRANT ' . implode(', ', $privileges) . ' ON `' . $scope . '`.* TO ' . $account,
        ];
    }
}
