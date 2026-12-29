<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\StopDriver;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\RunStoppedException;

/**
 * How run() stops the engine when PHP gets SIGINT or SIGTERM: the engine gets one signal and
 * writes its document. Each test runs a driver script in its own process group with the fake
 * engine, which records every signal it receives.
 */
#[Group('posix-signals')]
class StopSignalTest extends TestCase
{
    private const STARTED = '{"event":"started","time":"2026-12-19T10:00:00Z"}' . "\n";

    private const WINDOW = '{"event":"window","window_start":"2026-12-19T10:00:00Z","window_end":"2026-12-19T10:00:01Z",'
        . '"active_virtual_users":1,"total_requests":1,"failed_requests":0,"requests_per_second":1,"error_rate":0}' . "\n";

    private const ABORTING_SIGNAL = '{"event":"aborting","reason":"signal","grace_ms":10000}' . "\n";

    private const ABORTING_THRESHOLD = '{"event":"aborting","reason":"threshold"}' . "\n";

    private const COMPLETED = '{"event":"completed"}' . "\n";

    private const STOPPED_DOCUMENT = '{"schema_version":"2.0","passed":false,"status":"stopped"}' . "\n";

    private const ABORTED_DOCUMENT = '{"schema_version":"2.0","passed":false,"status":"aborted"}' . "\n";

    // The engine's answer to its first signal: aborting about 50 ms later, then the document.
    // It stays up 400 ms, so a second signal sent right after the first is still recorded.
    private const STOPS_ON_SIGNAL = [
        ['sleep_ms' => 50],
        ['stderr' => self::ABORTING_SIGNAL],
        ['sleep_ms' => 400],
        ['stderr' => self::COMPLETED],
        ['stdout' => self::STOPPED_DOCUMENT],
    ];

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

    public function testGroupSigintGivesTheEngineOneSignalAndReturnsItsDocument(): void
    {
        $this->startRunningEngine();

        $this->driver->signalGroup(SIGINT);
        $driver = $this->driver->wait();

        $report = $this->driver->report();
        $this->assertNotNull($report, 'PHP died on the signal: ' . self::describe($driver));
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame(130, $report['exit_code']);
        $this->assertSame([SIGINT], self::signalNumbers($this->driver->engineSignals()));
        $this->assertSame([], $this->driver->sends());
        $this->assertSame(0, $driver->getExitCode());
    }

    public function testSigtermToPhpAloneIsForwardedOnceAfterTheGate(): void
    {
        // The SDK's real 2 s gate.
        $this->startRunningEngine();

        $this->driver->signalPhp(SIGTERM);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $signals = $this->driver->engineSignals();
        $this->assertSame([SIGTERM], self::signalNumbers($signals));
        $after = $signals[0][1] - $this->driver->signalledAt();
        $this->assertGreaterThanOrEqual(1.9, $after, 'The SIGTERM was forwarded before the 2 s gate');
        $this->assertLessThan(3.0, $after, 'The SIGTERM was forwarded long after the 2 s gate');
        $this->assertSame([SIGTERM], self::signalNumbers($this->driver->sends()));
    }

    public function testGroupSigintBeforeStartedGivesOneSignal(): void
    {
        // The engine holds a signal that arrives before the run starts, as the real one does.
        $this->driver->start(['fake' => [
            'steps' => [['sleep_ms' => 1500], ['stderr' => self::STARTED], ['wait_signal_ms' => 30000]],
            'on_signal' => self::STOPS_ON_SIGNAL,
        ]]);
        $this->driver->enginePid();

        $this->driver->signalGroup(SIGINT);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame([SIGINT], self::signalNumbers($this->driver->engineSignals()));
        $this->assertSame([], $this->driver->sends());
    }

    public function testEngineThatTakesLongToStopAfterAbortingGetsNoSecondSignal(): void
    {
        $this->startRunningEngine([
            ['stderr' => self::ABORTING_SIGNAL],
            ['sleep_ms' => 5000],
            ['stderr' => self::COMPLETED],
            ['stdout' => self::STOPPED_DOCUMENT],
        ]);

        $this->driver->signalGroup(SIGINT);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame([SIGINT], self::signalNumbers($this->driver->engineSignals()));
        $this->assertSame([], $this->driver->sends());
    }

