<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\LocalServer;
use VoltTest\Engine;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\Progress;
use VoltTest\Result;
use VoltTest\VoltTest;

/**
 * Real runs of the engine Composer installed in vendor/bin, against a local `php -S` server.
 */
#[Group('engine-smoke')]
class EngineSmokeTest extends TestCase
{
    private LocalServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        ErrorHandler::register();

        $this->server = new LocalServer();
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testPassingRun(): void
    {
        $test = $this->test('2s');

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertTrue($result->passed());
        $this->assertSame('completed', $result->status);
        $summary = $result->toArray()['summary'] ?? null;
        $this->assertIsArray($summary);
        $this->assertGreaterThan(0, $summary['total_requests'], 'The engine ran no requests');
        $this->assertSame(0, $summary['failed_requests']);
    }

    public function testRunWithFailingThresholdsReturnsAResult(): void
    {
        $test = $this->test('1s')->thresholds(['p95 < 1us']);

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertFalse($result->passed());
        $this->assertSame('completed', $result->status);
    }

    public function testOnProgressGetsLiveWindows(): void
    {
        // The engine writes each window about a second after it ends, so a 3 s run returns only
        // about 1 s after its first window; 5 s leaves room.
        $test = $this->test('5s');
        /** @var list<array{Progress, float}> $calls */
        $calls = [];

        $test->run(function (Progress $p) use (&$calls): void {
            $calls[] = [$p, microtime(true)];
        });
        $returned = microtime(true);

        $this->assertGreaterThanOrEqual(2, count($calls));
        // Windows read only after the engine exited would all arrive at the end.
        $this->assertGreaterThanOrEqual(1.0, $returned - $calls[0][1], 'The first window arrived less than 1 s before run() returned');
        // Windows end on whole seconds, so the first and last can be a few ms long: the first may
        // close before a VU starts, and a last one under 0.5 ms rounds to the elapsed before it.
        $elapsed = array_map(fn (array $call) => $call[0]->elapsed->toMilliseconds(), $calls);
        for ($i = 1; $i < count($elapsed); $i++) {
            $this->assertGreaterThanOrEqual($elapsed[$i - 1], $elapsed[$i]);
        }
        $this->assertNotSame([], array_filter($calls, fn (array $call) => $call[0]->activeVirtualUsers > 0), 'No window had an active virtual user');
    }

    public function testInvalidImportedStepThrowsTheEngineError(): void
    {
        $test = VoltTest::fromJson(json_encode([
            'schema_version' => '2.0',
            'name' => 'Imported',
            'virtual_users' => 1,
            'duration' => '1s',
            'scenarios' => [[
                'name' => 'S',
                'steps' => [['name' => 'Home', 'bogus' => 1, 'request' => ['method' => 'GET', 'url' => $this->server->url() . '/']]],
            ]],
        ], JSON_THROW_ON_ERROR))->engine(self::engine());

        try {
            $test->run();
            $this->fail('run() returned for a definition the engine refuses');
        } catch (EngineException $e) {
            $this->assertStringStartsWith('The engine could not run the test: Error: test definition: ', $e->getMessage());
            $this->assertStringContainsString('scenarios[0].steps[0].bogus', $e->getMessage());
            $this->assertSame(2, $e->exitCode());
        }
    }

