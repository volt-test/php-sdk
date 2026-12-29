<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\EngineLookupEnvironment;
use Tests\Support\TestableProcessManager;
use VoltTest\Engine;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\UnsupportedByEngineException;
use VoltTest\Platform;
use VoltTest\ProcessManager;
use VoltTest\Result\Result;
use VoltTest\VoltTest;

/**
 * Engine::locate()'s order: VOLTTEST_BINARY, then PATH, then Composer's bin directory. PATH,
 * VOLTTEST_BINARY and the vendor dir point at temp dirs in every test, and the downloader fails
 * the test unless a test serves the engine, so nothing reaches the network.
 */
class EngineLocateTest extends TestCase
{
    use EngineLookupEnvironment;

    private const VERSION = 'v2.0.0-preview.3';

    private const ENGINE_20 = '{"engine_version":"2.0.0","protocol_version":2,"supported_schema_versions":["1","2.0"]}';

    private const ENGINE_1 = '{"engine_version":"1.2.0","supported_schema_versions":["1"]}';

    /** Says it supports 2.0, but keeps cookies and extracted values between iterations. */
    private const ENGINE_OLD_PREVIEW = '{"engine_version":"2.0.0-preview.2","protocol_version":3,"supported_schema_versions":["1","2.0"]}';

    private const OLDEST = ' The oldest engine version that works is ' . self::VERSION . '.';

    private const PATH_FIX = ' It was found on PATH. SDK 2.x needs the 2.0 preview engine: upgrade or remove the engine on '
        . 'PATH, or point VOLTTEST_BINARY or Engine::at() at a 2.0 preview binary.' . self::OLDEST;

    private const ENV_FIX = ' It is the binary VOLTTEST_BINARY names. SDK 2.x needs the 2.0 preview engine: point '
        . 'VOLTTEST_BINARY or Engine::at() at a 2.0 preview binary, or unset VOLTTEST_BINARY.' . self::OLDEST;

    private string $tempRoot;

    private string $binDir;

    private string|false $previousVendorDirEnv = false;

    private string|false $previousCwd = false;

    /** @var list<string> */
    private array $downloads = [];

    protected function setUp(): void
    {
        $this->previousVendorDirEnv = getenv('COMPOSER_VENDOR_DIR');
        $this->previousCwd = getcwd();
        // Resolved, because locate() returns VOLTTEST_BINARY as a real path (native separators,
        // so VOLTTEST_BINARY expectations go through realpath() too).
        $this->tempRoot = realpath(sys_get_temp_dir()) . '/volt-test-locate-test-' . bin2hex(random_bytes(6));
        if (! mkdir($this->tempRoot . '/vendor', 0755, true)) {
            throw new \RuntimeException("Could not create {$this->tempRoot}/vendor");
        }
        $this->binDir = $this->tempRoot . '/vendor/bin';
        putenv('COMPOSER_VENDOR_DIR=' . $this->tempRoot . '/vendor');
        $this->isolateEngineLookup();

        Platform::useDownloader(function (string $url): void {
            $this->downloads[] = $url;

            throw new \RuntimeException("Unexpected download of $url");
        });
    }

    protected function tearDown(): void
    {
        if ($this->previousCwd !== false) {
            chdir($this->previousCwd);
        }
        Platform::useDownloader(null);
        Platform::usePlatform(null);
        putenv($this->previousVendorDirEnv === false ? 'COMPOSER_VENDOR_DIR' : 'COMPOSER_VENDOR_DIR=' . $this->previousVendorDirEnv);
        $this->restoreEngineLookup();
        self::removeTree($this->tempRoot);
        ErrorHandler::unregister();
    }

    // --- order ---

    public function testVolttestBinaryWinsOverPathAndComposerBin(): void
    {
        $env = $this->fakeEngine($this->dir('env'));
        $this->setPath($this->dir('path'));
        $this->fakeEngine($this->dir('path'));
        $this->installComposerEngine();
        putenv('VOLTTEST_BINARY=' . $env);

        $this->assertSame([realpath($env), 'VOLTTEST_BINARY'], Engine::locate()->resolve());
        $this->assertSame(realpath($env), Engine::locate()->binaryPath());
        $this->assertSame([], $this->downloads);
    }