    public function testGroupSigintWhileOnProgressBlocksGivesOneSignal(): void
    {
        // aborting waits in the pipe while onProgress sleeps 3 s, past the 2 s gate.
        $mark = $this->driver->file('in-progress');
        $this->driver->start([
            'progress_mark' => $mark,
            'progress_sleep_ms' => 3000,
            'fake' => [
                'steps' => [['stderr' => self::STARTED . self::WINDOW], ['wait_signal_ms' => 30000]],
                'on_signal' => [
                    ['sleep_ms' => 50],
                    ['stderr' => self::ABORTING_SIGNAL],
                    ['sleep_ms' => 4000],
                    ['stderr' => self::COMPLETED],
                    ['stdout' => self::STOPPED_DOCUMENT],
                ],
            ],
        ]);
        $this->driver->waitForFile($mark, 10, mark: true);

        $this->driver->signalGroup(SIGINT);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame([SIGINT], self::signalNumbers($this->driver->engineSignals()));
        $this->assertSame([], $this->driver->sends());
    }

    public function testGroupSigintDuringAThresholdWindDownGivesOneSignal(): void
    {
        $this->startThresholdWindDown();

        $this->driver->signalGroup(SIGINT);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('aborted', $report['status']);
        $this->assertSame(1, $report['exit_code']);
        $this->assertSame([SIGINT], self::signalNumbers($this->driver->engineSignals()));
        $this->assertSame([], $this->driver->sends(), 'The SDK signalled an engine that had its signal');
    }

    public function testSigtermToPhpDuringAThresholdWindDownIsSentAtTheEscalation(): void
    {
        $this->startThresholdWindDown();

        $this->driver->signalPhp(SIGTERM);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('aborted', $report['status']);
        $this->assertSame(1, $report['exit_code']);
        $signals = $this->driver->engineSignals();
        $this->assertSame([SIGTERM], self::signalNumbers($signals));
        // The margin counts from PHP's signal, not from the aborting read 1.5 s before it.
        $after = $signals[0][1] - $this->driver->signalledAt();
        $this->assertGreaterThanOrEqual(2.9, $after, 'The SIGTERM came before the escalation');
        $this->assertLessThan(4.0, $after, 'The SIGTERM came long after the escalation');
        $this->assertSame([SIGTERM], self::signalNumbers($this->driver->sends()), 'The SDK killed the engine or signalled it twice');
    }

    public function testEngineThatIgnoresSignalsIsKilledAfterTheEscalation(): void
    {
        $this->driver->start([
            'gate' => 2.0,
            'margin' => 2.5,
            'fake' => [
                'steps' => [['stderr' => self::STARTED], ['wait_signal_ms' => 30000]],
                'on_signal' => [['stderr' => self::ABORTING_SIGNAL], ['sleep_ms' => 30000]],
            ],
        ]);
        $enginePid = $this->driver->enginePid();

        $this->driver->signalGroup(SIGINT);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertNull($report['status'], 'A killed engine has no document');
        $this->assertIsString($report['message']);
        $this->assertStringContainsString('killed', $report['message']);
        $this->assertSame([SIGINT, SIGTERM], self::signalNumbers($this->driver->engineSignals()));
        $sends = $this->driver->sends();
        $this->assertSame([SIGTERM, SIGKILL], self::signalNumbers($sends));
        $this->assertGreaterThanOrEqual(2.4, $sends[0][1] - $this->driver->signalledAt());
        $this->assertGreaterThanOrEqual(2.4, $sends[1][1] - $sends[0][1]);
        $this->assertTrue(StopDriver::waitGone($enginePid, 2), 'The engine still runs');
    }

    public function testSendingToAnEngineThatJustExitedIsHarmless(): void
    {
        // The forward is due at 2 s; the send seam waits until the engine exited by itself at 3.5 s.
        $this->driver->start([
            'send_after_exit' => true,
            'fake' => [
                'steps' => [
                    ['stderr' => self::STARTED],
                    ['sleep_ms' => 3500],
                    ['stderr' => self::COMPLETED],
                    ['stdout' => TestableProcessManager::PASSED_DOCUMENT . "\n"],
                ],
            ],
        ]);
        $this->driver->enginePid();

        $this->driver->signalPhp(SIGTERM);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('completed', $report['status']);
        $this->assertSame(0, $report['exit_code']);
        $this->assertSame([SIGTERM], self::signalNumbers($this->driver->sends()), 'The forward was never tried');
        $this->assertSame([], $this->driver->engineSignals());
    }

