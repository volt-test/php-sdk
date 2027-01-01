<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\EngineLookupEnvironment;
use Tests\Support\LocalServer;
use VoltTest\Engine;
use VoltTest\Exceptions\EngineInstallException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Platform;

/**
 * Installs into a temp vendor dir through a fake downloader, so the default run makes no network
 * call and never changes the engine Composer installed for this checkout.
 */
class PlatformTest extends TestCase
{
    use EngineLookupEnvironment;

    private const VERSION = 'v2.0.0-beta.1';

    private const BASE_URL = 'https://github.com/volt-test/binaries/releases/download/v2.0.0-beta.1/';

    private string $tempRoot;

    private string $binDir;

    private string|false $previousVendorDirEnv = false;

    private ?string $realEngineHash = null;

    /** @var list<string> */
    private array $downloads = [];

    protected function setUp(): void
    {
        $this->realEngineHash = is_file(self::realEnginePath()) ? (hash_file('sha256', self::realEnginePath()) ?: null) : null;
        $this->previousVendorDirEnv = getenv('COMPOSER_VENDOR_DIR');
        $this->tempRoot = sys_get_temp_dir() . '/volt-test-platform-test-' . bin2hex(random_bytes(6));
        if (! mkdir($this->tempRoot . '/vendor', 0755, true)) {
            throw new \RuntimeException("Could not create {$this->tempRoot}/vendor");
        }
        $this->binDir = $this->tempRoot . '/vendor/bin';
        putenv('COMPOSER_VENDOR_DIR=' . $this->tempRoot . '/vendor');
        $this->isolateEngineLookup();
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tempRoot);
        Platform::useDownloader(null);
        Platform::usePlatform(null);
        $this->restoreVendorDirEnv();
        $this->restoreEngineLookup();

