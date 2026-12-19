<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Platform;

class PlatformTest extends TestCase
{
    /** The engine Composer installed for this checkout; these tests must never move or replace it. */
    private const REAL_ENGINE = __DIR__ . '/../../vendor/bin/volt-test';

    private string $tempRoot;

    private string|false $previousVendorDirEnv = false;

    private ?string $realEngineHash = null;

    private static function vendorDir(): string
    {
        $vendorDir = (new \ReflectionClass(Platform::class))->getMethod('getVendorDir')->invoke(null);
        if (! is_string($vendorDir)) {
            throw new \RuntimeException('Platform::getVendorDir() did not return a path');
        }

        return $vendorDir;
    }

    /**
     * Points Platform at a temp vendor dir, so a test that deletes and downloads the engine,
     * or a run killed mid-test, leaves the installed engine in place.
     */
    private function redirectVendorDir(): void
    {
        $this->realEngineHash = is_file(self::REAL_ENGINE) ? (hash_file('sha256', self::REAL_ENGINE) ?: null) : null;
        $this->previousVendorDirEnv = getenv('COMPOSER_VENDOR_DIR');
        $this->tempRoot = sys_get_temp_dir() . '/volt-test-platform-test-' . bin2hex(random_bytes(6));
        if (! mkdir($this->tempRoot . '/vendor', 0755, true)) {
            throw new \RuntimeException("Could not create {$this->tempRoot}/vendor");
        }
        putenv('COMPOSER_VENDOR_DIR=' . $this->tempRoot . '/vendor');
    }

    private function restoreVendorDirEnv(): void
    {
        putenv($this->previousVendorDirEnv === false ? 'COMPOSER_VENDOR_DIR' : 'COMPOSER_VENDOR_DIR=' . $this->previousVendorDirEnv);
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }

    private function assertRealEngineUntouched(): void
    {
        if ($this->realEngineHash === null) {
            $this->assertFileDoesNotExist(self::REAL_ENGINE);

            return;
        }
        $this->assertFileExists(self::REAL_ENGINE, 'The installed engine was moved or deleted');
        $this->assertSame($this->realEngineHash, hash_file('sha256', self::REAL_ENGINE), 'The installed engine was replaced');
    }

    private function cleanupTestEnvironment()
    {
        $vendorDir = self::vendorDir();

        // Clean up binary directory
        $binaryDir = $vendorDir . '/volt-test/bin';
        if (is_dir($binaryDir)) {
            $files = glob("$binaryDir/*");
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            @rmdir($binaryDir);
        }

        // Clean up vendor/bin
        $vendorBinDir = $vendorDir . '/bin';
        $symlinkPath = $vendorBinDir . '/volt-test';
        if (file_exists($symlinkPath)) {
            unlink($symlinkPath);
        }
    }

    public function testDetectPlatform()
    {
        $reflection = new \ReflectionClass(Platform::class);
        $method = $reflection->getMethod('detectPlatform');

        $platform = new Platform();
        $result = $method->invoke($platform);

        // Check that the detected platform is one of the supported platforms
        $this->assertContains($result, [
            'linux-amd64',
            'darwin-amd64',
            'darwin-arm64',
            'windows-amd64',
            'windows-AMD64',
        ], "Detected platform $result is not in the supported platforms list");
    }

    public function testGetBinaryPath()
    {
        $binaryPath = Platform::getBinaryPath();

        // Install binary first to ensure it exists
        Platform::installBinary();

        // Assert that the binary path exists
        $this->assertFileExists($binaryPath, "Binary file does not exist at $binaryPath");

        // Assert that the binary is executable
        $this->assertTrue(is_executable($binaryPath), "Binary file is not executable");

        // Assert that the binary path contains the expected directory structure
        $this->assertStringContainsString(
            '/bin',
            $binaryPath,
            "Binary path does not contain the expected directory structure"
        );

        $this->assertStringStartsWith($this->tempRoot . '/vendor/', $binaryPath);
        $this->assertRealEngineUntouched();
    }

    public function testInstallBinary()
    {
        // Clean up before test
        $this->cleanupTestEnvironment();

        // Install the binary
        Platform::installBinary();

        // Get vendor directory
        $reflection = new \ReflectionClass(Platform::class);
        $getVendorDirMethod = $reflection->getMethod('getVendorDir');

        $platform = new Platform();
        $vendorDir = $getVendorDirMethod->invoke($platform);

        // Assert that the binary directory is created
        $binaryDir = $vendorDir . '/bin';
        $this->assertDirectoryExists($binaryDir, "Binary directory was not created");

        // Assert that the binary file exists
        $binaryPath = Platform::getBinaryPath();
        $this->assertFileExists($binaryPath, "Binary file was not created during installation");

        // Assert that the binary is executable
        $this->assertTrue(is_executable($binaryPath), "Installed binary is not executable");

        // Check vendor/bin symlink or copy
        $vendorBinDir = $vendorDir . '/bin';
        $symlinkPath = $vendorBinDir . '/volt-test';
        if (PHP_OS_FAMILY === 'Windows') {
            $symlinkPath .= '.exe';
        }
        $this->assertTrue(
            file_exists($symlinkPath) || is_link($symlinkPath),
            "Symlink or copy in vendor/bin directory was not created"
        );

        $this->assertStringStartsWith($this->tempRoot . '/vendor/', $binaryPath);
        $this->assertRealEngineUntouched();
    }

    public function testUnsupportedPlatform()
    {
        // Expect a RuntimeException when trying to install an unsupported binary
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Platform unsupported-platform is not supported");

        // Use the custom platform class to trigger the exception
        Platform::installBinary(true);
    }

    public function testVendorDirectoryLocation()
    {
        // The real lookup, not the temp dir setUp() points Platform at.
        $this->restoreVendorDirEnv();

        $reflection = new \ReflectionClass(Platform::class);
        $vendorMethod = $reflection->getMethod('getVendorDir');

        $platform = new Platform();
        $vendorDir = $vendorMethod->invoke($platform);

        $this->assertDirectoryExists($vendorDir, "Vendor directory could not be located");
        $this->assertStringEndsWith('/vendor', $vendorDir, "Incorrect vendor directory path");
    }

    protected function setUp(): void
    {
        $this->redirectVendorDir();
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tempRoot);
        $this->restoreVendorDirEnv();
    }
}