    public function testSigtermToPhpAloneIsPassedToTheHostHandlerOnceAfterTheRestore(): void
    {
        $this->startHostHandlerRun();

        // A process manager that repeats its SIGTERM: the host handler still runs once.
        $this->driver->signalPhp(SIGTERM);
        usleep(100000);
        $this->driver->signalPhp(SIGTERM);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame([SIGTERM], self::signalNumbers($this->driver->engineSignals()));
        $this->assertSame([SIGTERM], self::signalNumbers($this->driver->sends()));
        $this->assertSame([[
            'signal' => SIGTERM,
            'args' => 2,
            'engine_alive' => false,
            'handler_restored' => true,
            'async' => false,
        ]], $report['host_calls'], 'The host SIGTERM handler was not called once, after the restore');
    }

    public function testGroupSigintIsPassedToTheHostSigintHandlerOnly(): void
    {
        $this->startHostHandlerRun();

        $this->driver->signalGroup(SIGINT);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame([SIGINT], self::signalNumbers($this->driver->engineSignals()));
        $this->assertSame([], $this->driver->sends());
        $this->assertSame([[
            'signal' => SIGINT,
            'args' => 2,
            'engine_alive' => false,
            'handler_restored' => true,
            'async' => false,
        ]], $report['host_calls'], 'The host SIGINT handler was not called once, after the restore');
    }

    public function testSigintThenSigtermEachReachTheirHostHandlerOnce(): void
    {
        $this->startHostHandlerRun();

        // The engine stays up about 450 ms after its SIGINT.
        $this->driver->signalGroup(SIGINT);
        usleep(100000);
        $this->driver->signalPhp(SIGTERM);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame([SIGINT], self::signalNumbers($this->driver->engineSignals()));
        $this->assertSame([], $this->driver->sends());
        $calls = is_array($report['host_calls']) ? $report['host_calls'] : [];
        $this->assertSame([SIGINT, SIGTERM], array_map(static fn (mixed $call): mixed => is_array($call) ? $call['signal'] : null, $calls));
    }

    public function testHostHandlerThatExitsEndsPhpAfterTheEngineStopped(): void
    {
        $pid = $this->startHostHandlerRun('exit');

        $this->driver->signalGroup(SIGINT);
        $process = $this->driver->wait();

        $this->assertSame(7, $process->getExitCode(), self::describe($process));
        $this->assertNull($this->driver->report(), 'run() returned or threw after the host handler exited');
        $this->assertSame([SIGINT], self::signalNumbers($this->driver->engineSignals()));
        $this->assertTrue(StopDriver::waitGone($pid), 'The engine still runs');
        $call = $this->hostCall();
        $this->assertSame(SIGINT, $call['signal']);
        $this->assertFalse($call['engine_alive'], 'The host handler ran while the engine was still running');
        $this->assertTrue($call['handler_restored']);
    }

    public function testTheResultIsPrintedBeforeAHostHandlerThatExits(): void
    {
        $this->startHostHandlerRun('exit', ['print' => true]);

        $this->driver->signalGroup(SIGINT);
        $process = $this->driver->wait();

        $this->assertSame(7, $process->getExitCode(), self::describe($process));
        $this->assertStringStartsWith(
            "\nStop driver: Failed\n  Why            the test was stopped before its end\n",
            $process->getOutput()
        );
        $this->assertSame(1, substr_count($process->getOutput(), 'Stop driver'));
    }

    public function testTheResultOfARunThatEndedByItselfIsPrintedAsItIs(): void
    {
        // The signal comes too late to stop anything: run() still throws, and the text says Passed.
        $this->driver->start(['print' => true, 'fake' => [
            'steps' => [
                ['stderr' => self::STARTED],
                ['sleep_ms' => 1000],
                ['stderr' => self::COMPLETED],
                ['stdout' => TestableProcessManager::PASSED_DOCUMENT . "\n"],
            ],
        ]]);
        $this->driver->enginePid();

        $this->driver->signalPhp(SIGTERM);
        $process = $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('completed', $report['status']);
        $this->assertSame([], $this->driver->sends());
        $this->assertStringStartsWith("\nStop driver: Passed\n  Requests ", $process->getOutput());
    }

    public function testHostHandlerThatThrowsReplacesRunStoppedException(): void
    {
        $this->startHostHandlerRun('throw');

        $this->driver->signalPhp(SIGTERM);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('error', $report['outcome'], (string) json_encode($report));
        $this->assertSame('HostHandlerException', $report['class']);
        $this->assertSame(RunStoppedException::class, $report['previous_class']);
        $this->assertSame('stopped', $report['previous_status']);
        $this->assertSame([SIGTERM], self::signalNumbers($this->driver->engineSignals()));
        $call = $this->hostCall();
        $this->assertSame(SIGTERM, $call['signal']);
        $this->assertFalse($call['engine_alive'], 'The host handler ran while the engine was still running');
    }