        if ($this->realEngineHash === null) {
            $this->assertFileDoesNotExist(self::realEnginePath());
        } else {
            $this->assertSame($this->realEngineHash, hash_file('sha256', self::realEnginePath()), 'The installed engine was moved or replaced');
        }
    }

    // --- platform detection ---

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function platformNames(): array
    {
        return [
            'linux x86_64' => ['Linux', 'x86_64', 'linux-amd64'],
            'linux X86_64' => ['Linux', 'X86_64', 'linux-amd64'],
            'linux amd64' => ['Linux', 'amd64', 'linux-amd64'],
            'linux aarch64' => ['Linux', 'aarch64', 'linux-arm64'],
            'linux AARCH64' => ['Linux', 'AARCH64', 'linux-arm64'],
            'linux arm64' => ['Linux', 'arm64', 'linux-arm64'],
            'darwin x86_64' => ['Darwin', 'x86_64', 'darwin-amd64'],
            'darwin arm64' => ['Darwin', 'arm64', 'darwin-arm64'],
            'windows AMD64' => ['Windows', 'AMD64', 'windows-amd64'],
            'windows amd64' => ['Windows', 'amd64', 'windows-amd64'],
            'windows x86_64' => ['Windows', 'x86_64', 'windows-amd64'],
        ];
    }

    #[DataProvider('platformNames')]
    public function testPlatformName(string $osFamily, string $machine, string $expected): void
    {
        $this->assertSame($expected, (new \ReflectionMethod(Platform::class, 'platformName'))->invoke(null, $osFamily, $machine));
    }

    /**
     * The digests of the v2.0.0-beta.1 binaries. To compare them with the release:
     * `gh release view v2.0.0-beta.1 --repo volt-test/binaries --json assets`.
     *
     * @return array<string, array{string, string, string, string, string}>
     */
    public static function releaseAssets(): array
    {
        return [
            'linux-amd64' => ['Linux', 'x86_64', 'volt-test-linux-amd64', '5c44fb29577cafbc7dd08e2efd7b0498b112a50077cc3e8f4936a00c59ef1979', 'volt-test'],
            'linux-arm64' => ['Linux', 'aarch64', 'volt-test-linux-arm64', 'ea6d45be6550a0cc9b74718c2ed76aa2bd3976253132539cf9e9feb2e6f52b42', 'volt-test'],
            'darwin-amd64' => ['Darwin', 'x86_64', 'volt-test-darwin-amd64', '82d36cd9aaaa8d6db84b60437b5736c5c37422a74cff818ad5e8a25df04bf274', 'volt-test'],
            'darwin-arm64' => ['Darwin', 'arm64', 'volt-test-darwin-arm64', '4dd64aacf47ae376300cae5c093e632d77707ebb13baad8521e1ad5e9706d780', 'volt-test'],
            'windows-amd64' => ['Windows', 'AMD64', 'volt-test-windows-amd64.exe', '186207dd9fd0338c0cad73af35f3d4c2e38b706439cc0916dd1d379902a850ab', 'volt-test.exe'],
        ];
    }

    #[DataProvider('releaseAssets')]
    public function testEachPlatformDownloadsItsAssetAndChecksItsPin(string $osFamily, string $machine, string $asset, string $sha256, string $binaryName): void
    {
        Platform::usePlatform($osFamily, $machine);
        $this->serveBytes('not the engine');

        try {
            Platform::ensureInstalled();
            $this->fail('ensureInstalled() installed bytes that are not the pinned asset');
        } catch (EngineInstallException $e) {
            $this->assertSame(
                sprintf(
                    'The engine downloaded from %s has SHA-256 %s, but %s was expected. Nothing was installed.',
                    self::BASE_URL . $asset,
                    hash('sha256', 'not the engine'),
                    $sha256
                ),
                $e->getMessage()
            );
        }

        $this->assertSame([self::BASE_URL . $asset], $this->downloads);
        $this->assertSame($this->binDir . '/' . $binaryName, Platform::getBinaryPath());
        $this->assertBinDirHolds(['.volt-test.lock']);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function unsupportedPlatforms(): array
    {
        return [
            'freebsd' => ['FreeBSD', 'amd64', 'freebsd-amd64'],
            '32-bit linux' => ['Linux', 'i686', 'linux-i686'],
            'windows on arm' => ['Windows', 'ARM64', 'windows-arm64'],
        ];
    }

    #[DataProvider('unsupportedPlatforms')]
    public function testUnsupportedPlatformIsRefusedBeforeAnyDownload(string $osFamily, string $machine, string $platform): void
    {
        Platform::usePlatform($osFamily, $machine);
        $this->serveBytes('never served');

        try {
            Platform::ensureInstalled();
            $this->fail("ensureInstalled() accepted $platform");
        } catch (EngineInstallException $e) {
            $this->assertSame(
                "Platform $platform is not supported: VoltTest ships engine binaries for "
                . 'linux-amd64, linux-arm64, darwin-amd64, darwin-arm64, windows-amd64 only.',
                $e->getMessage()
            );
        }

        $this->assertSame([], $this->downloads);
        $this->assertDirectoryDoesNotExist($this->binDir);
    }

    // --- install ---

    public function testMismatchLeavesTheInstalledEngineAndVersionFile(): void
    {
        mkdir($this->binDir);
        file_put_contents(Platform::getBinaryPath(), 'old engine');
        file_put_contents($this->binDir . '/.volt-test-version', 'v1.2.0');
        $this->serveBytes('tampered engine');

        try {
            Platform::ensureInstalled();
            $this->fail('ensureInstalled() installed a download whose SHA-256 is not the pinned one');
        } catch (EngineInstallException $e) {
            $this->assertStringContainsString(hash('sha256', 'tampered engine'), $e->getMessage());
        }

        $this->assertCount(1, $this->downloads);
        $this->assertSame('old engine', file_get_contents(Platform::getBinaryPath()));
        $this->assertSame('v1.2.0', file_get_contents($this->binDir . '/.volt-test-version'));
        $this->assertBinDirHolds(['.volt-test-version', '.volt-test.lock', basename(Platform::getBinaryPath())]);
    }

    public function testFailedDownloadLeavesNoTempFile(): void
    {
        Platform::useDownloader(function (string $url, string $file): void {
            $this->downloads[] = $url;
            file_put_contents($file, 'half');

            throw new \RuntimeException('connection reset');
        });

        try {
            Platform::ensureInstalled();
            $this->fail('ensureInstalled() returned after a failed download');
        } catch (EngineInstallException $e) {
            $this->assertSame('connection reset', $e->getMessage());
            $this->assertInstanceOf(\RuntimeException::class, $e->getPrevious());
        }

        $this->assertBinDirHolds(['.volt-test.lock']);
    }

    public function testCurlDownloadFailureIsAnInstallException(): void
    {
        $file = $this->tempRoot . '/download';

        try {
            (new \ReflectionMethod(Platform::class, 'curlDownload'))->invoke(null, 'file:///nonexistent/volt-test', $file);
            $this->fail('curlDownload() returned for a URL that does not exist');
        } catch (EngineInstallException $e) {
            $this->assertStringStartsWith('Could not download the engine from file:///nonexistent/volt-test: ', $e->getMessage());
        }
    }

    public function testCurlDownloadSaysHowFarItIs(): void
    {
        $server = new LocalServer();
        $server->start();
        /** @var list<array{int, int}> $calls */
        $calls = [];

        try {
            (new \ReflectionMethod(Platform::class, 'curlDownload'))->invoke(
                null,
                $server->url() . '/bytes/3000000',
                $this->tempRoot . '/download',
                static function (int $done, int $total) use (&$calls): void {
                    $calls[] = [$done, $total];
                }
            );
        } finally {
            $server->stop();
        }

        $this->assertSame(3_000_000, filesize($this->tempRoot . '/download'));
        $this->assertDownloadProgress($calls, 3_000_000);
    }

    public function testOnlyADownloadIsReported(): void
    {
        $this->serveRealEngine();
        /** @var list<array<mixed>> $reported */
        $reported = [];
        $onDownload = static function (string $version, string $platform, int $done, int $total) use (&$reported): void {
            $reported[] = [$version, $platform, $done, $total];
        };

        Engine::locate()->resolve($onDownload);
        $this->assertSame([[self::VERSION, self::hostPlatform(), 0, 0]], $reported);

        Engine::locate()->resolve($onDownload);
        $this->assertCount(1, $reported, 'The engine was there');
    }

    public function testRenameFailureIsAnInstallException(): void
    {
        // A non-empty directory where the binary goes: rename() refuses to replace it on every OS.
        mkdir(Platform::getBinaryPath(), 0755, true);
        touch(Platform::getBinaryPath() . '/keep');
        $this->serveRealEngine();

        try {
            Platform::ensureInstalled();
            $this->fail('ensureInstalled() returned when the binary could not be moved into place');
        } catch (EngineInstallException $e) {
            $this->assertStringStartsWith('Could not move the downloaded engine to ' . Platform::getBinaryPath(), $e->getMessage());
        }

        $this->assertBinDirHolds(['.volt-test.lock', basename(Platform::getBinaryPath())]);
        $this->assertFileExists(Platform::getBinaryPath() . '/keep');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function installFailures(): array
    {
        return [
            'unsupported platform' => ['platform'],
            'download failure' => ['download'],
            'SHA-256 mismatch' => ['sha'],
            'rename failure' => ['rename'],
        ];
    }

    #[DataProvider('installFailures')]
    public function testEachInstallFailureIsAVoltTestException(string $failure): void
    {
        match ($failure) {
            'platform' => Platform::usePlatform('FreeBSD', 'amd64'),
            'download' => Platform::useDownloader(static function (): void {
                throw new \RuntimeException('connection reset');
            }),
            'sha' => $this->serveBytes('tampered engine'),
            'rename' => (function (): void {
                mkdir(Platform::getBinaryPath(), 0755, true);
                touch(Platform::getBinaryPath() . '/keep');
                $this->serveRealEngine();
            })(),
            default => $this->fail("No setup for $failure"),
        };

        try {
            Platform::ensureInstalled();
            $this->fail("ensureInstalled() returned despite the $failure failure");
        } catch (VoltTestException $e) {
            $this->assertInstanceOf(EngineInstallException::class, $e);
        }

        try {
            Engine::locate()->binaryPath();
            $this->fail("Engine::locate() returned despite the $failure failure");
        } catch (VoltTestException $e) {
            $this->assertInstanceOf(EngineInstallException::class, $e);
        }
    }

    public function testMatchingDownloadIsInstalledOnce(): void
    {
        $this->serveRealEngine();
        $this->expectOutputString('');

        $path = Platform::ensureInstalled();

        $this->assertSame(Platform::getBinaryPath(), $path);
        $this->assertSame($this->binDir . '/' . basename($path), $path);
        $this->assertSame(self::hostPin(), hash_file('sha256', $path));
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertTrue(is_executable($path), 'The installed engine is not executable');
        }
        $this->assertSame(self::VERSION, file_get_contents($this->binDir . '/.volt-test-version'));
        $this->assertBinDirHolds(['.volt-test-version', '.volt-test.lock', basename($path)]);

        $this->assertSame($path, Platform::ensureInstalled());
        $this->assertCount(1, $this->downloads, 'ensureInstalled() downloaded an engine that was installed');
    }

    public function testGetBinaryPathNeverDownloads(): void
    {
        $this->serveRealEngine();

        $path = Platform::getBinaryPath();

        $this->assertSame($this->binDir . '/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test'), $path);
        $this->assertSame([], $this->downloads);
        $this->assertFileDoesNotExist($path);
        $this->assertDirectoryDoesNotExist($this->binDir);
    }

    public function testLocatedEngineIsInstalledWhenMissing(): void
    {
        $this->serveRealEngine();

        $path = Engine::locate()->binaryPath();

        $this->assertSame(Platform::getBinaryPath(), $path);
        $this->assertCount(1, $this->downloads);
        $this->assertSame(self::hostPin(), hash_file('sha256', $path));
    }

    public function testLocatedEngineIsReplacedWhenTheVersionFileDiffers(): void
    {
        mkdir($this->binDir);
        file_put_contents(Platform::getBinaryPath(), 'engine 1.2');
        file_put_contents($this->binDir . '/.volt-test-version', 'v1.2.0');
        $this->serveRealEngine();

        $path = Engine::locate()->binaryPath();

        $this->assertCount(1, $this->downloads);
        $this->assertSame(self::hostPin(), hash_file('sha256', $path));
        $this->assertSame(self::VERSION, file_get_contents($this->binDir . '/.volt-test-version'));
    }

    public function testLocatedEngineIsInstalledWhenTheVersionFileIsCurrentButTheBinaryIsGone(): void
    {
        mkdir($this->binDir);
        file_put_contents($this->binDir . '/.volt-test-version', self::VERSION);
        $this->serveRealEngine();

        $path = Engine::locate()->binaryPath();

        $this->assertCount(1, $this->downloads);
        $this->assertSame(self::hostPin(), hash_file('sha256', $path));
    }

    // --- Composer entry point ---

    public function testInstallBinaryWritesProgressToComposerIo(): void
    {
        $this->serveRealEngine();
        $io = new class () {
            /** @var list<string> */
            public array $messages = [];

            public function write(string $message): void
            {
                $this->messages[] = $message;
            }
        };
        $event = new class ($io) {
            public function __construct(private object $io)
            {
            }

            public function getIO(): object
            {
                return $this->io;
            }
        };
        $this->expectOutputString('');

        Platform::installBinary($event);

        $platform = self::hostPlatform();
        $this->assertSame([
            'Downloading the VoltTest engine ' . self::VERSION . " for $platform",
            'Installed the VoltTest engine ' . self::VERSION . ' at ' . Platform::getBinaryPath(),
        ], $io->messages);
        $this->assertSame(self::hostPin(), hash_file('sha256', Platform::getBinaryPath()));
    }

    public function testInstallBinaryWithoutEventOrIo(): void
    {
        $this->serveRealEngine();
        $this->expectOutputString('');

        Platform::installBinary();
        $this->assertSame(self::hostPin(), hash_file('sha256', Platform::getBinaryPath()));

        self::removeTree($this->binDir);
        Platform::installBinary(new \stdClass());
        $this->assertSame(self::hostPin(), hash_file('sha256', Platform::getBinaryPath()));

        $this->assertCount(2, $this->downloads);
    }

    public function testInstallBinaryParameterIsNeverBool(): void
    {
        // Composer passes a Composer\Script\Event: a scalar type would fail every root install.
        $type = (new \ReflectionMethod(Platform::class, 'installBinary'))->getParameters()[0]->getType();

        $this->assertSame('?object', (string) $type);
    }

    // --- child processes ---

    public function testEnsureInstalledPrintsNothing(): void
    {
        $process = $this->installer('ensure');

        $process->run();

        $this->assertSame('', $process->getOutput());
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame(0, $process->getExitCode());
        $this->assertSame(self::hostPin(), hash_file('sha256', Platform::getBinaryPath()));
    }

    public function testInstallBinaryPrintsOnlyThroughComposerIo(): void
    {
        $process = $this->installer('composer');

        $process->run();

        $this->assertSame('', $process->getOutput());
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame(0, $process->getExitCode());
        $io = file_get_contents($this->tempRoot . '/downloads.log.io');
        $this->assertIsString($io);
        $this->assertStringStartsWith('Downloading the VoltTest engine ' . self::VERSION, $io);
        $this->assertStringContainsString('Installed the VoltTest engine ' . self::VERSION . ' at ' . Platform::getBinaryPath(), $io);
    }

    public function testConcurrentInstallsDownloadOnce(): void
    {
        $barrier = $this->tempRoot . '/barrier';
        mkdir($barrier);
        $workers = [$this->installer('ensure', $barrier, 2), $this->installer('ensure', $barrier, 2)];

        foreach ($workers as $worker) {
            $worker->start();
        }
        foreach ($workers as $worker) {
            $worker->wait();
            $this->assertSame('', $worker->getOutput());
            $this->assertSame('', $worker->getErrorOutput());
            $this->assertSame(0, $worker->getExitCode());
        }

        $log = file($this->tempRoot . '/downloads.log', FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($log);
        $this->assertCount(1, $log, 'Both workers downloaded the engine');
        $this->assertSame(self::hostPin(), hash_file('sha256', Platform::getBinaryPath()));
        $this->assertSame(self::VERSION, file_get_contents($this->binDir . '/.volt-test-version'));
        $this->assertBinDirHolds(['.volt-test-version', '.volt-test.lock', basename(Platform::getBinaryPath())]);
    }

    // --- network ---

    #[Group('network')]
    public function testDownloadsTheRealAssetFromGitHub(): void
    {
        $this->expectOutputString('');
        /** @var list<array{int, int}> $calls */
        $calls = [];

        $path = Platform::install(onDownload: static function (string $version, string $platform, int $done, int $total) use (&$calls): void {
            $calls[] = [$done, $total];
        });

        $this->assertDownloadProgress($calls, (int) filesize($path));
        $this->assertSame(self::hostPin(), hash_file('sha256', $path));
        $this->assertSame(self::VERSION, file_get_contents($this->binDir . '/.volt-test-version'));
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->assertTrue(is_executable($path));
        }
    }

    public function testVendorDirectoryLocation(): void
    {
        // The real lookup, not the temp dir setUp() points Platform at.
        $this->restoreVendorDirEnv();

        $vendorDir = (new \ReflectionMethod(Platform::class, 'getVendorDir'))->invoke(null);

        $this->assertIsString($vendorDir);
        $this->assertDirectoryExists($vendorDir, 'Vendor directory could not be located');
        $this->assertStringEndsWith('/vendor', $vendorDir, 'Incorrect vendor directory path');
    }

    // --- helpers ---

    /**
     * @param list<array{int, int}> $calls the bytes so far and in all
     */
    private function assertDownloadProgress(array $calls, int $size): void
    {
        $this->assertNotSame([], $calls);
        $this->assertSame([$size, $size], $calls[count($calls) - 1]);
        $done = array_column($calls, 0);
        $sorted = $done;
        sort($sorted);
        $this->assertSame($sorted, $done);
    }

    private function installer(string $mode, string $barrier = '', int $workers = 0): Process
    {
        $process = new Process(
            [
                PHP_BINARY,
                dirname(__DIR__) . '/fixtures/install-engine.php',
                dirname(__DIR__, 2) . '/vendor/autoload.php',
                $mode,
                self::realEngine(),
                $this->tempRoot . '/downloads.log',
                $barrier,
                (string) $workers,
            ],
            null,
            ['COMPOSER_VENDOR_DIR' => $this->tempRoot . '/vendor']
        );
        $process->setTimeout(60);

        return $process;
    }

    private function serveBytes(string $bytes): void
    {
        Platform::useDownloader(function (string $url, string $file) use ($bytes): void {
            $this->downloads[] = $url;
            file_put_contents($file, $bytes);
        });
    }

    /**
     * Serves a copy of the engine Composer installed, whose SHA-256 is this host's pin.
     */
    private function serveRealEngine(): void
    {
        $source = self::realEngine();
        Platform::useDownloader(function (string $url, string $file) use ($source): void {
            $this->downloads[] = $url;
            copy($source, $file);
        });
    }

    private static function realEnginePath(): string
    {
        return dirname(__DIR__, 2) . '/vendor/bin/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test');
    }

    /**
     * The engine Composer installed. Fails rather than skips, so a job without it can't pass.
     */
    private static function realEngine(): string
    {
        $path = self::realEnginePath();
        if (! is_file($path) || hash_file('sha256', $path) !== self::hostPin()) {
            self::fail("No engine with this host's pinned SHA-256 at {$path}: run composer install");
        }

        return $path;
    }

    private static function hostPlatform(): string
    {
        $platform = (new \ReflectionMethod(Platform::class, 'detectPlatform'))->invoke(null);
        self::assertIsString($platform);

        return $platform;
    }

    private static function hostPin(): string
    {
        $pins = (new \ReflectionClassConstant(Platform::class, 'ASSET_SHA256'))->getValue();
        self::assertIsArray($pins);
        $pin = $pins[self::hostPlatform()] ?? null;
        self::assertIsString($pin, 'This host has no pinned engine');

        return $pin;
    }

    /**
     * @param list<string> $expected
     */
    private function assertBinDirHolds(array $expected): void
    {
        $entries = array_values(array_diff(scandir($this->binDir) ?: [], ['.', '..']));
        sort($entries);
        sort($expected);
        $this->assertSame($expected, $entries);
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
}
