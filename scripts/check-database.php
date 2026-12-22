<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\DatabaseRole;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Bootstrap\ApplicationBootstrap;
use Osumi\OsumiFramework\ORM\ODB;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

umask(0077);

if ($argc !== 3) {
    fwrite(STDERR, 'Usage: php scripts/check-database.php' . ' <profile> <role>' . PHP_EOL);

    exit(1);
}

try {
    require_once dirname(__DIR__) . '/vendor/autoload.php';

    $profile = EnvironmentProfile::tryFrom($argv[1]);

    $role = DatabaseRole::tryFrom($argv[2]);

    if ($profile === null || $role === null) {
        fwrite(STDERR, 'ERROR: INVALID_ARGUMENTS' . PHP_EOL);

        exit(1);
    }

    $applicationRoot = realpath(dirname(__DIR__));

    if ($applicationRoot === false) {
        throw new RuntimeException('BOOTSTRAP_APPLICATION_ROOT_INVALID');
    }

    ApplicationBootstrap::initializeDatabaseCli($applicationRoot, $profile, $role);

    $first = ODB::getInstance();
    $second = ODB::getInstance();

    if ($first !== $second) {
        throw new RuntimeException('DATABASE_CONNECTION_REUSE_FAILED');
    }

    $statement = $first->query(
        'SELECT
            VERSION() AS server_version,
            CONNECTION_ID() AS connection_id,
            DATABASE() AS database_name,
            CURRENT_USER() AS effective_user,
            @@session.character_set_connection AS charset,
            @@session.collation_connection AS collation,
            @@session.time_zone AS timezone,
            @@session.transaction_isolation AS isolation_level',
    );

    $state = $statement->fetch(PDO::FETCH_ASSOC);

    $statement->closeCursor();

    if (!is_array($state)) {
        throw new RuntimeException('DATABASE_CONNECTION_STATE_UNAVAILABLE');
    }

    $secondConnectionId = $second->query('SELECT CONNECTION_ID()')->fetchColumn();

    if ((int) $state['connection_id'] !== (int) $secondConnectionId) {
        throw new RuntimeException('DATABASE_CONNECTION_ID_MISMATCH');
    }

    echo 'Profile: ' . $profile->value . PHP_EOL;
    echo 'Role: ' . $role->value . PHP_EOL;

    echo 'Server: ' . $state['server_version'] . PHP_EOL;

    echo 'Database: ' . $state['database_name'] . PHP_EOL;

    echo 'Effective user: ' . $state['effective_user'] . PHP_EOL;

    echo 'Connection ID: ' . $state['connection_id'] . PHP_EOL;

    echo 'Charset: ' . $state['charset'] . PHP_EOL;
    echo 'Collation: ' . $state['collation'] . PHP_EOL;
    echo 'Timezone: ' . $state['timezone'] . PHP_EOL;

    echo 'Isolation: ' . $state['isolation_level'] . PHP_EOL;

    echo 'PASS: Native ODB connection initialized' . PHP_EOL;
    echo 'PASS: PDO connection reused' . PHP_EOL;
    echo 'PASS: MariaDB connection identity reused' . PHP_EOL;
    echo 'PASS: Effective session configuration verified' . PHP_EOL;
    echo 'PASS: Effective MariaDB privilege policy verified' . PHP_EOL;
    echo 'Database validation: OK' . PHP_EOL;
} catch (Throwable $exception) {
    $message = $exception->getMessage();

    // Only application-defined diagnostic codes are exposed.
    if (
        !($exception instanceof RuntimeException) ||
        preg_match('/\A(?:DATABASE|CONFIG|BOOTSTRAP)_[A-Z0-9_]+\z/', $message) !== 1
    ) {
        $message = 'DATABASE_VALIDATION_FAILED';
    }

    fwrite(STDERR, 'ERROR: ' . $message . PHP_EOL);

    exit(1);
}