    public function testHandlersAndAsyncSignalsAreRestoredAfterRun(): void
    {
        $calls = 0;
        $handler = static function () use (&$calls): void {
            $calls++;
        };
        $previousAsync = pcntl_async_signals(false);
        $previousInt = pcntl_signal_get_handler(SIGINT);
        $previousTerm = pcntl_signal_get_handler(SIGTERM);
        pcntl_signal(SIGINT, $handler);

        try {
            $processManager = new TestableProcessManager();
            $this->assertTrue($processManager->execute([])->passed());

            $this->assertSame($handler, pcntl_signal_get_handler(SIGINT));
            $this->assertSame($previousTerm, pcntl_signal_get_handler(SIGTERM));
            $this->assertFalse(pcntl_async_signals());
            $this->assertSame(0, $calls, 'The host handler was called without a signal');
        } finally {
            pcntl_signal(SIGINT, $previousInt);
            pcntl_async_signals($previousAsync);
        }
    }

    public function testHandlersAreInstalledBeforeStartAndRestoredWhenStartFails(): void
    {
        $handler = static function (): void {
        };
        $previousAsync = pcntl_async_signals(false);
        $previousInt = pcntl_signal_get_handler(SIGINT);
        pcntl_signal(SIGINT, $handler);
        $atStart = [];
        $processManager = new class (static function () use (&$atStart): void {
            $atStart = [pcntl_signal_get_handler(SIGINT), pcntl_async_signals()];
        }) extends TestableProcessManager {

            public function __construct(private readonly \Closure $onStart)
            {
                parent::__construct();
            }

            protected function newProcess(array $command): Process
            {
                return new class ($command, $this->onStart) extends Process {
                    /** @param list<string> $command */
                    public function __construct(array $command, private readonly \Closure $onStart)
                    {
                        parent::__construct($command);
                    }

                    /** @param array<string, string|\Stringable|false> $env */
                    public function start(?callable $callback = null, array $env = []): void
                    {
                        ($this->onStart)();

                        throw new \Symfony\Component\Process\Exception\RuntimeException('no fork for you');
                    }
                };
            }
        };

        try {
            try {
                $processManager->execute([]);
                $this->fail('execute() returned although the engine could not start');
            } catch (ConfigException $e) {
                $this->assertStringContainsString('no fork for you', $e->getMessage());
            }

            $this->assertCount(2, $atStart, 'start() was not called');
            $this->assertIsCallable($atStart[0], 'No handler was installed before start()');
            $this->assertNotSame($handler, $atStart[0], 'No handler was installed before start()');
            $this->assertTrue($atStart[1]);
            $this->assertSame($handler, pcntl_signal_get_handler(SIGINT));
            $this->assertFalse(pcntl_async_signals());
        } finally {
            pcntl_signal(SIGINT, $previousInt);
            pcntl_async_signals($previousAsync);
        }
    }

    // --- without pcntl ---

    public function testPcntlFunctionsCanBeDisabled(): void
    {
        $process = new Process([PHP_BINARY, ...self::noPcntl(), '-r', 'echo json_encode([function_exists("pcntl_signal"), function_exists("pcntl_async_signals"), PHP_VERSION]);']);
        $process->mustRun();

        $answer = json_decode($process->getOutput(), true);
        $this->assertIsArray($answer);
        $this->assertSame([false, false], array_slice($answer, 0, 2), 'pcntl stays enabled on PHP ' . PHP_VERSION);
    }

    public function testWithoutPcntlGroupSigintEndsPhpAndTheEngineStopsItself(): void
    {
        $enginePid = $this->startRunningEngine(phpOptions: self::noPcntl());

        $this->driver->signalGroup(SIGINT);
        $driver = $this->driver->wait();

        $this->assertNull($this->driver->report(), 'run() returned without pcntl');
        $this->assertTrue($driver->hasBeenSignaled());
        $this->assertSame(SIGINT, $driver->getTermSignal());
        $this->assertSame([SIGINT], self::signalNumbers($this->driver->engineSignals()));
        $this->assertTrue(StopDriver::waitGone($enginePid), 'The engine still runs');
    }

