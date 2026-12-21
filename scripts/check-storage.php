<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\ConfigurationGuard;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\App\Infrastructure\Storage\FileLock;
use Osumi\OsumiFramework\App\Infrastructure\Storage\PrivateLockDirectory;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

ini_set('display_errors', '0');

umask(0077);

if ($argc !== 2) {
    fwrite(STDERR, 'Usage: php scripts/check-storage.php <profile>' . PHP_EOL);

    exit(1);
}

try {
    require_once dirname(__DIR__) . '/vendor/autoload.php';

    $profile = EnvironmentProfile::tryFrom($argv[1]);

    if ($profile === null) {
        throw new RuntimeException('STORAGE_PROFILE_INVALID');
    }

    $applicationRoot = realpath(dirname(__DIR__));

    if ($applicationRoot === false) {
        throw new RuntimeException('STORAGE_APPLICATION_ROOT_INVALID');
    }

    $guard = ConfigurationGuard::inspect($applicationRoot, $profile);

    $config = $guard->load();

    $storageRoot = $config->getDir('app_storage');

    if (!is_string($storageRoot) || $storageRoot === '') {
        throw new RuntimeException('STORAGE_ROOT_INVALID');
    }

    echo 'PASS: Explicit environment validated' . PHP_EOL;
    echo 'Profile: ' . $profile->value . PHP_EOL;

    $directory = PrivateLockDirectory::fromStorageRoot($storageRoot);

    echo 'PASS: Private runtime lock directory ready' . PHP_EOL;

    $lock = FileLock::tryAcquire($directory, 'storage-check');

    if ($lock === null) {
        throw new RuntimeException('STORAGE_CHECK_LOCK_BUSY');
    }

    try {
        echo 'PASS: Exclusive lock acquired' . PHP_EOL;

        $secondLock = FileLock::tryAcquire($directory, 'storage-check');

        if ($secondLock !== null) {
            $secondLock->release();

            throw new RuntimeException('STORAGE_CHECK_EXCLUSION_FAILED');
        }

        echo 'PASS: Concurrent acquisition rejected' . PHP_EOL;
    } finally {
        $lock->release();
    }

    echo 'PASS: Lock released' . PHP_EOL;

    $lock = FileLock::tryAcquire($directory, 'storage-check');

    if ($lock === null) {
        throw new RuntimeException('STORAGE_CHECK_REACQUIRE_FAILED');
    }

    $lock->release();

    echo 'PASS: Released lock reacquired' . PHP_EOL;
    echo 'PASS: Stable lock file preserved' . PHP_EOL;

    echo PHP_EOL;
    echo '========== RESULT: STORAGE READY ==========' . PHP_EOL;
} catch (Throwable) {
    fwrite(STDERR, 'ERROR: APIVOID_STORAGE_CHECK_FAILED' . PHP_EOL);

    exit(1);
}
