<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\ConfigurationGuard;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';

if ($argc !== 2) {
    fwrite(STDERR, 'Usage: php scripts/check-config.php <profile>' . PHP_EOL);

    exit(1);
}

$profile = EnvironmentProfile::tryFrom($argv[1]);

if ($profile === null) {
    fwrite(STDERR, 'Invalid environment profile.' . PHP_EOL);

    exit(1);
}

try {
    $applicationRoot = realpath(dirname(__DIR__));

    if ($applicationRoot === false) {
        throw new RuntimeException('CONFIG_APPLICATION_ROOT_INVALID');
    }

    $guard = ConfigurationGuard::inspect($applicationRoot, $profile);

    $config = $guard->load();

    echo 'Profile: ' . $guard->getProfile()->value . PHP_EOL;

    echo 'Configuration version: ' . $config->getExtra('configuration_version') . PHP_EOL;

    echo 'Configuration validation: OK' . PHP_EOL;
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . PHP_EOL);

    exit(1);
} catch (Throwable) {
    fwrite(STDERR, 'ERROR: CONFIG_VALIDATION_FAILED' . PHP_EOL);

    exit(1);
}
