<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Bootstrap\ApplicationBootstrap;
use Osumi\OsumiFramework\App\Infrastructure\Database\DatabaseDestructiveOperation;
use Osumi\OsumiFramework\ORM\ODB;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

umask(0077);

if ($argc !== 4) {
    fwrite(
        STDERR,
        'Usage: php scripts/check-destructive-database.php' .
            ' <profile> <role> <operation>' .
            PHP_EOL,
    );

    exit(1);
}

try {
    require_once dirname(__DIR__) . '/vendor/autoload.php';

    $profile = EnvironmentProfile::tryFrom($argv[1]);

    $role = DatabaseRole::tryFrom($argv[2]);

    $operation = DatabaseDestructiveOperation::tryFrom($argv[3]);

    if ($profile === null || $role === null || $operation === null) {
        fwrite(STDERR, 'ERROR: INVALID_ARGUMENTS' . PHP_EOL);

        exit(1);
    }

    $applicationRoot = realpath(dirname(__DIR__));

    if ($applicationRoot === false) {
        throw new RuntimeException('BOOTSTRAP_APPLICATION_ROOT_INVALID');
    }

    ApplicationBootstrap::initializeDestructiveDatabaseCli(
        $applicationRoot,
        $profile,
        $role,
        $operation,
    );

    $pdo = ODB::getInstance();

    $statement = $pdo->query(
        'SELECT
            DATABASE() AS database_name,
            CURRENT_USER() AS effective_user,
            CONNECTION_ID() AS connection_id',
    );

    $state = $statement->fetch(PDO::FETCH_ASSOC);

    $statement->closeCursor();

    if (!is_array($state)) {
        throw new RuntimeException('DATABASE_CONNECTION_STATE_UNAVAILABLE');
    }

    echo 'Profile: ' . $profile->value . PHP_EOL;
    echo 'Role: ' . $role->value . PHP_EOL;
    echo 'Operation: ' . $operation->value . PHP_EOL;

    echo 'Database: ' . $state['database_name'] . PHP_EOL;
    echo 'Effective user: ' . $state['effective_user'] . PHP_EOL;
    echo 'Connection ID: ' . $state['connection_id'] . PHP_EOL;

    echo 'PASS: Destructive operation policy verified' . PHP_EOL;
    echo 'PASS: Private database configuration verified' . PHP_EOL;
    echo 'PASS: Authorized database target verified' . PHP_EOL;
    echo 'PASS: Effective MariaDB session verified' . PHP_EOL;
    echo 'PASS: Effective MariaDB privilege policy verified' . PHP_EOL;

    echo 'PASS: No destructive operation executed' . PHP_EOL;

    echo 'Destructive database preflight: OK' . PHP_EOL;
} catch (Throwable $exception) {
    $message = $exception->getMessage();

    // Only application-defined diagnostic codes are exposed.
    if (
        !($exception instanceof RuntimeException) ||
        preg_match('/\A(?:DATABASE|CONFIG|BOOTSTRAP)_[A-Z0-9_]+\z/', $message) !== 1
    ) {
        $message = 'DATABASE_DESTRUCTIVE_PREFLIGHT_FAILED';
    }

    fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);

    exit(1);
}
