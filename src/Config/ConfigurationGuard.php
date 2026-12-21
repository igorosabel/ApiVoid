<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Config;

use JsonException;
use Osumi\OsumiFramework\Core\OConfig;
use RuntimeException;
use Throwable;

/**
 * Validates application configuration before framework initialization.
 *
 * The guard enforces explicit environment selection, private
 * configuration files and consistency with the effective OConfig.
 */
final readonly class ConfigurationGuard {
    private const CONFIGURATION_VERSION = 1;

    private const MAX_CONFIG_FILE_SIZE = 65536;

    private const COMMON_CONFIGURATION = [
        'name' => 'ApiVoid',
        'timezone' => 'UTC',
        'lang' => 'en',
        'use-session' => false,
        'allow-cross-origin' => false,
        'log_level' => 'ERROR',
        'log' => [
            'name' => 'apivoid',
            'max_file_size' => 10,
            'max_num_files' => 3,
        ],
        'cookies' => [
            'prefix' => '',
            'url' => '',
            'path' => '/',
            'secure' => true,
            'http_only' => true,
            'same_site' => 'Strict',
        ],
    ];

    /**
     * Create a validated configuration snapshot.
     *
     * @param string $applicationRoot Canonical application root.
     * @param EnvironmentProfile $profile Selected profile.
     * @param array $directories Validated configuration directories.
     * @param string $selectorHash Local configuration SHA-256.
     * @param string $overlayHash External configuration SHA-256.
     */
    private function __construct(
        private string $applicationRoot,
        private EnvironmentProfile $profile,
        private array $directories,
        private string $selectorHash,
        private string $overlayHash,
    ) {}

    /**
     * Get the validated environment profile.
     *
     * @return EnvironmentProfile Selected profile.
     */
    public function getProfile(): EnvironmentProfile {
        return $this->profile;
    }

    /**
     * Validate the local selector and required external configuration.
     *
     * No framework configuration is loaded during this stage.
     *
     * @param string $applicationRoot Canonical application root.
     * @param EnvironmentProfile|null $expectedProfile Explicit expected profile.
     * @return self Validated configuration snapshot.
     */
    public static function inspect(
        string $applicationRoot,
        ?EnvironmentProfile $expectedProfile = null,
    ): self {
        clearstatcache(true);

        if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
            throw new RuntimeException('CONFIG_RUNTIME_USER_INVALID');
        }

        if (!is_dir($applicationRoot) || realpath($applicationRoot) !== $applicationRoot) {
            throw new RuntimeException('CONFIG_APPLICATION_ROOT_INVALID');
        }

        $selectorPath = $applicationRoot . '/src/Config/Config.json';

        $selectorContent = self::readPrivateFile($selectorPath);
        $selector = self::decodeConfiguration($selectorContent);

        $environment = $selector['environment'] ?? null;

        if (!is_string($environment)) {
            throw new RuntimeException('CONFIG_PROFILE_REQUIRED');
        }

        $profile = EnvironmentProfile::tryFrom($environment);

        if ($profile === null) {
            throw new RuntimeException('CONFIG_PROFILE_INVALID');
        }

        if ($expectedProfile !== null && $profile !== $expectedProfile) {
            throw new RuntimeException('CONFIG_PROFILE_MISMATCH');
        }

        $directories = $selector['dir'] ?? null;

        if (!is_array($directories)) {
            throw new RuntimeException('CONFIG_DIRECTORIES_INVALID');
        }

        $common = $selector;

        unset($common['environment'], $common['dir']);

        if (!self::sameConfiguration($common, self::COMMON_CONFIGURATION)) {
            throw new RuntimeException('CONFIG_COMMON_INVALID');
        }

        $validatedDirectories = self::validateDirectories($applicationRoot, $profile, $directories);

        $overlayPath = $validatedDirectories['app_config'] . 'Config_' . $profile->value . '.json';

        $overlayContent = self::readPrivateFile($overlayPath);
        $overlay = self::decodeConfiguration($overlayContent);

        $expectedOverlay = [
            'log_level' => $profile->getDefaultLogLevel(),
            'extra' => [
                'configuration_profile' => $profile->value,
                'configuration_version' => self::CONFIGURATION_VERSION,
            ],
        ];

        if (!self::sameConfiguration($overlay, $expectedOverlay)) {
            throw new RuntimeException('CONFIG_OVERLAY_INVALID');
        }

        return new self(
            $applicationRoot,
            $profile,
            $validatedDirectories,
            hash('sha256', $selectorContent),
            hash('sha256', $overlayContent),
        );
    }

    /**
     * Load OConfig using a previously validated configuration.
     *
     * @return OConfig Verified framework configuration.
     */
    public function load(): OConfig {
        try {
            $config = new OConfig($this->applicationRoot . '/');
        } catch (Throwable) {
            throw new RuntimeException('CONFIG_FRAMEWORK_LOAD_FAILED');
        }

        $this->assertEffective($config);

        return $config;
    }

    /**
     * Verify the configuration effectively loaded by Osumi Framework.
     *
     * @param OConfig $config Effective framework configuration.
     * @return void
     */
    public function assertEffective(OConfig $config): void {
        $current = self::inspect($this->applicationRoot, $this->profile);

        if (
            $current->selectorHash !== $this->selectorHash ||
            $current->overlayHash !== $this->overlayHash
        ) {
            throw new RuntimeException('CONFIG_CHANGED');
        }

        if (
            $config->getEnvironment() !== $this->profile->value ||
            $config->getExtra('configuration_profile') !== $this->profile->value ||
            $config->getExtra('configuration_version') !== self::CONFIGURATION_VERSION ||
            $config->getName() !== 'ApiVoid' ||
            $config->getTimezone() !== 'UTC' ||
            $config->getLang() !== 'en' ||
            $config->getUseSession() ||
            $config->getAllowCrossOrigin() ||
            $config->getLog('name') !== 'apivoid' ||
            $config->getLog('level') !== $this->profile->getDefaultLogLevel() ||
            $config->getLog('max_file_size') !== 10 ||
            $config->getLog('max_num_files') !== 3 ||
            $config->getCookiePrefix() !== '' ||
            $config->getCookieUrl() !== '' ||
            $config->getCookiePath() !== '/' ||
            !$config->getCookieSecure() ||
            !$config->getCookieHttpOnly() ||
            $config->getCookieSameSite() !== 'Strict'
        ) {
            throw new RuntimeException('CONFIG_EFFECTIVE_INVALID');
        }

        foreach ($this->directories as $name => $path) {
            if ($config->getDir($name) !== $path) {
                throw new RuntimeException('CONFIG_EFFECTIVE_DIRECTORY_INVALID');
            }
        }

        foreach (['host', 'user', 'pass', 'name'] as $field) {
            if ($config->getDB($field) !== '') {
                throw new RuntimeException('CONFIG_UNEXPECTED_DATABASE');
            }
        }
    }

    /**
     * Read a private regular configuration file.
     *
     * @param string $path Configuration file path.
     * @return string File content.
     */
    private static function readPrivateFile(string $path): string {
        clearstatcache(true);

        $stat = @lstat($path);

        if (
            $stat === false ||
            is_link($path) ||
            !is_file($path) ||
            realpath($path) !== $path ||
            ($stat['mode'] & 07777) !== 0600 ||
            $stat['uid'] !== posix_geteuid() ||
            $stat['nlink'] !== 1 ||
            $stat['size'] < 1 ||
            $stat['size'] > self::MAX_CONFIG_FILE_SIZE ||
            !is_readable($path)
        ) {
            throw new RuntimeException('CONFIG_FILE_INVALID');
        }

        $content = @file_get_contents($path, false, null, 0, self::MAX_CONFIG_FILE_SIZE + 1);

        if (
            $content === false ||
            $content === '' ||
            strlen($content) > self::MAX_CONFIG_FILE_SIZE
        ) {
            throw new RuntimeException('CONFIG_FILE_READ_FAILED');
        }

        return $content;
    }

    /**
     * Decode a JSON configuration object.
     *
     * @param string $content JSON configuration content.
     * @return array Decoded configuration.
     */
    private static function decodeConfiguration(string $content): array {
        try {
            $config = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('CONFIG_JSON_INVALID');
        }

        if (!is_array($config) || array_is_list($config)) {
            throw new RuntimeException('CONFIG_OBJECT_REQUIRED');
        }

        return $config;
    }

    /**
     * Validate all configured external directories.
     *
     * @param string $applicationRoot Application root.
     * @param EnvironmentProfile $profile Selected profile.
     * @param array $directories Configured directory mappings.
     * @return array Validated directory mappings.
     */
    private static function validateDirectories(
        string $applicationRoot,
        EnvironmentProfile $profile,
        array $directories,
    ): array {
        $configDirectory = $directories['app_config'] ?? null;
        $suffix = '/' . $profile->value . '/config/';

        if (
            !is_string($configDirectory) ||
            !str_starts_with($configDirectory, '/') ||
            !str_ends_with($configDirectory, $suffix)
        ) {
            throw new RuntimeException('CONFIG_PROFILE_PATH_INVALID');
        }

        $dataRoot = substr($configDirectory, 0, -strlen($suffix));

        if (
            $dataRoot === '' ||
            str_contains($dataRoot, "\0") ||
            realpath($dataRoot) !== $dataRoot ||
            str_starts_with($dataRoot . '/', $applicationRoot . '/') ||
            str_starts_with($applicationRoot . '/', $dataRoot . '/')
        ) {
            throw new RuntimeException('CONFIG_DATA_ROOT_INVALID');
        }

        $profileRoot = $dataRoot . '/' . $profile->value;
        $storage = $profileRoot . '/storage/';

        $expected = [
            'app_config' => $profileRoot . '/config/',
            'app_storage' => $storage,
            'ofw' => $storage,
            'ofw_cache' => $storage . 'cache/',
            'ofw_export' => $storage . 'export/',
            'ofw_logs' => $storage . 'logs/',
            'ofw_tmp' => $storage . 'tmp/',
        ];

        if (!self::sameConfiguration($directories, $expected)) {
            throw new RuntimeException('CONFIG_DIRECTORIES_INVALID');
        }

        self::assertPrivateDirectory($dataRoot);
        self::assertPrivateDirectory($profileRoot);

        foreach (array_unique($expected) as $path) {
            self::assertPrivateDirectory(rtrim($path, '/'));
        }

        return $expected;
    }

    /**
     * Verify a canonical private directory.
     *
     * @param string $path Directory path.
     * @return void
     */
    private static function assertPrivateDirectory(string $path): void {
        clearstatcache(true);

        $stat = @lstat($path);

        if (
            $stat === false ||
            is_link($path) ||
            !is_dir($path) ||
            realpath($path) !== $path ||
            ($stat['mode'] & 07777) !== 0700 ||
            $stat['uid'] !== posix_geteuid() ||
            !is_readable($path) ||
            !is_writable($path) ||
            !is_executable($path)
        ) {
            throw new RuntimeException('CONFIG_DIRECTORY_INVALID');
        }
    }

    /**
     * Compare configuration structures without coercion.
     *
     * Object property ordering does not affect the comparison.
     *
     * @param array $actual Actual configuration.
     * @param array $expected Expected configuration.
     * @return bool Whether both structures match.
     */
    private static function sameConfiguration(array $actual, array $expected): bool {
        return self::normalize($actual) === self::normalize($expected);
    }

    /**
     * Normalize configuration object key ordering.
     *
     * @param array $config Configuration structure.
     * @return array Normalized configuration.
     */
    private static function normalize(array $config): array {
        ksort($config);

        foreach ($config as $key => $value) {
            if (is_array($value)) {
                $config[$key] = self::normalize($value);
            }
        }

        return $config;
    }
}