    #[Group('engine-smoke')]
    public function testPathWinsOverComposerBin(): void
    {
        $this->setPath($this->dir('empty'), $this->dir('first'), $this->dir('second'));
        $first = $this->fakeEngine($this->dir('first'));
        $this->fakeEngine($this->dir('second'));
        $this->installComposerEngine();

        $this->assertSame([$first, 'PATH'], Engine::locate()->resolve());
        $this->assertSame([], $this->downloads);
    }

    public function testComposerBinWhenNeitherVolttestBinaryNorPathHasAnEngine(): void
    {
        $this->serveRealEngine();

        $this->assertSame([Platform::getBinaryPath(), null], Engine::locate()->resolve());
        $this->assertCount(1, $this->downloads);
        $this->assertSame(self::hostPin(), hash_file('sha256', Platform::getBinaryPath()));
    }

    public function testInstalledComposerEngineIsUsedWithoutDownload(): void
    {
        $this->installComposerEngine();

        $this->assertSame([Platform::getBinaryPath(), null], Engine::locate()->resolve());
        $this->assertSame([], $this->downloads);
    }

    public function testLookupHappensWhenTheTestRunsNotWhenLocateIsCalled(): void
    {
        $engine = Engine::locate();
        $this->installComposerEngine();
        $this->assertSame([Platform::getBinaryPath(), null], $engine->resolve());

        $onPath = $this->fakeEngine($this->dir('path'));
        $this->setPath($this->dir('path'));
        $this->assertSame([$onPath, 'PATH'], $engine->resolve());

        $env = $this->fakeEngine($this->dir('env'));
        putenv('VOLTTEST_BINARY=' . $env);
        $this->assertSame([realpath($env), 'VOLTTEST_BINARY'], $engine->resolve());
    }

    public function testEngineAtIgnoresTheLookup(): void
    {
        putenv('VOLTTEST_BINARY=' . $this->tempRoot . '/missing');
        $this->setPath($this->dir('path'));
        $this->fakeEngine($this->dir('path'));

        $this->assertSame(['/opt/volt-test', null], Engine::at('/opt/volt-test')->resolve());
    }

    public function testEmptyVolttestBinaryIsNotSet(): void
    {
        putenv('VOLTTEST_BINARY=');
        $onPath = $this->fakeEngine($this->dir('path'));
        $this->setPath($this->dir('path'));

        $this->assertSame([$onPath, 'PATH'], Engine::locate()->resolve());
    }

    // --- VOLTTEST_BINARY ---

    /**
     * @return array<string, array{string}>
     */
    public static function badVolttestBinaries(): array
    {
        return [
            'missing file' => ['missing/volt-test'],
            'directory' => ['env'],
            'blank' => [' '],
        ];
    }

    #[DataProvider('badVolttestBinaries')]
    public function testBadVolttestBinaryIsAnErrorWithNoFallback(string $value): void
    {
        $this->dir('env');
        $value = trim($value) === '' ? $value : $this->tempRoot . '/' . $value;
        $this->setPath($this->dir('path'));
        $this->fakeEngine($this->dir('path'));
        $this->installComposerEngine();
        putenv('VOLTTEST_BINARY=' . $value);

        try {
            Engine::locate()->resolve();
            $this->fail('locate() fell back from a VOLTTEST_BINARY that is not an executable file');
        } catch (ConfigException $e) {
            $this->assertSame(
                'VOLTTEST_BINARY is set to "' . $value . '", which is not an executable file. Point it at the '
                . 'VoltTest engine binary, or unset it to use the engine on PATH or the one the SDK installs.',
                $e->getMessage()
            );
        }
        $this->assertSame([], $this->downloads);
    }

    public function testNonExecutableVolttestBinaryIsAnError(): void
    {
        $this->skipOnWindows('Windows has no executable bit');
        $env = $this->fakeEngine($this->dir('env'), mode: 0644);
        putenv('VOLTTEST_BINARY=' . $env);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('VOLTTEST_BINARY is set to "' . $env . '", which is not an executable file.');

        Engine::locate()->resolve();
    }

