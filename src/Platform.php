<?php

namespace VoltTest;

use VoltTest\Exceptions\EngineInstallException;

/**
 * Installs the engine binary in Composer's bin directory.
 */
final class Platform
{
    private const BINARY_NAME = 'volt-test';

    private const ENGINE_CURRENT_VERSION = 'v2.0.0-preview.3';
    private const BASE_DOWNLOAD_URL = 'https://github.com/volt-test/binaries/releases/download';
    private const VERSION_FILE = '.volt-test-version';
    private const LOCK_FILE = '.volt-test.lock';

    private const SUPPORTED_PLATFORMS = [
        'linux-amd64' => 'volt-test-linux-amd64',
        'linux-arm64' => 'volt-test-linux-arm64',
        'darwin-amd64' => 'volt-test-darwin-amd64',
        'darwin-arm64' => 'volt-test-darwin-arm64',
        'windows-amd64' => 'volt-test-windows-amd64.exe',
    ];

    /** SHA-256 of each ENGINE_CURRENT_VERSION release asset; update with the version. */
    private const ASSET_SHA256 = [
        'linux-amd64' => '7911c4abf43c5fae49ad682287bad6430491d0c39fab1776a4705d43688ad383',
        'linux-arm64' => '0e7e407fdb16506bf9c2b2ea53c8b8fc39836213aa55f8ecb9309b69734cc7b7',
        'darwin-amd64' => 'dff7d98f19e724a915a7799a3aa061e9479e989baaa6ee6d0372ec0aa98589ec',
        'darwin-arm64' => 'e4cdb764ef640009a9471798119dd5b058638cf94d3500c4990a281729d0f478',
        'windows-amd64' => '372b4c48335ab336dc69e35b193243620ff161be8d02e22d48bb31d230f97362',
    ];

    /** @var (\Closure(string, string): void)|null */
    private static ?\Closure $downloader = null;

    /** @var array{string, string}|null */
    private static ?array $platformOverride = null;

    /**
     * Test seam: replaces the HTTP transport, not the SHA-256 check. Null restores cURL.
     *
     * @internal
     *
     * @param (\Closure(string, string): void)|null $downloader gets the URL and the file to write
     */
    public static function useDownloader(?\Closure $downloader): void
    {
        self::$downloader = $downloader;
    }

    /**
     * Test seam: detect the platform from these PHP_OS_FAMILY and `uname -m` values. Null restores
     * the real ones.
     *
     * @internal
     */
    public static function usePlatform(?string $osFamily, ?string $machine = null): void
    {
        self::$platformOverride = $osFamily === null ? null : [$osFamily, $machine ?? php_uname('m')];
    }

    /**
     * PHP_OS_FAMILY, or the one usePlatform() set.
     *
     * @internal
     */
    public static function osFamily(): string
    {
        return self::$platformOverride[0] ?? PHP_OS_FAMILY;
    }

    private static function getVendorDir(): string
    {
        // First try using Composer's environment variable
        $vendorDirEnv = getenv('COMPOSER_VENDOR_DIR');
        if (is_string($vendorDirEnv) && $vendorDirEnv !== '') {
            return rtrim($vendorDirEnv, '/\\');
        }

        // Then try using Composer's home directory
        $composerHome = getenv('COMPOSER_HOME');
        if (is_string($composerHome) && $composerHome !== '') {
            $vendorDir = rtrim($composerHome, '/\\') . '/vendor';
            if (is_dir($vendorDir)) {
                return $vendorDir;
            }
        }

        // Try to find vendor directory relative to current file
        $paths = [
            __DIR__ . '/../../../',           // From src/VoltTest to vendor
            __DIR__ . '/vendor/',             // Direct vendor subdirectory
            dirname(__DIR__, 2) . '/vendor/', // Two levels up
            dirname(__DIR__, 3) . '/vendor/', // Three levels up
            dirname(__DIR__) . '/vendor/',
        ];

        foreach ($paths as $path) {
            if (file_exists($path . 'autoload.php')) {
                return rtrim($path, '/\\');
            }
        }

        // If running as a Composer script, use the working directory
        if (getenv('COMPOSER')) {
            $path = getcwd() . '/vendor';
            if (is_dir($path)) {
                return $path;
            }
        }

        throw new EngineInstallException(
            'Could not locate Composer vendor directory. ' .
            'Please ensure you are installing through Composer.'
        );
    }