    public function testRunPrintsNothing(): void
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/fixtures/quiet-run.php',
            dirname(__DIR__) . '/vendor/autoload.php',
            self::engine()->binaryPath(),
            $this->server->url() . '/',
        ]);
        $process->setTimeout(60);

        $process->run();

        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame('', $process->getOutput());
        $this->assertSame(0, $process->getExitCode());
    }

    public function testRunWithoutEngineInstallsTheEngineFirstAndPrintsNothing(): void
    {
        $root = sys_get_temp_dir() . '/volt-test-locate-run-' . bin2hex(random_bytes(6));
        mkdir($root . '/vendor', 0755, true);
        mkdir($root . '/empty');
        $engine = self::engine()->binaryPath();
        $engineHash = hash_file('sha256', $engine);
        $installed = $root . '/vendor/bin/' . basename($engine);

        try {
            $process = new Process(
                [
                    PHP_BINARY,
                    __DIR__ . '/fixtures/locate-run.php',
                    dirname(__DIR__) . '/vendor/autoload.php',
                    $engine,
                    $root . '/downloads.log',
                    $this->server->url() . '/',
                ],
                null,
                ['COMPOSER_VENDOR_DIR' => $root . '/vendor', 'VOLTTEST_BINARY' => false] + self::pathEnv($root . '/empty')
            );
            $process->setTimeout(60);

            $process->run();

            $this->assertSame('', $process->getErrorOutput());
            $this->assertSame('', $process->getOutput());
            $this->assertSame(0, $process->getExitCode());
            $this->assertSame(1, count(file($root . '/downloads.log') ?: []), 'run() did not download the engine exactly once');
            $this->assertSame($engineHash, hash_file('sha256', $installed));
            $this->assertSame($engineHash, hash_file('sha256', $engine), 'The installed engine was replaced');
        } finally {
            foreach ([$installed, $root . '/vendor/bin/.volt-test-version', $root . '/vendor/bin/.volt-test.lock', $root . '/downloads.log'] as $file) {
                @unlink($file);
            }
            @rmdir($root . '/vendor/bin');
            @rmdir($root . '/vendor');
            @rmdir($root . '/empty');
            @rmdir($root);
        }
    }

    public function testRunWithoutEngineUsesTheEngineOnPathAndPrintsNothing(): void
    {
        $root = sys_get_temp_dir() . '/volt-test-path-run-' . bin2hex(random_bytes(6));
        mkdir($root . '/vendor', 0755, true);
        mkdir($root . '/path');
        $engine = self::engine()->binaryPath();
        $onPath = $root . '/path/' . basename($engine);
        copy($engine, $onPath);
        chmod($onPath, 0755);

        try {
            $process = new Process(
                [
                    PHP_BINARY,
                    __DIR__ . '/fixtures/locate-run.php',
                    dirname(__DIR__) . '/vendor/autoload.php',
                    $engine,
                    $root . '/downloads.log',
                    $this->server->url() . '/',
                ],
                null,
                // An empty vendor dir: falling through to Composer's bin directory would log a download.
                ['COMPOSER_VENDOR_DIR' => $root . '/vendor', 'VOLTTEST_BINARY' => false] + self::pathEnv($root . '/path')
            );
            $process->setTimeout(60);

            $process->run();

            $this->assertSame('', $process->getErrorOutput());
            $this->assertSame('', $process->getOutput());
            $this->assertSame(0, $process->getExitCode());
            $this->assertFileDoesNotExist($root . '/downloads.log', 'run() installed an engine instead of using the one on PATH');
            $this->assertFileDoesNotExist($root . '/vendor/bin');
        } finally {
            self::removeTree($root);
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

    /**
     * PATH for a child process, holding only $dir.
     *
     * @return array<string, string>
     */
    private static function pathEnv(string $dir): array
    {
        // Windows names it Path, and the child must not inherit both.
        return PHP_OS_FAMILY === 'Windows' ? ['PATH' => $dir, 'Path' => $dir] : ['PATH' => $dir];
    }

    private function test(string $duration): VoltTest
    {
        $test = VoltTest::create('Smoke')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 2, duration: $duration));
        $test->scenario('Browse')
            ->step('Home')
            ->get($this->server->url() . '/')
            ->thinkTime('20ms')
            ->checkStatus(200, name: 'ok');

        return $test;
    }

    /**
     * The engine Composer installed. Fails rather than skips, so a CI job without it can't pass.
     */
    private static function engine(): Engine
    {
        $path = dirname(__DIR__) . '/vendor/bin/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test');
        if (! is_file($path)) {
            self::fail("No engine at {$path}: run composer install to download the engine");
        }

        return Engine::at($path);
    }
}
