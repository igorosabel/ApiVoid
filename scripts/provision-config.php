<?php

declare(strict_types=1);

use Osumi\OsumiFramework\App\Config\EnvironmentProfile;

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require_once dirname(__DIR__) . '/src/Config/EnvironmentProfile.php';

/**
 * Read a versioned configuration template.
 *
 * @param string $path Template file path.
 * @return array Template configuration.
 */
function readTemplate(string $path): array {
    if (is_link($path) || !is_file($path) || !is_readable($path)) {
        throw new RuntimeException('Configuration template is not available.');
    }

    $content = file_get_contents($path);

    if ($content === false) {
        throw new RuntimeException('Unable to read configuration template.');
    }

    $config = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

    if (!is_array($config) || array_is_list($config)) {
        throw new RuntimeException('Invalid configuration template.');
    }

    return $config;
}

/**
 * Check whether a filesystem entry already exists.
 *
 * This also detects dangling symbolic links.
 *
 * @param string $path Filesystem entry path.
 * @return bool Whether the entry exists.
 */
function entryExists(string $path): bool {
    clearstatcache(true, $path);

    return file_exists($path) || is_link($path);
}

/**
 * Validate the external data root.
 *
 * The data root must be an absolute path outside the application,
 * with an existing canonical parent directory.
 *
 * @param string $dataRoot Requested data root.
 * @param string $applicationRoot Application root.
 * @return void
 */
function validateDataRoot(string $dataRoot, string $applicationRoot): void {
    if (!str_starts_with($dataRoot, '/') || str_contains($dataRoot, "\0")) {
        throw new RuntimeException('Data root must be an absolute path.');
    }

    $parent = dirname($dataRoot);
    $name = basename($dataRoot);

    if (
        $parent === '/' ||
        realpath($parent) !== $parent ||
        preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $name) !== 1 ||
        $dataRoot !== $parent . '/' . $name
    ) {
        throw new RuntimeException('Data root path is not canonical.');
    }

    if (
        str_starts_with($dataRoot . '/', $applicationRoot . '/') ||
        str_starts_with($applicationRoot . '/', $dataRoot . '/')
    ) {
        throw new RuntimeException('Data root must be separate from the application directory.');
    }

    if (is_link($dataRoot)) {
        throw new RuntimeException('Data root cannot be a symbolic link.');
    }
}

/**
 * Create or validate a private directory.
 *
 * Existing directories must already have the expected owner,
 * permissions and canonical path.
 *
 * @param string $path Directory path.
 * @return void
 */
function ensurePrivateDirectory(string $path): void {
    if (!entryExists($path) && !@mkdir($path, 0700)) {
        throw new RuntimeException('Unable to create private directory.');
    }

    clearstatcache(true, $path);

    if (is_link($path) || !is_dir($path) || realpath($path) !== $path) {
        throw new RuntimeException('Invalid private directory.');
    }

    $permissions = fileperms($path);
    $owner = fileowner($path);

    if (
        $permissions === false ||
        ($permissions & 07777) !== 0700 ||
        $owner !== posix_geteuid() ||
        !is_readable($path) ||
        !is_writable($path) ||
        !is_executable($path)
    ) {
        throw new RuntimeException('Private directory ownership or permissions are invalid.');
    }
}

/**
 * Write a new private JSON configuration file.
 *
 * The complete file is prepared in the destination directory
 * before publication. Existing destination files are never replaced.
 *
 * @param string $path Destination file.
 * @param array $config Configuration values.
 * @return void
 */
function writeNewConfiguration(string $path, array $config): void {
    if (entryExists($path)) {
        throw new RuntimeException('Configuration already exists. Refusing to overwrite it.');
    }

    $content =
        json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) .
        PHP_EOL;

    $directory = dirname($path);

    $temporary = @tempnam($directory, '.config-');

    if ($temporary === false) {
        throw new RuntimeException('Unable to create temporary configuration file.');
    }

    try {
        if (dirname($temporary) !== $directory || !@chmod($temporary, 0600)) {
            throw new RuntimeException('Unable to secure temporary configuration file.');
        }

        $written = file_put_contents($temporary, $content);

        if ($written !== strlen($content)) {
            throw new RuntimeException('Unable to write complete configuration file.');
        }

        if (!@link($temporary, $path)) {
            throw new RuntimeException('Unable to publish configuration without overwriting.');
        }
    } finally {
        @unlink($temporary);
    }
}

/**
 * Provision an ApiVoid installation.
 *
 * @param EnvironmentProfile $profile Selected environment.
 * @param string $dataRoot External private data root.
 * @return void
 */