    public function testWithoutPcntlSigtermToPhpAloneLeavesTheEngineRunning(): void
    {
        $enginePid = $this->startRunningEngine(phpOptions: self::noPcntl());

        $this->driver->signalPhp(SIGTERM);
        $driver = $this->driver->wait();

        $this->assertNull($this->driver->report(), 'run() returned without pcntl');
        $this->assertTrue($driver->hasBeenSignaled());
        $this->assertSame(SIGTERM, $driver->getTermSignal());
        // The documented orphan: nothing tells the engine to stop.
        usleep(500000);
        $this->assertTrue(StopDriver::isAlive($enginePid), 'The engine is gone');
        $this->assertSame([], $this->driver->engineSignals());
        posix_kill($enginePid, SIGKILL);
        $this->assertTrue(StopDriver::waitGone($enginePid));
    }

    /**
     * Starts an engine that runs until a signal, then answers it with $onSignal.
     *
     * @param list<array<string, string|int>> $onSignal
     * @param list<string> $phpOptions
     */
    private function startRunningEngine(array $onSignal = self::STOPS_ON_SIGNAL, array $phpOptions = []): int
    {
        $started = $this->driver->file('started');
        $this->driver->start(['fake' => [
            'steps' => [['stderr' => self::STARTED], ['touch' => $started], ['wait_signal_ms' => 30000]],
            'on_signal' => $onSignal,
        ]], $phpOptions);
        $pid = $this->driver->enginePid();
        $this->driver->waitForFile($started, 10, mark: true);

        return $pid;
    }

    /**
     * A running engine under a driver that installed its own SIGINT and SIGTERM handlers; the
     * forward gate is 0.5 s. Returns the engine's pid.
     *
     * @param array<string, mixed> $config
     */
    private function startHostHandlerRun(?string $action = null, array $config = []): int
    {
        $started = $this->driver->file('started');
        $this->driver->start($config + [
            'host_handlers' => true,
            'host_action' => $action,
            'host_call_file' => $this->driver->file('host-call'),
            'gate' => 0.5,
            'margin' => 15.0,
            'fake' => [
                'steps' => [['stderr' => self::STARTED], ['touch' => $started], ['wait_signal_ms' => 30000]],
                'on_signal' => self::STOPS_ON_SIGNAL,
            ],
        ]);
        $pid = $this->driver->enginePid();
        $this->driver->waitForFile($started, 10, mark: true);

        return $pid;
    }

    /**
     * The host handler's call, as it wrote it before it exited or threw.
     *
     * @return array<string, mixed>
     */
    private function hostCall(): array
    {
        $file = $this->driver->file('host-call');
        $this->assertFileExists($file, 'The host handler was not called');
        $call = json_decode((string) file_get_contents($file), true);
        $this->assertIsArray($call);

        /** @var array<string, mixed> $call */
        return $call;
    }

    /**
     * A threshold abort whose wind-down outlasts the 3 s margin; the engine ends 500 ms after its
     * first signal, with exit 1 and the aborted document. Returns 1.5 s after the aborting.
     */
    private function startThresholdWindDown(): void
    {
        $aborting = $this->driver->file('aborting');
        $this->driver->start([
            'gate' => 2.0,
            'margin' => 3.0,
            'exit' => 1,
            'fake' => [
                'steps' => [
                    ['stderr' => self::STARTED . self::ABORTING_THRESHOLD],
                    ['touch' => $aborting],
                    ['wait_signal_ms' => 8000],
                    ['stderr' => self::COMPLETED],
                    ['stdout' => self::ABORTED_DOCUMENT],
                ],
                'on_signal' => [['sleep_ms' => 500], ['stderr' => self::COMPLETED], ['stdout' => self::ABORTED_DOCUMENT]],
                'signal_exit' => 1,
            ],
        ]);
        $this->driver->waitForFile($aborting, 10, mark: true);
        usleep(1500000);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        $report = $this->driver->report();
        $this->assertNotNull($report, 'PHP died on the signal');

        return $report;
    }

    /**
     * @param list<array{int, float}> $signals
     *
     * @return list<int>
     */
    private static function signalNumbers(array $signals): array
    {
        return array_map(static fn (array $signal): int => $signal[0], $signals);
    }

    /**
     * @return list<string>
     */
    private static function noPcntl(): array
    {
        return ['-d', 'disable_functions=pcntl_signal,pcntl_async_signals'];
    }

    private static function describe(Process $process): string
    {
        $signal = $process->hasBeenSignaled() ? ' by signal ' . $process->getTermSignal() : '';

        return sprintf('exit code %s%s; stderr: %s', var_export($process->getExitCode(), true), $signal, $process->getErrorOutput());
    }
}
