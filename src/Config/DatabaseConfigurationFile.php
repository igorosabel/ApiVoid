<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Config;

use JsonException;
use RuntimeException;
use SensitiveParameter;

/**
 * Reads and provisions private database configuration files.
 *
 * Database credentials are stored outside the application directory
 * and are selected using a validated environment and database role.
 */
final class DatabaseConfigurationFile {
    private const MAX_FILE_SIZE = 65536;

    /**
     * Read and validate a private database configuration file.
     *
     * @param ConfigurationGuard $guard Validated environment configuration.
     * @param DatabaseRole $role Required database execution role.
     * @return DatabaseConfiguration Validated database configuration.
     */
    public static function read(
        ConfigurationGuard $guard,
        DatabaseRole $role,
    ): DatabaseConfiguration {
        $path = self::resolvePath($guard, $role);

        $content = self::readPrivateFile($path);

        try {
            $values = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('DATABASE_FILE_JSON_INVALID');
        }

        if (!is_array($values) || array_is_list($values)) {
            throw new RuntimeException('DATABASE_FILE_OBJECT_REQUIRED');
        }

        $configuration = DatabaseConfiguration::fromArray($guard->getProfile(), $role, $values);

        // Revalidate the environment configuration after reading
        // the database credentials.
        $guard->load();

        return $configuration;
    }

    /**
     * Provision a new private database configuration file.
     *
     * Existing files are never overwritten.
     *
     * @param ConfigurationGuard $guard Validated environment configuration.
     * @param DatabaseRole $role Required database execution role.
     * @param array $values Complete private database configuration.
     * @return DatabaseConfiguration Provisioned database configuration.
     */
    public static function provision(
        ConfigurationGuard $guard,
        DatabaseRole $role,
        #[SensitiveParameter] array $values,
    ): DatabaseConfiguration {
        DatabaseConfiguration::fromArray($guard->getProfile(), $role, $values);

        $path = self::resolvePath($guard, $role);

        if (self::entryExists($path)) {
            throw new RuntimeException('DATABASE_FILE_ALREADY_EXISTS');
        }

        try {
            $content =
                json_encode(
                    $values,
                    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
                ) . PHP_EOL;
        } catch (JsonException) {
            throw new RuntimeException('DATABASE_FILE_ENCODING_FAILED');
        }

        if (strlen($content) > self::MAX_FILE_SIZE) {
            throw new RuntimeException('DATABASE_FILE_SIZE_INVALID');
        }

        $directory = dirname($path);

        $temporary = @tempnam($directory, '.database-config-');

        if ($temporary === false) {
            throw new RuntimeException('DATABASE_FILE_TEMPORARY_FAILED');
        }

        try {
            if (dirname($temporary) !== $directory || !@chmod($temporary, 0600)) {
                throw new RuntimeException('DATABASE_FILE_TEMPORARY_INVALID');
            }

            $written = @file_put_contents($temporary, $content);

            if ($written !== strlen($content)) {
                throw new RuntimeException('DATABASE_FILE_WRITE_FAILED');
            }

            if (self::readPrivateFile($temporary) !== $content) {
                throw new RuntimeException('DATABASE_FILE_WRITE_VERIFICATION_FAILED');
            }

            // Verify that the environment has not changed before
            // publishing the private configuration.
            $guard->load();

            // Creating a hard link publishes the complete file
            // without replacing an existing destination.
            if (!@link($temporary, $path)) {
                throw new RuntimeException('DATABASE_FILE_PUBLICATION_FAILED');
            }
        } finally {
            if (!@unlink($temporary)) {
                throw new RuntimeException('DATABASE_FILE_TEMPORARY_CLEANUP_FAILED');
            }
        }

        return self::read($guard, $role);
    }

    /**
     * Resolve the private database configuration path using
     * the validated environment configuration.
     *
     * @param ConfigurationGuard $guard Validated environment.
     * @param DatabaseRole $role Required database role.
     * @return string Canonical configuration file path.
     */
    private static function resolvePath(ConfigurationGuard $guard, DatabaseRole $role): string {
        $config = $guard->load();

        $directory = $config->getDir('app_config');

        if (
            !is_string($directory) ||
            !str_ends_with($directory, '/') ||
            realpath(rtrim($directory, '/')) !== rtrim($directory, '/')
        ) {
            throw new RuntimeException('DATABASE_FILE_DIRECTORY_INVALID');
        }

        return $directory . $role->getConfigurationFilename();
    }

    /**
     * Check whether any filesystem entry exists at a path,
     * including dangling symbolic links.
     *
     * @param string $path Filesystem entry path.
     * @return bool Whether an entry exists.
     */
    private static function entryExists(string $path): bool {
        clearstatcache(true, $path);

        return file_exists($path) || is_link($path);
    }

    /**
     * Read a private regular file and verify its filesystem identity.
     *
     * @param string $path Private configuration file.
     * @return string File content.
     */
    private static function readPrivateFile(string $path): string {
        clearstatcache(true, $path);

        $before = @lstat($path);

        if (
            $before === false ||
            realpath($path) !== $path ||
            is_link($path) ||
            !self::isValidPrivateFile($before)
        ) {
            throw new RuntimeException('DATABASE_FILE_INVALID');
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException('DATABASE_FILE_READ_FAILED');
        }

        try {
            $opened = fstat($handle);

            if (
                $opened === false ||
                !self::isValidPrivateFile($opened) ||
                !self::sameFileState($before, $opened)
            ) {
                throw new RuntimeException('DATABASE_FILE_CHANGED');
            }

            $content = stream_get_contents($handle, self::MAX_FILE_SIZE + 1);

            if (
                $content === false ||
                strlen($content) !== $opened['size'] ||
                strlen($content) > self::MAX_FILE_SIZE
            ) {
                throw new RuntimeException('DATABASE_FILE_READ_FAILED');
            }

            $after = fstat($handle);

            clearstatcache(true, $path);

            $current = @lstat($path);

            if (
                $after === false ||
                $current === false ||
                !self::sameFileState($opened, $after) ||
                !self::sameFileState($after, $current) ||
                realpath($path) !== $path ||
                is_link($path)
            ) {
                throw new RuntimeException('DATABASE_FILE_CHANGED');
            }

            return $content;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Verify private regular file metadata.
     *
     * @param array $stat Filesystem metadata.
     * @return bool Whether the file metadata is valid.
     */
    private static function isValidPrivateFile(array $stat): bool {
        return function_exists('posix_geteuid') &&
            posix_geteuid() !== 0 &&
            ($stat['mode'] & 0170000) === 0100000 &&
            ($stat['mode'] & 07777) === 0600 &&
            $stat['uid'] === posix_geteuid() &&
            $stat['nlink'] === 1 &&
            $stat['size'] >= 1 &&
            $stat['size'] <= self::MAX_FILE_SIZE;
    }

    /**
     * Compare filesystem identity and relevant file metadata.
     *
     * @param array $first Initial file metadata.
     * @param array $second Current file metadata.
     * @return bool Whether both states match.
     */
    private static function sameFileState(array $first, array $second): bool {
        foreach (
            ['dev', 'ino', 'mode', 'uid', 'gid', 'nlink', 'size', 'mtime', 'ctime']
            as $field
        ) {
            if ($first[$field] !== $second[$field]) {
                return false;
            }
        }

        return true;
    }
}
