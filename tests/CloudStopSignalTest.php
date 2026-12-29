<?php

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\StopDriver;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudEngine;
use VoltTest\ProcessManager;

/**
 * How dispatch() and wait() stop the engine when PHP gets SIGINT or SIGTERM. Each test runs a
 * driver script in its own process group with the fake engine, which records every signal.
 */
#[Group('posix-signals')]
class CloudStopSignalTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/Units/files/cloud/';

    private const RUN_ID = '7f3c2a9e-4b1d-4e8a-9c2f-1a2b3c4d5e6f';

    private const ABORTING = '{"event":"aborting","reason":"signal","grace_ms":35000}' . "\n";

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

    public function testSigtermDuringDispatchIsForwardedOnce(): void
    {
        // The engine stays up 600 ms after its signal, so a second SIGTERM would be recorded.
        $this->start('dispatch', [['sleep_ms' => 600], ['stdout' => self::fixture('error-stopped.json')]]);
        $this->driver->signalPhp(SIGTERM);

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame(130, $report['exit_code']);
        $this->assertSame(self::RUN_ID, $report['run_id']);
        $this->assertOneSigterm();
    }

    public function testSigtermDuringWaitIsForwardedOnce(): void
    {
        $this->start('wait', [
            ['stderr' => self::ABORTING],
            ['sleep_ms' => 600],
            ['stdout' => self::fixture('document-stopped-by-signal.json')],
        ]);
        $this->driver->signalPhp(SIGTERM);

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame(130, $report['exit_code']);
        $this->assertSame('stopped', $report['status']);
        $this->assertSame('run-1', $report['run_id']);
        $this->assertOneSigterm();
    }

    public function testGroupSigintDuringWaitIsNotRepeated(): void
    {
        // A terminal's Ctrl-C reaches the engine, which says so: nothing is forwarded.
        $this->start('wait', [
            ['stderr' => self::ABORTING],
            ['sleep_ms' => 1000],
            ['stdout' => self::fixture('document-stopped-by-signal.json')],
        ]);
        $this->driver->signalGroup(SIGINT);

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame([], $this->driver->sends());
        $this->assertSame([SIGINT], array_column($this->driver->engineSignals(), 0));
    }

    public function testReceiptAfterASignalNamesTheRunThatIsStillGoing(): void
    {
        // The signal came after the engine had decided to write its receipt: it exits 0.
        $this->start('dispatch', [['stdout' => self::fixture('receipt.json')]], ['signal_exit' => 0]);
        $this->driver->signalPhp(SIGTERM);

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame(self::RUN_ID, $report['run_id']);
        $this->assertSame(0, $report['exit_code']);
        $this->assertIsString($report['message']);
        $this->assertStringContainsString(self::RUN_ID . ' had started by then. It was not stopped and is still going', $report['message']);
    }

    public function testDocumentOfARunThatHadEndedIsCarriedByTheException(): void
    {
        $this->start('wait', [['stdout' => self::fixture('document-completed-passed.json')]], ['signal_exit' => 0]);
        $this->driver->signalPhp(SIGTERM);

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('completed', $report['status']);
        $this->assertSame(0, $report['exit_code']);
        $this->assertSame('run-1', $report['run_id']);
    }

    public function testDispatchKillsAnEngineThatDoesNotEndAndSaysARunMayHaveStarted(): void
    {
        // The other call's rule kills only after 60 s, which would time this test out.
        $this->start('dispatch', [['sleep_ms' => 30000]], [], killAfter: 1.0);
        $pid = $this->driver->enginePid();
        $this->driver->signalPhp(SIGTERM);

        $report = $this->report(20);
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertIsString($report['message']);
        $this->assertStringContainsString('was killed', $report['message']);
        $this->assertStringContainsString('A run may have been started: check the dashboard', $report['message']);
        $this->assertNull($report['run_id']);
        $this->assertSame([SIGTERM, SIGKILL], array_column($this->driver->sends(), 0));
        $this->assertTrue(StopDriver::waitGone($pid, 2), 'The engine still runs');
    }

    public function testWaitKillsAnEngineThatDoesNotEndAndSaysTheRunMayStillBeGoing(): void
    {
        $this->start('wait', [['stderr' => self::ABORTING], ['sleep_ms' => 30000]], [], killAfter: 1.0);
        $this->driver->signalPhp(SIGTERM);

        $report = $this->report(20);
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertIsString($report['message']);
        $this->assertStringContainsString('was killed', $report['message']);
        $this->assertStringContainsString('Cloud run run-1 may still be going', $report['message']);
        $this->assertSame('run-1', $report['run_id']);
        $this->assertSame([SIGTERM, SIGKILL], array_column($this->driver->sends(), 0));
    }

    public function testHostHandlerIsCalledOnceAfterTheEngineEnded(): void
    {
        $this->start('dispatch', [['stdout' => self::fixture('error-stopped.json')]], [], ['host_handlers' => true]);
        $this->driver->signalPhp(SIGTERM);

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame([[
            'signal' => SIGTERM,
            'args' => 2,
            'engine_alive' => false,
            'handler_restored' => true,
            'async' => false,
        ]], $report['host_calls']);
    }

    public function testTheResultIsPrintedBeforeAHostHandlerThatExits(): void
    {
        $this->start('wait', [
            ['stderr' => self::ABORTING],
            ['stdout' => self::fixture('document-stopped-by-signal.json')],
        ], [], ['host_handlers' => true, 'host_action' => 'exit', 'host_call_file' => $this->driver->file('host-call')]);
        $this->driver->signalGroup(SIGINT);

        $driver = $this->driver->wait();
        $this->assertSame(7, $driver->getExitCode(), $driver->getErrorOutput());
        $this->assertNull($this->driver->report(), 'wait() returned or threw after the host handler exited');
        $this->assertStringStartsWith("\nCloud run: Failed\n  Why            the test was stopped before its end\n", $driver->getOutput());
        $this->assertStringEndsWith("\n  Details        https://volt-test.com/runs/run-1\n\n", $driver->getOutput());
        $this->assertSame(1, substr_count($driver->getOutput(), 'Cloud run'));
    }

    public function testExceptionFromACallersHandlerStillLetsTheEngineEnd(): void
    {
        // As a job timeout does: the handler of another signal throws in the middle of dispatch().
        $signals = $this->driver->file('own-signals');
        $ended = $this->driver->file('ended');
        $manager = new TestableProcessManager();
        $manager->setMockEngineVersion(0, '{"protocol_version":3,"supported_schema_versions":["2.0"]}');
        $manager->setMockSteps([['wait_signal_ms' => 20000]]);
        $manager->setMockScript(['signal_file' => $signals, 'on_signal' => [['sleep_ms' => 500], ['touch' => $ended]]]);
        $engine = new CloudEngine(static fn (): ProcessManager => $manager);
        $previous = pcntl_signal_get_handler(SIGALRM);
        pcntl_signal(SIGALRM, static fn () => throw new \LogicException('job timeout'));
        pcntl_alarm(1);

        $thrown = null;

        try {
            $engine->dispatch('{}', []);
        } catch (\Throwable $e) {
            $thrown = $e;
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previous);
        }
        $this->assertSame('job timeout', $thrown?->getMessage());
        $this->assertFileExists($ended, 'The engine was killed before it could stop the run');
        $this->assertStringStartsWith(SIGTERM . ' ', (string) file_get_contents($signals));
        $this->assertFalse($manager->lastProcess()?->isRunning());
    }

    /**
     * exit() and a fatal error skip finally blocks. After exit() the Process destructor would kill
     * the engine at once; after a fatal error nothing would stop it. The app has a shutdown function
     * of its own, which throws after a fatal error and so skips every one registered after it.
     */
    #[DataProvider('shutdowns')]
    public function testShutdownStillLetsTheEngineEnd(string $call, string $how, int $exitCode): void
    {
        $ended = $this->driver->file('ended');
        $this->start($call, [['sleep_ms' => 500], ['touch' => $ended]], [], [$how => SIGUSR1, 'through_volttest' => true]);
        $pid = $this->driver->enginePid();
        $this->driver->signalPhp(SIGUSR1);

        $driver = $this->driver->wait(20);
        $this->assertSame($exitCode, $driver->getExitCode(), $driver->getErrorOutput());
        $this->assertFileExists($ended, 'The engine was killed or left running');
        $this->assertSame([SIGTERM], array_column($this->driver->engineSignals(), 0));
        $this->assertTrue(StopDriver::waitGone($pid, 2), 'The engine outlived PHP');
    }

    #[DataProvider('calls')]
    public function testExitKillsAnEngineThatDoesNotEndAfterTheCallsOwnBound(string $call): void
    {
        // The other call's rule kills only after 60 s, which would time this test out.
        $this->start($call, [['sleep_ms' => 30000]], [], ['exit_on' => SIGUSR1], killAfter: 1.0);
        $pid = $this->driver->enginePid();
        $this->driver->signalPhp(SIGUSR1);

        $this->assertSame(7, $this->driver->wait(20)->getExitCode());
        $this->assertGreaterThanOrEqual(0.9, microtime(true) - $this->driver->signalledAt(), 'Killed before its bound');
        $this->assertSame([SIGTERM], array_column($this->driver->engineSignals(), 0));
        $this->assertTrue(StopDriver::waitGone($pid, 2), 'The engine still runs');
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function shutdowns(): array
    {
        $cases = [];
        foreach (['dispatch', 'wait'] as $call) {
            $cases[$call . ', exit'] = [$call, 'exit_on', 7];
            $cases[$call . ', fatal error'] = [$call, 'fatal_on', 255];
        }

        return $cases;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function calls(): array
    {
        return ['dispatch' => ['dispatch'], 'wait' => ['wait']];
    }

    /**
     * Starts the call and waits until the fake engine runs.
     *
     * @param list<array<string, string|int>> $onSignal
     * @param array<string, mixed> $fake
     * @param array<string, mixed> $config
     */
    private function start(string $call, array $onSignal, array $fake = [], array $config = [], float $killAfter = 20.0): void
    {
        $this->driver->start($config + [
            'cloud' => $call,
            'forward_after' => 0.3,
            'kill_after' => $killAfter,
            'fake' => $fake + ['steps' => [['wait_signal_ms' => 30000]], 'on_signal' => $onSignal],
        ]);
        $this->driver->enginePid();
    }

    private function assertOneSigterm(): void
    {
        $this->assertSame([SIGTERM], array_column($this->driver->sends(), 0));
        $signals = $this->driver->engineSignals();
        $this->assertSame([SIGTERM], array_column($signals, 0));
        $this->assertGreaterThanOrEqual(0.29, $signals[0][1] - $this->driver->signalledAt(), 'Forwarded before the gate');
    }

    /**
     * @return array<string, mixed>
     */
    private function report(float $timeout = 40): array
    {
        $process = $this->driver->wait($timeout);
        $report = $this->driver->report();
        $this->assertNotNull($report, 'PHP died on the signal: ' . $process->getErrorOutput());

        return $report;
    }

    private static function fixture(string $file): string
    {
        return (string) file_get_contents(self::FIXTURES . $file);
    }
}