    private static function getBinaryDir(): string
    {
        return self::getVendorDir() . '/bin';
    }

    /**
     * The engine version the SDK installs; UnsupportedByEngineException names it as the oldest that works.
     *
     * @internal
     */
    public static function getCurrentVersion(): string
    {
        return self::ENGINE_CURRENT_VERSION;
    }

    private static function detectPlatform(): string
    {
        [$osFamily, $machine] = self::$platformOverride ?? [PHP_OS_FAMILY, php_uname('m')];

        return self::platformName($osFamily, $machine);
    }

    /**
     * The release platform key, e.g. ('Windows', 'AMD64') gives 'windows-amd64'.
     */
    private static function platformName(string $osFamily, string $machine): string
    {
        $os = strtolower($osFamily);
        $arch = strtolower($machine);

        $arch = match ($arch) {
            'x86_64', 'amd64' => 'amd64',
            'arm64', 'aarch64' => 'arm64',
            default => $arch,
        };

        return "$os-$arch";
    }

    private static function binaryFileName(string $platform): string
    {
        return str_starts_with($platform, 'windows-') ? self::BINARY_NAME . '.exe' : self::BINARY_NAME;
    }

    /**
     * Installs the engine like ensureInstalled(), as a script that Composer runs. To download the engine
     * with `composer install` or `composer update`, and not in the first run(), add
     * `VoltTest\Platform::installBinary` to `post-install-cmd` and `post-update-cmd` under `scripts` in
     * your own composer.json. Write the backslash twice there, as JSON needs.
     *
     * Composer then prints the progress. A call from your own code prints nothing.
     *
     * Example: Platform::installBinary();
     *
     * @param object|null $event The event that Composer passes; leave it out in your own code.
     *
     * @throws EngineInstallException when the platform is unsupported or the download or install fails
     */
    public static function installBinary(?object $event = null): void
    {
        $write = null;
        if ($event !== null && method_exists($event, 'getIO')) {
            $io = $event->getIO();
            if (is_object($io) && method_exists($io, 'write')) {
                $write = static function (string $message) use ($io): void {
                    $io->write($message);
                };
            }
        }

        self::install($write);
    }

    /**
     * Installs the engine in Composer's bin directory unless the pinned version is already there,
     * and returns its path. The download is checked against a pinned SHA-256. Safe to call from
     * parallel processes. Prints nothing.
     *
     * Example: $path = Platform::ensureInstalled();
     *
     * @throws EngineInstallException when the platform is unsupported, the download fails or its
     *                                 SHA-256 is not the pinned one, or the binary can't be written
     */
    public static function ensureInstalled(): string
    {
        return self::install(null);
    }

    /**
     * Where the SDK installs the engine. Doesn't check that it exists or download it; use
     * ensureInstalled() for that.
     *
     * Example: $path = Platform::getBinaryPath();
     */
    public static function getBinaryPath(): string
    {
        return self::getBinaryDir() . '/' . self::binaryFileName(self::detectPlatform());
    }

    /**
     * @param (\Closure(string): void)|null $write
     */
    private static function install(?\Closure $write): string
    {
        $platform = self::detectPlatform();
        if (! array_key_exists($platform, self::SUPPORTED_PLATFORMS)) {
            throw new EngineInstallException(sprintf(
                'Platform %s is not supported: VoltTest ships engine binaries for %s only.',
                $platform,
                implode(', ', array_keys(self::SUPPORTED_PLATFORMS))
            ));
        }

        $version = self::getCurrentVersion();
        $binDir = self::getBinaryDir();
        $binaryPath = $binDir . '/' . self::binaryFileName($platform);
        $versionFile = $binDir . '/' . self::VERSION_FILE;

        // Without the lock first, so an installed engine runs from a read-only vendor dir.
        if (self::isInstalled($binaryPath, $versionFile, $version)) {
            return $binaryPath;
        }

        error_clear_last();
        if (! is_dir($binDir) && ! @mkdir($binDir, 0755, true) && ! is_dir($binDir)) {
            throw new EngineInstallException("Failed to create directory: $binDir" . self::lastError());
        }

        $lockFile = $binDir . '/' . self::LOCK_FILE;
        error_clear_last();
        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            throw new EngineInstallException("Could not open the install lock file $lockFile" . self::lastError());
        }

