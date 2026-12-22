<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Unit\Infrastructure\Database;

use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructiveOperation;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructivePolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Tests the explicit authorization policy for destructive
 * database testing operations.
 *
 * No database connection or private configuration is required.
 */
final class DatabaseDestructivePolicyTest extends TestCase {
    /**
     * Provide every environment, role and destructive operation
     * combination with its expected authorization result.
     *
     * @return iterable Authorization combinations.
     */
    public static function authorizationProvider(): iterable {
        yield 'test application fixture cleanup' => [
            EnvironmentProfile::TEST,
            DatabaseRole::APPLICATION,
            DatabaseDestructiveOperation::FIXTURE_CLEANUP,
            null,
        ];

        yield 'test migration schema test' => [
            EnvironmentProfile::TEST,
            DatabaseRole::MIGRATION,
            DatabaseDestructiveOperation::SCHEMA_TEST,
            null,
        ];

        yield 'test migration fixture cleanup' => [
            EnvironmentProfile::TEST,
            DatabaseRole::MIGRATION,
            DatabaseDestructiveOperation::FIXTURE_CLEANUP,
            'DATABASE_DESTRUCTIVE_ROLE_INVALID',
        ];

        yield 'test application schema test' => [
            EnvironmentProfile::TEST,
            DatabaseRole::APPLICATION,
            DatabaseDestructiveOperation::SCHEMA_TEST,
            'DATABASE_DESTRUCTIVE_ROLE_INVALID',
        ];

        $forbiddenProfiles = [
            [EnvironmentProfile::DEVELOPMENT, 'DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN'],
            [EnvironmentProfile::BENCHMARK, 'DATABASE_DESTRUCTIVE_PROFILE_NOT_ENABLED'],
            [EnvironmentProfile::PRIVATE, 'DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN'],
            [EnvironmentProfile::PRODUCTION, 'DATABASE_DESTRUCTIVE_PROFILE_FORBIDDEN'],
        ];

        foreach ($forbiddenProfiles as [$profile, $error]) {
            foreach (DatabaseRole::cases() as $role) {
                foreach (DatabaseDestructiveOperation::cases() as $operation) {
                    $name = implode(' ', [$profile->value, $role->value, $operation->value]);

                    yield $name => [$profile, $role, $operation, $error];
                }
            }
        }
    }

    /**
     * Verify the complete destructive operation authorization matrix.
     *
     * An unauthorized environment must be rejected before considering
     * whether its database role is appropriate for the operation.
     *
     * @param EnvironmentProfile $profile Requested environment.
     * @param DatabaseRole $role Requested execution role.
     * @param DatabaseDestructiveOperation $operation Requested operation.
     * @param string|null $expectedError Expected diagnostic code or null
     *                                  when authorization is permitted.
     * @return void
     */
    #[DataProvider('authorizationProvider')]
    public function testAuthorization(
        EnvironmentProfile $profile,
        DatabaseRole $role,
        DatabaseDestructiveOperation $operation,
        ?string $expectedError,
    ): void {
        if ($expectedError === null) {
            DatabaseDestructivePolicy::assertAllowed($profile, $role, $operation);

            $this->addToAssertionCount(1);

            return;
        }

        try {
            DatabaseDestructivePolicy::assertAllowed($profile, $role, $operation);
        } catch (RuntimeException $exception) {
            self::assertSame($expectedError, $exception->getMessage());

            return;
        }

        self::fail('Unauthorized destructive database operation was accepted.');
    }
}
