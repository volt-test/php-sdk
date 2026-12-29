<?php

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalServer;
use Tests\Support\StopDriver;

/**
 * What happens to the engine when PHP ends in the middle of run(). Each test runs the driver script,
 * whose PHP really ends, with the fake engine or the one Composer installed in vendor/bin.
 */
#[Group('posix-signals')]
class ShutdownTest extends TestCase
{
    private const STARTED = '{"event":"started","time":"2026-12-19T10:00:00Z"}' . "\n";

    private const WINDOW = '{"event":"window","window_start":"2026-12-19T10:00:00Z","window_end":"2026-12-19T10:00:01Z",'
        . '"active_virtual_users":1,"total_requests":1,"failed_requests":0,"requests_per_second":1,"error_rate":0}' . "\n";

    // disable_functions, as some hosts set it. The engine runs with pcntl.
    private const NO_PCNTL = ['-d', 'disable_functions=pcntl_signal,pcntl_async_signals'];

    private StopDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX signals only');
        }
        if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Needs ext-pcntl and ext-posix');
        }
        $this->driver = new StopDriver();
    }

    protected function tearDown(): void
    {
        if (isset($this->driver)) {
            $this->driver->cleanUp();
        }
        parent::tearDown();
    }

    // --- the engine gets one SIGTERM and time to end ---

    /**
     * @return array<string, array{string, int, string, list<string>}>
     */
    public static function endsInOnProgress(): array
    {
        return [
            'one big allocation' => ['big', 255, 'Allowed memory size', []],
            'many small allocations' => ['small', 255, 'Allowed memory size', []],
            'max_execution_time' => ['timeout', 255, 'Maximum execution time', []],
            'exit()' => ['exit', 7, '', []],
            'fatal error without pcntl' => ['big', 255, 'Allowed memory size', self::NO_PCNTL],
            'exit() without pcntl' => ['exit', 7, '', self::NO_PCNTL],
        ];
    }

    /**
     * @param list<string> $phpOptions
     */
    #[DataProvider('endsInOnProgress')]
    public function testTheEngineStopsWhenPhpEndsInOnProgress(string $how, int $exitCode, string $error, array $phpOptions): void
    {
        $ended = $this->driver->file('ended');
        $this->startRun(['die' => $how, 'progress_sleep_ms' => 200], [['sleep_ms' => 300], ['touch' => $ended]], $phpOptions);
        $pid = $this->driver->enginePid();

        $process = $this->driver->wait(20);

        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertSame($exitCode, $process->getExitCode(), $output);
        // The one error is the app's: the SDK's shutdown function hits no limit of its own.
        $this->assertSame($error === '' ? 0 : 1, preg_match_all('/^(?:PHP )?Fatal error: /m', $process->getOutput()), $output);
        $this->assertStringContainsString($error, $output);
        $this->assertSame([SIGTERM], array_column($this->driver->engineSignals(), 0));
        $this->assertFileExists($ended, 'The engine was killed before it could end');
        $this->assertTrue(StopDriver::waitGone($pid, 1), 'The engine outlived PHP');
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function endsInASignalHandler(): array
    {
        return ['exit()' => ['exit_on', 7], 'fatal error' => ['fatal_on', 255]];
    }

    #[DataProvider('endsInASignalHandler')]
    public function testTheEngineStopsWhenPhpEndsInAHandlerOfAnotherSignal(string $how, int $exitCode): void
    {
        $ended = $this->driver->file('ended');
        $this->startRun([$how => SIGUSR1], [['sleep_ms' => 300], ['touch' => $ended]]);
        $pid = $this->driver->enginePid();
        $this->driver->waitForFile($this->driver->file('progress'), 10, mark: true);

        $this->driver->signalPhp(SIGUSR1);
        $process = $this->driver->wait(20);

        $this->assertSame($exitCode, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $this->assertSame([SIGTERM], array_column($this->driver->engineSignals(), 0));
        $this->assertFileExists($ended, 'The engine was killed before it could end');
        $this->assertTrue(StopDriver::waitGone($pid, 1), 'The engine outlived PHP');
    }

    public function testAnEngineThatIgnoresTheSignalIsKilledAfterTwoSeconds(): void
    {
        $this->startRun(['die' => 'big'], [['sleep_ms' => 30000]]);
        $pid = $this->driver->enginePid();

        $process = $this->driver->wait(20);
        $end = microtime(true);

        $this->assertSame(255, $process->getExitCode());
        $signals = $this->driver->engineSignals();
        $this->assertSame([SIGTERM], array_column($signals, 0));
        $this->assertGreaterThanOrEqual(1.9, $end - $signals[0][1], 'Killed too early');
        $this->assertLessThan(8, $end - $signals[0][1]);
        $this->assertTrue(StopDriver::waitGone($pid, 1), 'The engine still runs');
    }

    // --- what must not wait or stop anything ---

    public function testAnExceptionFromOnProgressStopsTheEngineAtOnce(): void
    {
        $this->startRun(['die' => 'throw'], [['sleep_ms' => 30000]]);
        $pid = $this->driver->enginePid();

        $process = $this->driver->wait(20);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $report = $this->driver->report();
        $this->assertSame(['HostHandlerException', 'onProgress'], [$report['class'] ?? null, $report['message'] ?? null]);
        $this->assertIsFloat($report['returned_at'] ?? null);
        $this->assertLessThan(2, $report['returned_at'] - (float) file_get_contents($this->driver->file('progress')), 'run() waited for the engine');
        $this->assertTrue(StopDriver::waitGone($pid, 1), 'The engine still runs');
    }

    public function testTheEndOfAForkedChildLeavesTheEngineRunning(): void
    {
        $this->startRun(['die' => 'fork'], [], steps: [['sleep_ms' => 700], ['stdout' => '{"passed":true,"status":"completed"}' . "\n"]]);

        $this->driver->wait(20);

        $report = $this->driver->report();
        $this->assertSame(['result', 'completed'], [$report['outcome'] ?? null, $report['status'] ?? null], (string) json_encode($report));
        $this->assertSame([], $this->driver->engineSignals());
    }

    public function testASecondCtrlCReachesTheEngineAndPhpWaitsForItsResult(): void
    {
        $this->startRun([], [['sleep_ms' => 700], ['stdout' => '{"passed":false,"status":"stopped"}' . "\n"]]);
        $this->driver->waitForFile($this->driver->file('progress'), 10, mark: true);

        $this->driver->signalGroup(SIGINT);
        usleep(200_000);
        $this->driver->signalGroup(SIGINT);
        $process = $this->driver->wait(20);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        $report = $this->driver->report();
        $this->assertSame(['stopped', 'stopped'], [$report['outcome'] ?? null, $report['status'] ?? null], (string) json_encode($report));
        // Both came from the terminal: the SDK sent none.
        $this->assertSame([SIGINT, SIGINT], array_column($this->driver->engineSignals(), 0));
        $this->assertSame([], $this->driver->sends());
    }

    // --- the real engine ---

    /**
     * @return array<string, array{string, int}>
     */
    public static function endsWithTheRealEngine(): array
    {
        return [
            'one big allocation' => ['big', 255],
            'many small allocations' => ['small', 255],
            'max_execution_time' => ['timeout', 255],
            'exit()' => ['exit', 7],
        ];
    }

    #[DataProvider('endsWithTheRealEngine')]
    public function testTheRealEngineStopsLongBeforeTheEndOfItsTest(string $how, int $exitCode): void
    {
        $binary = dirname(__DIR__) . '/vendor/bin/volt-test';
        $this->assertFileExists($binary, 'Run composer install to download the engine');
        $server = new LocalServer();
        $server->start();

        try {
            $this->driver->start([
                'engine' => 'real',
                'binary' => $binary,
                'die' => $how,
                'progress_mark' => $this->driver->file('progress'),
                'stop_file' => $this->driver->file('stop'),
                'definition' => [
                    'schema_version' => '2.0', 'name' => 'Shutdown', 'virtual_users' => 2, 'duration' => '60s',
                    'scenarios' => [['name' => 'S', 'steps' => [[
                        'name' => 'Home', 'request' => ['method' => 'GET', 'url' => $server->url() . '/'], 'think_time' => '20ms',
                    ]]]],
                ],
            ]);
            $pid = $this->driver->enginePid();
            $process = $this->driver->wait(20);

            $this->assertSame($exitCode, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            $this->assertTrue(StopDriver::waitGone($pid, 1), 'The engine outlived PHP');
            // It ended by itself, with the exit code and the document of a stopped test.
            [$engineExit, $document] = explode("\n", (string) file_get_contents($this->driver->file('stop')), 2);
            $this->assertSame('130', $engineExit);
            $document = json_decode($document, true);
            $this->assertIsArray($document);
            $this->assertSame('stopped', $document['status'] ?? null);
        } finally {
            $server->stop();
        }
    }

    // --- helpers ---

    /**
     * Starts a run whose engine writes a progress window and, while onProgress may still sleep, many
     * more: PHP must read those before it can stop the engine, and needs memory for that. Then the
     * engine runs $steps, or waits for a signal.
     *
     * @param array<string, mixed> $config
     * @param list<array<string, string|int>> $onSignal
     * @param list<string> $phpOptions
     * @param list<array<string, string|int>> $steps
     */
    private function startRun(array $config, array $onSignal, array $phpOptions = [], array $steps = [['wait_signal_ms' => 30000]]): void
    {
        $this->driver->start($config + [
            'progress_mark' => $this->driver->file('progress'),
            'fake' => [
                'steps' => [['stderr' => self::STARTED . self::WINDOW], ['sleep_ms' => 50], ['stderr' => str_repeat(self::WINDOW, 100)], ...$steps],
                'on_signal' => $onSignal,
            ],
        ], ['-d', 'display_errors=1', '-d', 'log_errors=0', ...$phpOptions]);
    }
}