        try {
            if (! flock($lock, LOCK_EX)) {
                throw new EngineInstallException("Could not lock $lockFile");
            }

            // Another process may have installed it while this one waited for the lock.
            if (self::isInstalled($binaryPath, $versionFile, $version)) {
                return $binaryPath;
            }

            $url = sprintf('%s/%s/%s', self::BASE_DOWNLOAD_URL, $version, self::SUPPORTED_PLATFORMS[$platform]);
            if ($write !== null) {
                $write("Downloading the VoltTest engine $version for $platform");
            }

            self::downloadVerified($url, self::ASSET_SHA256[$platform], $binDir, $binaryPath);

            error_clear_last();
            if (@file_put_contents($versionFile, $version) === false) {
                throw new EngineInstallException("Could not write $versionFile" . self::lastError());
            }

            if ($write !== null) {
                $write("Installed the VoltTest engine $version at $binaryPath");
            }

            return $binaryPath;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * @phpstan-impure another process may install the engine between two calls
     */
    private static function isInstalled(string $binaryPath, string $versionFile, string $version): bool
    {
        if (! is_file($binaryPath) || ! is_file($versionFile)) {
            return false;
        }
        $installed = @file_get_contents($versionFile);

        return is_string($installed) && trim($installed) === $version;
    }

    /**
     * Downloads $url to a temp file next to $target, checks its SHA-256 and renames it over $target.
     */
    private static function downloadVerified(string $url, string $expectedSha256, string $binDir, string $target): void
    {
        // In the bin directory itself, so the rename stays on one filesystem.
        $tempFile = $binDir . '/.volt-test-download-' . bin2hex(random_bytes(8));

        try {
            try {
                (self::$downloader ?? self::curlDownload(...))($url, $tempFile);
            } catch (EngineInstallException $e) {
                throw $e;
            } catch (\RuntimeException $e) {
                throw new EngineInstallException($e->getMessage(), 0, $e);
            }

            if (! is_file($tempFile) || filesize($tempFile) === 0) {
                throw new EngineInstallException("The engine downloaded from $url is empty");
            }

            $actualSha256 = hash_file('sha256', $tempFile);
            if (! is_string($actualSha256) || ! hash_equals($expectedSha256, $actualSha256)) {
                throw new EngineInstallException(sprintf(
                    'The engine downloaded from %s has SHA-256 %s, but %s was expected. Nothing was installed.',
                    $url,
                    is_string($actualSha256) ? $actualSha256 : '(unreadable)',
                    $expectedSha256
                ));
            }

            error_clear_last();
            if (PHP_OS_FAMILY !== 'Windows' && ! @chmod($tempFile, 0755)) {
                throw new EngineInstallException("Could not make the downloaded engine executable" . self::lastError());
            }

            error_clear_last();
            if (! @rename($tempFile, $target)) {
                $hint = PHP_OS_FAMILY === 'Windows'
                    ? ' Windows refuses to replace an engine that is running; stop it and try again.'
                    : '';

                throw new EngineInstallException("Could not move the downloaded engine to $target" . self::lastError() . '.' . $hint);
            }
        } finally {
            if (is_file($tempFile)) {
                @unlink($tempFile);
            }
        }
    }

    private static function curlDownload(string $url, string $file): void
    {
        error_clear_last();
        $fp = @fopen($file, 'x');
        if ($fp === false) {
            throw new EngineInstallException("Could not create $file" . self::lastError());
        }

        try {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new EngineInstallException('Failed to initialize cURL');
            }

            curl_setopt_array($ch, [
                CURLOPT_FILE => $fp,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_FAILONERROR => true,
                CURLOPT_TIMEOUT => 300,
                CURLOPT_CONNECTTIMEOUT => 30,
                CURLOPT_HTTPHEADER => ['User-Agent: volt-test-php-sdk'],
            ]);

            // curl_close() is a no-op since PHP 8.0 and deprecated in 8.5; the
            // handle is released when $ch goes out of scope.
            if (curl_exec($ch) === false) {
                throw new EngineInstallException("Could not download the engine from $url: " . curl_error($ch));
            }

            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($httpCode !== 200) {
                throw new EngineInstallException("Could not download the engine from $url: HTTP status $httpCode");
            }
        } finally {
            fclose($fp);
        }
    }

    private static function lastError(): string
    {
        $error = error_get_last();

        return $error === null ? '' : ': ' . $error['message'];
    }
}