    public function testRelativeVolttestBinaryResolvesToTheCheckedFile(): void
    {
        $cwd = $this->dir('cwd');
        $inCwd = $this->fakeEngine($cwd);
        $this->setPath($this->dir('path'));
        $this->fakeEngine($this->dir('path'));
        chdir($cwd);
        putenv('VOLTTEST_BINARY=' . self::binaryName());

        $this->assertSame([realpath($inCwd), 'VOLTTEST_BINARY'], Engine::locate()->resolve());
    }

    public function testBareNameVolttestBinaryRunsTheFileInTheWorkingDirectoryNotOneOnPath(): void
    {
        $this->skipOnWindows('The fake engine is a POSIX sh script');
        $cwd = $this->dir('cwd');
        $cwdMarker = $this->tempRoot . '/ran-cwd';
        $pathMarker = $this->tempRoot . '/ran-path';
        $this->fakeEngine($cwd, runMarker: $cwdMarker);
        $this->fakeEngine($this->dir('path'), versionReport: self::ENGINE_1, runMarker: $pathMarker);
        $this->setPath($this->dir('path'));
        chdir($cwd);
        putenv('VOLTTEST_BINARY=' . self::binaryName());

        $result = $this->runnableTest()->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertTrue($result->passed());
        $this->assertFileExists($cwdMarker);
        $this->assertFileDoesNotExist($pathMarker);
        $this->assertSame([], $this->downloads);
    }

    // --- PATH walk ---

    #[Group('engine-smoke')]
    public function testEmptyPathEntriesNeverSearchTheWorkingDirectory(): void
    {
        $cwd = $this->dir('cwd');
        $this->fakeEngine($cwd);
        chdir($cwd);
        putenv('PATH=' . PATH_SEPARATOR . $this->emptyPathDir() . PATH_SEPARATOR . PATH_SEPARATOR);
        $this->installComposerEngine();

        $this->assertSame([Platform::getBinaryPath(), null], Engine::locate()->resolve());
    }

    #[Group('engine-smoke')]
    public function testPathMatchMustBeAFile(): void
    {
        mkdir($this->dir('first') . '/' . self::binaryName());
        $second = $this->fakeEngine($this->dir('second'));
        $this->setPath($this->dir('first'), $this->dir('second'));

        $this->assertSame([$second, 'PATH'], Engine::locate()->resolve());
    }

    public function testPathMatchMustBeExecutableOffWindows(): void
    {
        $this->skipOnWindows('Windows has no executable bit');
        $this->fakeEngine($this->dir('first'), mode: 0644);
        $second = $this->fakeEngine($this->dir('second'));
        $this->setPath($this->dir('first'), $this->dir('second'));

        $this->assertSame([$second, 'PATH'], Engine::locate()->resolve());
    }

    // Alone: open_basedir can't be widened again.
    #[RunInSeparateProcess]
    public function testAPathFolderThatPhpMayNotReadIsSkipped(): void
    {
        $engine = $this->fakeEngine($this->dir('path'));
        $temp = dirname($this->tempRoot);
        $this->setPath(dirname($temp), $this->dir('path'));
        $this->assertNotFalse(ini_set('open_basedir', implode(PATH_SEPARATOR, [dirname(__DIR__, 2), sys_get_temp_dir(), $temp])));

        // A PHP warning about the first folder would fail the suite.
        $this->assertSame([$engine, 'PATH'], Engine::locate()->resolve());
    }

    #[Group('engine-smoke')]
    public function testWindowsLooksForTheExeWithoutAnExecutableBit(): void
    {
        Platform::usePlatform('Windows', 'AMD64');
        $this->fakeEngine($this->dir('first'), 'volt-test');
        $exe = $this->fakeEngine($this->dir('second'), 'volt-test.exe', 0644);
        putenv('PATH=' . $this->dir('first') . ';"' . $this->dir('second') . '"');

        $this->assertSame([$this->dir('second') . DIRECTORY_SEPARATOR . 'volt-test.exe', 'PATH'], Engine::locate()->resolve());
        $this->assertFileExists($exe);
    }

