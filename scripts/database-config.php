<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\ConfigurationGuard;
use Osumi\OsumiFramework\App\Config\DatabaseConfigurationFile;
use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';

/**
 * Create the private configuration document for an authorized
 * database environment and execution role.
 *
 * The document is validated by DatabaseConfiguration before publication.
 *
 * @param EnvironmentProfile $profile Selected environment.
 * @param DatabaseRole $role Database execution role.
 * @param string $password Private database password.
 * @return array Private configuration document.
 */
function createDatabaseDocument(
    EnvironmentProfile $profile,
    DatabaseRole $role,
    #[SensitiveParameter] string $password,
): array {
    $database = match ($profile) {
        EnvironmentProfile::DEVELOPMENT => 'void_dev',
        EnvironmentProfile::TEST => 'void_test',
        default => throw new RuntimeException('DATABASE_PROFILE_NOT_ENABLED'),
    };

    return [
        'configuration_version' => 1,
        'configuration_profile' => $profile->value,
        'database_role' => $role->value,
        'db' => [
            'driver' => 'mysql',
            'host' => 'localhost',
            'user' => $database . '_' . $role->getUserSuffix(),
            'pass' => $password,
            'name' => $database,
            'charset' => 'utf8mb4',
            'collate' => 'utf8mb4_uca1400_ai_ci',
        ],
    ];
}

if ($argc !== 4) {
    fwrite(
        STDERR,
        'Usage: php scripts/database-config.php' . ' <provision|check> <profile> <role>' . PHP_EOL,
    );

    exit(1);
}

$command = $argv[1];

$profile = EnvironmentProfile::tryFrom($argv[2]);

$role = DatabaseRole::tryFrom($argv[3]);

if (!in_array($command, ['provision', 'check'], true) || $profile === null || $role === null) {
    fwrite(STDERR, 'ERROR: INVALID_ARGUMENTS' . PHP_EOL);

    exit(1);
}

umask(0077);

try {
    $applicationRoot = realpath(dirname(__DIR__));

    if ($applicationRoot === false) {
        throw new RuntimeException('CONFIG_APPLICATION_ROOT_INVALID');
    }

    $guard = ConfigurationGuard::inspect($applicationRoot, $profile);

    if ($command === 'provision') {
        $password = stream_get_contents(STDIN, 65537);

        if ($password === false || $password === '' || strlen($password) > 65536) {
            throw new RuntimeException('DATABASE_PASSWORD_INPUT_INVALID');
        }

        $values = createDatabaseDocument($profile, $role, $password);

        unset($password);

        $configuration = DatabaseConfigurationFile::provision($guard, $role, $values);

        unset($values);

        echo 'Database configuration created.' . PHP_EOL;
    } else {
        $configuration = DatabaseConfigurationFile::read($guard, $role);
    }

    echo 'Profile: ' . $configuration->getProfile()->value . PHP_EOL;

    echo 'Role: ' . $configuration->getRole()->value . PHP_EOL;

    echo 'Database: ' . $configuration->getDatabaseName() . PHP_EOL;

    echo 'User: ' . $configuration->getUsername() . PHP_EOL;

    echo 'Database configuration validation: OK' . PHP_EOL;
} catch (RuntimeException $exception) {
    unset($password, $values);

    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . PHP_EOL);

    exit(1);
} catch (Throwable) {
    unset($password, $values);

    fwrite(STDERR, 'ERROR: DATABASE_CONFIGURATION_FAILED' . PHP_EOL);

    exit(1);
}