function provision(EnvironmentProfile $profile, string $dataRoot): void {
    $applicationRoot = realpath(dirname(__DIR__));

    if ($applicationRoot === false) {
        throw new RuntimeException('Unable to resolve application root.');
    }

    $localConfigDirectory = $applicationRoot . '/src/Config';

    if (
        !is_dir($localConfigDirectory) ||
        realpath($localConfigDirectory) !== $localConfigDirectory
    ) {
        throw new RuntimeException('Invalid application configuration directory.');
    }

    $localConfig = $localConfigDirectory . '/Config.json';

    if (entryExists($localConfig)) {
        throw new RuntimeException('Local configuration already exists. Refusing to overwrite it.');
    }

    validateDataRoot($dataRoot, $applicationRoot);

    $common = readTemplate($localConfigDirectory . '/Config.example.json');

    $overlay = readTemplate($localConfigDirectory . '/Config_' . $profile->value . '.example.json');

    $commonFields = [
        'name',
        'timezone',
        'lang',
        'use-session',
        'allow-cross-origin',
        'log_level',
        'log',
        'cookies',
    ];

    if (
        count($common) !== count($commonFields) ||
        array_diff(array_keys($common), $commonFields) !== []
    ) {
        throw new RuntimeException('Unexpected common configuration fields.');
    }

    if (
        count($overlay) !== 2 ||
        ($overlay['log_level'] ?? null) !== $profile->getDefaultLogLevel() ||
        !is_array($overlay['extra'] ?? null) ||
        count($overlay['extra']) !== 2 ||
        ($overlay['extra']['configuration_profile'] ?? null) !== $profile->value ||
        ($overlay['extra']['configuration_version'] ?? null) !== 1
    ) {
        throw new RuntimeException('Environment template identity is invalid.');
    }

    $profileRoot = $dataRoot . '/' . $profile->value;
    $configDirectory = $profileRoot . '/config';
    $storageDirectory = $profileRoot . '/storage';

    $externalConfig = $configDirectory . '/Config_' . $profile->value . '.json';

    ensurePrivateDirectory($dataRoot);
    ensurePrivateDirectory($profileRoot);
    ensurePrivateDirectory($configDirectory);

    if (entryExists($externalConfig)) {
        throw new RuntimeException(
            'External configuration already exists. Refusing to overwrite it.',
        );
    }

    ensurePrivateDirectory($storageDirectory);

    foreach (['cache', 'export', 'logs', 'tmp'] as $directory) {
        ensurePrivateDirectory($storageDirectory . '/' . $directory);
    }

    $common['environment'] = $profile->value;

    $common['dir'] = [
        'app_config' => $configDirectory . '/',
        'app_storage' => $storageDirectory . '/',
        'ofw' => $storageDirectory . '/',
        'ofw_cache' => $storageDirectory . '/cache/',
        'ofw_export' => $storageDirectory . '/export/',
        'ofw_logs' => $storageDirectory . '/logs/',
        'ofw_tmp' => $storageDirectory . '/tmp/',
    ];

    writeNewConfiguration($externalConfig, $overlay);

    // Publish the local selector only after the external
    // configuration has been created successfully.
    writeNewConfiguration($localConfig, $common);

    echo 'Profile: ' . $profile->value . PHP_EOL;
    echo 'Data root: ' . $dataRoot . PHP_EOL;
    echo 'External configuration created.' . PHP_EOL;
    echo 'Local configuration created.' . PHP_EOL;
    echo 'Storage directories prepared.' . PHP_EOL;
    echo 'Provisioning completed.' . PHP_EOL;
}

if ($argc !== 3 || !function_exists('posix_geteuid') || posix_geteuid() === 0) {
    fwrite(
        STDERR,
        'Usage: php scripts/provision-config.php' . ' <profile> <absolute-data-root>' . PHP_EOL,
    );

    exit(1);
}

$profile = EnvironmentProfile::tryFrom($argv[1]);

if ($profile === null) {
    fwrite(STDERR, 'Invalid environment profile.' . PHP_EOL);

    exit(1);
}

umask(0077);

try {
    provision($profile, $argv[2]);
} catch (RuntimeException $exception) {
    fwrite(STDERR, 'ERROR: ' . $exception->getMessage() . PHP_EOL);

    exit(1);
} catch (Throwable) {
    fwrite(STDERR, 'ERROR: Configuration provisioning failed.' . PHP_EOL);

    exit(1);
}