    #[Group('engine-smoke')]
    public function testWindowsReadsPathUnderItsWindowsName(): void
    {
        Platform::usePlatform('Windows', 'AMD64');
        $this->fakeEngine($this->dir('path'), 'volt-test.exe');
        putenv('PATH');
        putenv('Path=' . $this->dir('path'));

        $this->assertSame([$this->dir('path') . DIRECTORY_SEPARATOR . 'volt-test.exe', 'PATH'], Engine::locate()->resolve());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function replacedEngines(): array
    {
        return ['1.x' => ['v1.2.0', self::ENGINE_1], 'an older 2.0 preview' => ['v2.0.0-preview.2', self::ENGINE_OLD_PREVIEW]];
    }

    #[Group('engine-smoke')]
    #[DataProvider('replacedEngines')]
    public function testOldEngineInComposerBinOnPathIsReplacedNotReported(string $version, string $versionReport): void
    {
        // An engine left by an SDK upgrade, executable, with its version file, and Composer's
        // bin directory on PATH under another spelling, as `composer test` does.
        mkdir($this->binDir);
        file_put_contents(Platform::getBinaryPath(), self::engineScript($versionReport, 0));
        chmod(Platform::getBinaryPath(), 0755);
        file_put_contents($this->binDir . '/.volt-test-version', $version);
        $this->setPath($this->emptyPathDir(), $this->binDir . '/../bin');
        $this->serveRealEngine();

        $resolved = Engine::locate()->resolve();

        $this->assertSame([Platform::getBinaryPath(), null], $resolved);
        $this->assertCount(1, $this->downloads);
        $this->assertSame(self::hostPin(), hash_file('sha256', Platform::getBinaryPath()));
        $this->assertSame(self::VERSION, file_get_contents($this->binDir . '/.volt-test-version'));
        // The real version check passes: no "too old" error.
        $manager = new ProcessManager(...$resolved);
        (new \ReflectionMethod(ProcessManager::class, 'checkEngineVersion'))->invoke($manager);
        // The installed engine has the cloud modes, so cloud() works without VOLTTEST_BINARY.
        $manager->checkCloudSupport();
    }

    public function testComposerBinFirstOnPathIsSkippedForALaterPathEngine(): void
    {
        // The same engine whether Composer put its bin directory on PATH or not.
        $this->installComposerEngine();
        $later = $this->fakeEngine($this->dir('later'));
        $this->setPath($this->binDir, $this->dir('later'));

        $this->assertSame([$later, 'PATH'], Engine::locate()->resolve());
        $this->assertSame([], $this->downloads);
    }

    // --- engines that can't run 2.0 ---

    public function testOldEngineOnPathFailsNamingPathAndTheFix(): void
    {
        $this->setPath($this->dir('path'));
        $onPath = $this->fakeEngine($this->dir('path'), versionReport: self::ENGINE_1);
        $this->installComposerEngine();

        [$path, $foundIn] = Engine::locate()->resolve();
        $processManager = new TestableProcessManager($path, $foundIn);
        $processManager->setMockEngineVersion(0, self::ENGINE_1);

        $this->assertSame(
            "The engine at $onPath (version 1.2.0) supports schema versions 1, not 2.0." . self::PATH_FIX,
            $this->versionError($processManager)
        );
        $this->assertFalse($processManager->wasProcessStarted());
    }

    public function testOldEngineInVolttestBinaryFailsNamingTheVariableAndTheFix(): void
    {
        $env = $this->fakeEngine($this->dir('env'), versionReport: self::ENGINE_1);
        putenv('VOLTTEST_BINARY=' . $env);

        [$path, $foundIn] = Engine::locate()->resolve();
        $processManager = new TestableProcessManager($path, $foundIn);
        $processManager->setMockEngineVersion(0, self::ENGINE_1);

        $this->assertSame(
            'The engine at ' . realpath($env) . ' (version 1.2.0) supports schema versions 1, not 2.0.' . self::ENV_FIX,
            $this->versionError($processManager)
        );
        $this->assertFalse($processManager->wasProcessStarted());
    }

    public function testEngineThatRefusesTheVersionFlagNamesWhereItWasFound(): void
    {
        $processManager = new TestableProcessManager('/usr/local/bin/volt-test', 'PATH');
        $processManager->setMockEngineVersion(2, "unknown flag: --json\n");

        $this->assertSame(
            'The engine at /usr/local/bin/volt-test exited with code 2 on --version --json (unknown flag: --json).' . self::PATH_FIX,
            $this->versionError($processManager)
        );
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function multiByteCharacters(): array
    {
        // The character, and how many fit in 200 bytes after a 1-byte 'x'.
        return ['2 bytes' => ['é', 99], '3 bytes' => ['€', 66], '4 bytes' => ['🚀', 49]];
    }

    #[DataProvider('multiByteCharacters')]
    public function testLongVersionErrorIsCutOnAUtf8Boundary(string $character, int $kept): void
    {
        $processManager = new TestableProcessManager('/usr/local/bin/volt-test', 'PATH');
        $processManager->setMockEngineVersion(2, 'x' . str_repeat($character, 120));

        $message = $this->versionError($processManager);

        $this->assertTrue(mb_check_encoding($message, 'UTF-8'));
        $this->assertSame(
            'The engine at /usr/local/bin/volt-test exited with code 2 on --version --json (x'
            . str_repeat($character, $kept) . '...).' . self::PATH_FIX,
            $message
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function lookupSources(): array
    {
        return ['PATH' => ['PATH'], 'VOLTTEST_BINARY' => ['VOLTTEST_BINARY']];
    }

    #[DataProvider('lookupSources')]
    public function testRunWithAnOldEngineFailsBeforeTheRun(string $source): void
    {
        $this->skipOnWindows('The fake engine is a POSIX sh script');
        $marker = $this->tempRoot . '/ran';
        $engine = $this->fakeEngine($this->dir('found'), versionReport: self::ENGINE_1, runMarker: $marker);
        $source === 'PATH' ? $this->setPath($this->dir('found')) : putenv('VOLTTEST_BINARY=' . $engine);
        $this->installComposerEngine();

        try {
            $this->runnableTest()->run();
            $this->fail('run() started an engine that only supports schema version 1');
        } catch (ConfigException $e) {
            $this->assertSame(
                "The engine at $engine (version 1.2.0) supports schema versions 1, not 2.0."
                . ($source === 'PATH' ? self::PATH_FIX : self::ENV_FIX),
                $e->getMessage()
            );
        }
        $this->assertFileDoesNotExist($marker);
        $this->assertSame([], $this->downloads);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function placesOfAnOldPreview(): array
    {
        return [
            'PATH' => ['PATH', ' It was found on PATH: replace or remove it there'],
            'VOLTTEST_BINARY' => ['VOLTTEST_BINARY', ' It is the binary VOLTTEST_BINARY names: point'],
            'Engine::at()' => ['Engine::at()', ' If Engine::at() names this one, point it at a newer engine'],
        ];
    }

    #[DataProvider('placesOfAnOldPreview')]
    public function testRunAndDispatchRefuseAnOlderPreviewBeforeTheRun(string $place, string $fix): void
    {
        $this->skipOnWindows('The fake engine is a POSIX sh script');
        $marker = $this->tempRoot . '/ran';
        $path = $this->fakeEngine($this->dir('found'), versionReport: self::ENGINE_OLD_PREVIEW, runMarker: $marker);
        $this->installComposerEngine();
        $engine = Engine::locate();
        match ($place) {
            'PATH' => $this->setPath($this->dir('found')),
            'VOLTTEST_BINARY' => putenv('VOLTTEST_BINARY=' . $path),
            default => $engine = Engine::at($path),
        };
        $test = $this->runnableTest()->engine($engine);

        foreach ([$test->run(...), $test->cloud('vt_' . str_repeat('a', 32))->dispatch(...)] as $call) {
            try {
                $call();
                $this->fail('An older 2.0 preview was started');
            } catch (UnsupportedByEngineException $e) {
                $this->assertStringStartsWith("The engine at {$path} (version 2.0.0-preview.2) is too old for this SDK", $e->getMessage());
                $this->assertStringContainsString($fix, $e->getMessage());
                $this->assertStringEndsWith(self::OLDEST, $e->getMessage());
            }
        }
        $this->assertFileDoesNotExist($marker);
        $this->assertSame([], $this->downloads);
    }

    #[DataProvider('lookupSources')]
    public function testRunStartsTheEngineItFound(string $source): void
    {
        $this->skipOnWindows('The fake engine is a POSIX sh script');
        $marker = $this->tempRoot . '/ran';
        $engine = $this->fakeEngine($this->dir('found'), runMarker: $marker);
        $source === 'PATH' ? $this->setPath($this->dir('found')) : putenv('VOLTTEST_BINARY=' . $engine);

        $result = $this->runnableTest()->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertTrue($result->passed());
        $this->assertFileExists($marker);
        $this->assertSame([], $this->downloads);
    }

    // --- helpers ---

    private function runnableTest(): VoltTest
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        return $test;
    }

    private function versionError(ProcessManager $processManager): string
    {
        try {
            $processManager->execute([]);
        } catch (ConfigException $e) {
            return $e->getMessage();
        }

        $this->fail('execute() ran an engine that failed the version check');
    }

    private function dir(string $name): string
    {
        $dir = $this->tempRoot . '/' . $name;
        if (! is_dir($dir)) {
            mkdir($dir);
        }

        return $dir;
    }

    private function setPath(string ...$dirs): void
    {
        putenv('PATH=' . implode(PATH_SEPARATOR, $dirs));
    }

    /**
     * A POSIX sh engine in $dir that answers --version --json with $versionReport and otherwise
     * reads stdin, creates $runMarker and prints a passing document. Only builtins, because PATH
     * points at temp dirs. On Windows the file is only looked up, never run.
     */
    private function fakeEngine(
        string $dir,
        ?string $name = null,
        int $mode = 0755,
        string $versionReport = self::ENGINE_20,
        string $runMarker = '/dev/null',
    ): string {
        $path = $dir . DIRECTORY_SEPARATOR . ($name ?? self::binaryName());
        file_put_contents($path, self::engineScript($versionReport, 0, $runMarker));
        chmod($path, $mode);

        return $path;
    }

    private static function engineScript(string $versionReport, int $versionExit, string $runMarker = '/dev/null'): string
    {
        return "#!/bin/sh\n"
            . "if [ \"\$1\" = '--version' ]; then printf '%s\\n' " . escapeshellarg($versionReport) . "; exit $versionExit; fi\n"
            . "while IFS= read -r line; do :; done\n"
            . ': > ' . escapeshellarg($runMarker) . "\n"
            . "printf '%s\\n' '{\"passed\":true,\"status\":\"completed\"}'\n";
    }

    /**
     * An engine of the pinned version in Composer's bin directory, so locate() needs no download.
     */
    private function installComposerEngine(): void
    {
        if (! is_dir($this->binDir)) {
            mkdir($this->binDir);
        }
        file_put_contents(Platform::getBinaryPath(), self::engineScript(self::ENGINE_20, 0));
        chmod(Platform::getBinaryPath(), 0755);
        file_put_contents($this->binDir . '/.volt-test-version', self::VERSION);
    }

    /**
     * Serves a copy of the engine Composer installed, whose SHA-256 is this host's pin.
     */
    private function serveRealEngine(): void
    {
        $source = dirname(__DIR__, 2) . '/vendor/bin/' . self::binaryName();
        if (! is_file($source) || hash_file('sha256', $source) !== self::hostPin()) {
            $this->fail("No engine with this host's pinned SHA-256 at {$source}: run composer install");
        }
        Platform::useDownloader(function (string $url, string $file) use ($source): void {
            $this->downloads[] = $url;
            copy($source, $file);
        });
    }

    private static function binaryName(): string
    {
        return PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test';
    }

    private static function hostPin(): string
    {
        $platform = (new \ReflectionMethod(Platform::class, 'detectPlatform'))->invoke(null);
        $pins = (new \ReflectionClassConstant(Platform::class, 'ASSET_SHA256'))->getValue();
        self::assertIsString($platform);
        self::assertIsArray($pins);
        $pin = $pins[$platform] ?? null;
        self::assertIsString($pin, 'This host has no pinned engine');

        return $pin;
    }

    private function skipOnWindows(string $reason): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped($reason);
        }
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
