<?php

declare(strict_types=1);

namespace Osumi\OsumiFramework\App\Tests\Integration\Configuration;

use Osumi\OsumiFramework\App\Config\ConfigurationGuard;
use Osumi\OsumiFramework\App\Config\EnvironmentProfile;
use Osumi\OsumiFramework\Core\OConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Integration tests for environment provisioning and configuration validation.
 */
final class ConfigurationGuardTest extends TestCase {
    private string $applicationRoot;

    private ?string $fixtureRoot = null;

    /**
     * Prepare an independent temporary test directory.
     *
     * @return void
     */
    protected function setUp(): void {
        parent::setUp();

        $this->applicationRoot = dirname(__DIR__, 3);

        $temporaryRoot = realpath(sys_get_temp_dir());

        self::assertIsString($temporaryRoot);

        $path = $temporaryRoot . '/apivoid-config-' . bin2hex(random_bytes(16));

        self::assertTrue(mkdir($path, 0700));

        $this->fixtureRoot = $path;
    }

    /**
     * Remove only the temporary directory created by this test.
     *
     * Symbolic links are removed without traversing their targets.
     *
     * @return void
     */
    protected function tearDown(): void {
        try {
            if ($this->fixtureRoot !== null) {
                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator(
                        $this->fixtureRoot,
                        RecursiveDirectoryIterator::SKIP_DOTS,
                    ),
                    RecursiveIteratorIterator::CHILD_FIRST,
                );

                foreach ($iterator as $entry) {
                    $path = $entry->getPathname();

                    if ($entry->isLink() || !$entry->isDir()) {
                        self::assertTrue(unlink($path));
                    } else {
                        self::assertTrue(rmdir($path));
                    }
                }

                self::assertTrue(rmdir($this->fixtureRoot));
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Provide every supported environment profile.
     *
     * @return iterable<string, array{EnvironmentProfile}>
     */
    public static function profileProvider(): iterable {
        foreach (EnvironmentProfile::cases() as $profile) {
            yield $profile->value => [$profile];
        }
    }

    /**
     * Verify provisioning and effective configuration for each profile.
     *
     * @param EnvironmentProfile $profile Environment under test.
     * @return void
     */
    #[DataProvider('profileProvider')]
    public function testProvisionAndLoadEachProfile(EnvironmentProfile $profile): void {
        [$application, $data] = $this->provisionFixture($profile);

        $guard = ConfigurationGuard::inspect($application, $profile);

        $config = $guard->load();

        self::assertSame($profile, $guard->getProfile());
        self::assertSame($profile->value, $config->getEnvironment());

        self::assertSame($profile->value, $config->getExtra('configuration_profile'));

        self::assertSame(1, $config->getExtra('configuration_version'));

        self::assertSame($profile->getDefaultLogLevel(), $config->getLog('level'));

        self::assertSame('UTC', $config->getTimezone());
        self::assertFalse($config->getUseSession());
        self::assertFalse($config->getAllowCrossOrigin());
        self::assertTrue($config->getCookieSecure());
        self::assertTrue($config->getCookieHttpOnly());
        self::assertSame('Strict', $config->getCookieSameSite());

        $storage = $data . '/' . $profile->value . '/storage/';

        self::assertSame($storage, $config->getDir('app_storage'));

        foreach (['cache', 'export', 'logs', 'tmp'] as $directory) {
            self::assertSame($storage . $directory . '/', $config->getDir('ofw_' . $directory));

            self::assertSame(0700, fileperms($storage . $directory) & 0777);
        }

        self::assertSame(0600, fileperms($this->selectorPath($application)) & 0777);

        self::assertSame(0600, fileperms($this->overlayPath($data, $profile)) & 0777);

        foreach (['host', 'user', 'pass', 'name'] as $field) {
            self::assertSame('', $config->getDB($field));
        }
    }

    /**
     * Verify that all profiles use independent storage paths.
     *
     * @return void
     */
    public function testProfilesHaveIndependentStorage(): void {
        $storagePaths = [];

        foreach (EnvironmentProfile::cases() as $profile) {
            [$application] = $this->provisionFixture($profile);

            $config = ConfigurationGuard::inspect($application, $profile)->load();

            $storage = $config->getDir('app_storage');

            self::assertIsString($storage);

            $storagePaths[$profile->value] = $storage;
        }

        self::assertCount(5, array_unique($storagePaths));

        $marker = 'configuration-test-marker';

        self::assertNotFalse(
            file_put_contents($storagePaths['development'] . $marker, 'synthetic development data'),
        );

        foreach ($storagePaths as $profile => $storage) {
            if ($profile !== 'development') {
                self::assertFileDoesNotExist($storage . $marker);
            }
        }
    }

    /**
     * Verify that provisioning cannot replace an existing configuration.
     *
     * @return void
     */
    public function testProvisioningRefusesOverwriteAndProfileSwitch(): void {
        [$application, $data] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        $selector = $this->selectorPath($application);

        $overlay = $this->overlayPath($data, EnvironmentProfile::DEVELOPMENT);

        $selectorHash = hash_file('sha256', $selector);
        $overlayHash = hash_file('sha256', $overlay);

        foreach ([EnvironmentProfile::DEVELOPMENT, EnvironmentProfile::PRODUCTION] as $profile) {
            [$status, , $error] = $this->runProvisioning($application, $data, $profile);

            self::assertSame(1, $status);

            self::assertStringContainsString('Refusing to overwrite it.', $error);
        }

        self::assertSame($selectorHash, hash_file('sha256', $selector));

        self::assertSame($overlayHash, hash_file('sha256', $overlay));

        self::assertDirectoryDoesNotExist($data . '/production');
    }

    /**
     * Verify that an explicitly expected profile must match.
     *
     * @return void
     */
    public function testIncorrectExpectedProfileIsRejected(): void {
        [$application] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        $this->assertRejected(
            static fn() => ConfigurationGuard::inspect(
                $application,
                EnvironmentProfile::PRODUCTION,
            ),
            'CONFIG_PROFILE_MISMATCH',
        );
    }

    /**
     * Verify that a missing profile cannot use an implicit default.
     *
     * @return void
     */
    public function testMissingProfileIsRejected(): void {
        [$application] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        $path = $this->selectorPath($application);
        $config = $this->readConfig($path);

        unset($config['environment']);

        $this->writeConfig($path, $config);

        $this->assertRejected(
            static fn() => ConfigurationGuard::inspect($application),
            'CONFIG_PROFILE_REQUIRED',
        );
    }

    /**
     * Provide invalid selector modifications.
     *
     * @return iterable<string, array{array, string}>
     */
    public static function invalidSelectorProvider(): iterable {
        yield 'unknown profile' => [['environment' => 'unknown'], 'CONFIG_PROFILE_INVALID'];

        yield 'null profile' => [['environment' => null], 'CONFIG_PROFILE_REQUIRED'];

        yield 'integer profile' => [['environment' => 1], 'CONFIG_PROFILE_REQUIRED'];

        yield 'wildcard CORS' => [['allow-cross-origin' => true], 'CONFIG_COMMON_INVALID'];

        yield 'framework sessions' => [['use-session' => true], 'CONFIG_COMMON_INVALID'];

        yield 'incorrect timezone' => [['timezone' => 'Europe/Madrid'], 'CONFIG_COMMON_INVALID'];

        yield 'unknown field' => [['unexpected_option' => true], 'CONFIG_COMMON_INVALID'];

        yield 'unexpected database' => [
            ['db' => ['name' => 'synthetic_database']],
            'CONFIG_COMMON_INVALID',
        ];

        yield 'incorrect storage path' => [
            ['dir' => ['ofw_logs' => '/tmp/']],
            'CONFIG_DIRECTORIES_INVALID',
        ];
    }

    /**
     * Verify that invalid selector values are rejected.
     *
     * @param array $changes Synthetic selector modifications.
     * @param string $error Expected error code.
     * @return void
     */
    #[DataProvider('invalidSelectorProvider')]
    public function testInvalidSelectorIsRejected(array $changes, string $error): void {
        [$application] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        $path = $this->selectorPath($application);

        $config = array_replace_recursive($this->readConfig($path), $changes);

        $this->writeConfig($path, $config);

        $this->assertRejected(static fn() => ConfigurationGuard::inspect($application), $error);
    }

    /**
     * Provide invalid external configuration modifications.
     *
     * @return iterable<string, array{array}>
     */
    public static function invalidOverlayProvider(): iterable {
        yield 'incorrect identity' => [
            [
                'extra' => [
                    'configuration_profile' => 'production',
                ],
            ],
        ];

        yield 'unsupported version' => [
            [
                'extra' => [
                    'configuration_version' => 999,
                ],
            ],
        ];

        yield 'incorrect logging level' => [
            [
                'log_level' => 'ALL',
            ],
        ];

        yield 'unexpected database configuration' => [
            [
                'db' => [
                    'name' => 'synthetic_database',
                ],
            ],
        ];
    }

    /**
     * Verify rejection of invalid overlay properties.
     *
     * @param array $changes Synthetic overlay modifications.
     * @return void
     */
    #[DataProvider('invalidOverlayProvider')]
    public function testInvalidOverlayIsRejected(array $changes): void {
        [$application, $data] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        $path = $this->overlayPath($data, EnvironmentProfile::DEVELOPMENT);

        $config = array_replace_recursive($this->readConfig($path), $changes);

        $this->writeConfig($path, $config);

        $this->assertRejected(
            static fn() => ConfigurationGuard::inspect($application),
            'CONFIG_OVERLAY_INVALID',
        );
    }

    /**
     * Verify that ApiVoid rejects the native framework fallback.
     *
     * @return void
     */
    public function testMissingOverlayCannotFallBack(): void {
        [$application, $data] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        self::assertTrue(unlink($this->overlayPath($data, EnvironmentProfile::DEVELOPMENT)));

        $native = new OConfig($application . '/');

        self::assertNull($native->getExtra('configuration_profile'));

        $this->assertRejected(
            static fn() => ConfigurationGuard::inspect($application),
            'CONFIG_FILE_INVALID',
        );
    }

    /**
     * Provide invalid private configuration file states.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function invalidFileProvider(): iterable {
        $states = [
            'missing' => 'CONFIG_FILE_INVALID',
            'malformed' => 'CONFIG_JSON_INVALID',
            'list' => 'CONFIG_OBJECT_REQUIRED',
            'permissions' => 'CONFIG_FILE_INVALID',
            'symlink' => 'CONFIG_FILE_INVALID',
            'hardlink' => 'CONFIG_FILE_INVALID',
        ];

        foreach (['selector', 'overlay'] as $file) {
            foreach ($states as $state => $error) {
                yield $file . ': ' . $state => [$file, $state, $error];
            }
        }
    }

    /**
     * Verify rejection of invalid private configuration files.
     *
     * @param string $file Configuration file under test.
     * @param string $state Invalid filesystem or JSON state.
     * @param string $error Expected error code.
     * @return void
     */
    #[DataProvider('invalidFileProvider')]
    public function testInvalidPrivateFileIsRejected(
        string $file,
        string $state,
        string $error,
    ): void {
        [$application, $data] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        $path =
            $file === 'selector'
                ? $this->selectorPath($application)
                : $this->overlayPath($data, EnvironmentProfile::DEVELOPMENT);

        switch ($state) {
            case 'missing':
                self::assertTrue(unlink($path));
                break;

            case 'malformed':
                self::assertNotFalse(file_put_contents($path, '{invalid'));
                break;

            case 'list':
                self::assertNotFalse(file_put_contents($path, '[1, 2, 3]'));
                break;

            case 'permissions':
                self::assertTrue(chmod($path, 0644));
                break;

            case 'symlink':
                self::assertTrue(rename($path, $path . '.original'));

                self::assertTrue(symlink($path . '.original', $path));
                break;

            case 'hardlink':
                self::assertTrue(link($path, $path . '.alias'));
                break;

            default:
                self::fail('Unknown synthetic file state.');
        }

        $this->assertRejected(static fn() => ConfigurationGuard::inspect($application), $error);
    }

    /**
     * Provide invalid storage directory states.
     *
     * @return iterable<string, array{string}>
     */
    public static function invalidDirectoryProvider(): iterable {
        yield 'insecure permissions' => ['permissions'];
        yield 'symbolic link' => ['symlink'];
    }

    /**
     * Verify rejection of invalid storage directories.
     *
     * @param string $state Invalid directory state.
     * @return void
     */
    #[DataProvider('invalidDirectoryProvider')]
    public function testInvalidStorageDirectoryIsRejected(string $state): void {
        [$application, $data] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        $path = $data . '/development/storage/cache';

        if ($state === 'permissions') {
            self::assertTrue(chmod($path, 0755));
        } else {
            self::assertTrue(rename($path, $path . '.original'));

            self::assertTrue(symlink($path . '.original', $path));
        }

        $this->assertRejected(
            static fn() => ConfigurationGuard::inspect($application),
            'CONFIG_DIRECTORY_INVALID',
        );
    }

    /**
     * Provide invalid effective framework configuration states.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function invalidEffectiveProvider(): iterable {
        yield 'profile mismatch' => ['profile', 'CONFIG_EFFECTIVE_INVALID'];

        yield 'wildcard CORS' => ['cors', 'CONFIG_EFFECTIVE_INVALID'];

        yield 'directory mismatch' => ['directory', 'CONFIG_EFFECTIVE_DIRECTORY_INVALID'];

        yield 'unexpected database' => ['database', 'CONFIG_UNEXPECTED_DATABASE'];
    }

    /**
     * Verify that an incompatible OConfig instance is rejected.
     *
     * @param string $state Effective configuration modification.
     * @param string $error Expected error code.
     * @return void
     */
    #[DataProvider('invalidEffectiveProvider')]
    public function testInvalidEffectiveConfigurationIsRejected(
        string $state,
        string $error,
    ): void {
        [$application] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        $guard = ConfigurationGuard::inspect($application);

        $config = $guard->load();

        switch ($state) {
            case 'profile':
                $config->setEnvironment('production');
                break;

            case 'cors':
                $config->setAllowCrossOrigin(true);
                break;

            case 'directory':
                $config->setDir('ofw_logs', '/tmp/');
                break;

            case 'database':
                $config->setDB('name', 'synthetic_database');
                break;

            default:
                self::fail('Unknown effective configuration state.');
        }

        $this->assertRejected(static fn() => $guard->assertEffective($config), $error);
    }

    /**
     * Provide configuration files for integrity validation.
     *
     * @return iterable<string, array{string}>
     */
    public static function integrityProvider(): iterable {
        yield 'selector changed' => ['selector'];
        yield 'overlay changed' => ['overlay'];
    }

    /**
     * Verify detection of file changes after inspection.
     *
     * @param string $file Configuration file to modify.
     * @return void
     */
    #[DataProvider('integrityProvider')]
    public function testConfigurationChangeIsRejected(string $file): void {
        [$application, $data] = $this->provisionFixture(EnvironmentProfile::DEVELOPMENT);

        $guard = ConfigurationGuard::inspect($application);
        $config = $guard->load();

        $path =
            $file === 'selector'
                ? $this->selectorPath($application)
                : $this->overlayPath($data, EnvironmentProfile::DEVELOPMENT);

        self::assertNotFalse(file_put_contents($path, PHP_EOL, FILE_APPEND));

        $this->assertRejected(static fn() => $guard->assertEffective($config), 'CONFIG_CHANGED');
    }

    /**
     * Provision a synthetic application for the requested profile.
     *
     * @param EnvironmentProfile $profile Environment to provision.
     * @return array{string, string} Application and data paths.
     */
    private function provisionFixture(EnvironmentProfile $profile): array {
        self::assertNotNull($this->fixtureRoot);

        $application = $this->fixtureRoot . '/application-' . $profile->value;

        $data = $this->fixtureRoot . '/data';

        self::assertTrue(mkdir($application . '/src/Config', 0700, true));

        self::assertTrue(mkdir($application . '/scripts', 0700));

        self::assertTrue(
            copy(
                $this->applicationRoot . '/scripts/provision-config.php',
                $application . '/scripts/provision-config.php',
            ),
        );

        self::assertTrue(
            copy(
                $this->applicationRoot . '/src/Config/EnvironmentProfile.php',
                $application . '/src/Config/EnvironmentProfile.php',
            ),
        );

        $templates = glob($this->applicationRoot . '/src/Config/*.example.json');

        self::assertIsArray($templates);

        foreach ($templates as $template) {
            self::assertTrue(copy($template, $application . '/src/Config/' . basename($template)));
        }

        [$status, , $error] = $this->runProvisioning($application, $data, $profile);

        self::assertSame(0, $status, $error);

        return [$application, $data];
    }

    /**
     * Execute the real provisioning tool in a child PHP process.
     *
     * @param string $application Synthetic application root.
     * @param string $data Synthetic external data root.
     * @param EnvironmentProfile $profile Environment to provision.
     * @return array{int, string, string} Exit status, stdout and stderr.
     */
    private function runProvisioning(
        string $application,
        string $data,
        EnvironmentProfile $profile,
    ): array {
        $process = proc_open(
            [PHP_BINARY, $application . '/scripts/provision-config.php', $profile->value, $data],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $application,
        );

        self::assertIsResource($process);

        fclose($pipes[0]);

        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        $status = proc_close($process);

        self::assertIsString($output);
        self::assertIsString($error);

        return [$status, $output, $error];
    }

    /**
     * Get the selector file path.
     *
     * @param string $application Synthetic application root.
     * @return string Selector path.
     */
    private function selectorPath(string $application): string {
        return $application . '/src/Config/Config.json';
    }

    /**
     * Get the external configuration file path.
     *
     * @param string $data Synthetic data root.
     * @param EnvironmentProfile $profile Environment profile.
     * @return string Overlay path.
     */
    private function overlayPath(string $data, EnvironmentProfile $profile): string {
        return $data . '/' . $profile->value . '/config/Config_' . $profile->value . '.json';
    }

    /**
     * Read synthetic JSON configuration.
     *
     * @param string $path Configuration file path.
     * @return array Configuration values.
     */
    private function readConfig(string $path): array {
        $content = file_get_contents($path);

        self::assertIsString($content);

        $config = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

        self::assertIsArray($config);

        return $config;
    }

    /**
     * Write synthetic JSON configuration.
     *
     * @param string $path Configuration file path.
     * @param array $config Configuration values.
     * @return void
     */
    private function writeConfig(string $path, array $config): void {
        self::assertNotFalse(
            file_put_contents($path, json_encode($config, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)),
        );
    }

    /**
     * Assert rejection with the exact expected error code.
     *
     * @param callable $operation Operation under test.
     * @param string $expectedError Expected technical error.
     * @return void
     */
    private function assertRejected(callable $operation, string $expectedError): void {
        $receivedError = null;

        try {
            $operation();
        } catch (RuntimeException $exception) {
            $receivedError = $exception->getMessage();
        }

        self::assertSame($expectedError, $receivedError);
    }
}
