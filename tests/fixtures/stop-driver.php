<?php

// Runs one test in its own process group, so a stop test can signal it like a terminal does.
// Usage: php stop-driver.php <autoload.php> <base64 JSON config>
// Config:
//   ready_file:        written once the process group is set
//   report_file:       gets a JSON report when run() returned or threw
//   engine:            "fake" (tests/fixtures/fake-engine.php) or "real"
//   fake:              keys added to the fake engine's script (steps, on_signal, signal_file, ...)
//   exit:              the fake engine's exit code when no signal stops it
//   gate, margin:      the stop timings, in seconds (default: the SDK's)
//   binary:            the real engine
//   definition:        the definition passed to the real engine
//   pid_file:          gets the real engine's pid once it started
//   stop_file:         gets the real engine's exit code and stdout when Process::stop() stopped it
//   progress_mark:     gets the unix time of the first progress window
//   progress_sleep_ms: how long the first onProgress call sleeps
//   die:               what that call then does: "big" (one allocation over the memory limit),
//                      "small" (many, kept in a global), "timeout" (max_execution_time), "exit"
//                      (code 7), "throw" (HostHandlerException) or "fork" (the child ends with 3)
//   send_after_exit:   each send waits until the engine exited by itself
//   host_handlers:     installs SIGINT and SIGTERM handlers before run(), with async signals
//                      off, as a queue worker would; each call is reported in host_calls
//   host_action:       "exit" or "throw": the host handler then calls exit(7) or throws
//                      HostHandlerException; it first writes its call to host_call_file
//   host_call_file:    gets the host handler's call as JSON, since exit() skips the report
//   print:             makes the run through VoltTest::run(), so it prints its result
//   cloud:             "dispatch" or "wait": calls that instead of run(), on the fake engine, with
//   kill_after:        and forward_after: that call's stop rule, in seconds; the other call's rule
//                      kills after 60 s, so a mix-up shows. "wait" prints its result
//   through_volttest:  makes that call through VoltTest::cloud() and its own stop rules instead,
//                      in an app whose shutdown function throws after a fatal error; for "wait",
//                      dispatch() first reads receipt.json from an engine without fake
//   exit_on:           a signal number whose handler calls exit(7), as a job timeout does
//   fatal_on:          a signal number whose handler runs out of memory: a fatal error
// Each signal the SDK sends is reported as [signal, unix time].

use Symfony\Component\Process\Process;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudClient;
use VoltTest\Cloud\CloudEngine;
use VoltTest\Cloud\CloudReceipt;
use VoltTest\Cloud\CloudRun;
use VoltTest\Cloud\StopRule;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\ProcessManager;
use VoltTest\Result\Progress;
use VoltTest\Result\Result;
use VoltTest\VoltTest;

final class HostHandlerException extends \RuntimeException
{
}

$argv = is_array($_SERVER['argv'] ?? null) ? array_map(static fn (mixed $a): string => is_string($a) ? $a : '', $_SERVER['argv']) : [];
[, $autoload, $encoded] = $argv + ['', '', ''];
require $autoload;

$config = json_decode((string) base64_decode($encoded, true), true);
if (! is_array($config)) {
    fwrite(STDERR, "stop-driver: bad config\n");
    exit(99);
}
$text = static fn (mixed $value): string => is_string($value) ? $value : '';

if (function_exists('posix_setpgid')) {
    posix_setpgid(0, 0);
}
file_put_contents($text($config['ready_file'] ?? ''), (string) getmypid());

/** @var list<array{int, float}> $sends */
$sends = [];
$log = static function (int $signal) use (&$sends): void {
    $sends[] = [$signal, microtime(true)];
};
$afterExit = ($config['send_after_exit'] ?? false) === true;

if (($config['engine'] ?? null) === 'real') {
    $pidFile = $text($config['pid_file'] ?? '');
    $stopFile = $text($config['stop_file'] ?? '');
    $manager = new class ($text($config['binary'] ?? ''), $log, $pidFile, $stopFile) extends ProcessManager {
        public function __construct(private readonly string $binary, private readonly \Closure $log, private readonly string $pidFile, private readonly string $stopFile)
        {
            parent::__construct($binary);
        }

        protected function createProcess(array $arguments): Process
        {
            if (in_array('--version', $arguments, true)) {
                return parent::createProcess($arguments);
            }

            return new class ($this->pidFile, $this->stopFile, [$this->binary, ...$arguments]) extends Process {
                /** @param list<string> $command */
                public function __construct(private readonly string $pidFile, private readonly string $stopFile, array $command)
                {
                    parent::__construct($command);
                }

                public function stop(float $timeout = 10, ?int $signal = null): ?int
                {
                    $running = $this->isRunning();
                    $exitCode = parent::stop($timeout, $signal);
                    if ($running && $this->stopFile !== '') {
                        file_put_contents($this->stopFile, $exitCode . "\n" . $this->getOutput());
                    }

                    return $exitCode;
                }

                /** @param array<string, string|\Stringable|false> $env */
                public function start(?callable $callback = null, array $env = []): void
                {
                    parent::start($callback, $env);
                    file_put_contents($this->pidFile, (string) $this->getPid());
                }
            };
        }

        protected function signalEngine(Process $process, int $signal): void
        {
            ($this->log)($signal);
            parent::signalEngine($process, $signal);
        }
    };
    $definition = is_array($config['definition'] ?? null) ? $config['definition'] : [];
} else {
    $manager = new class ($log, $afterExit) extends TestableProcessManager {
        public function __construct(private readonly \Closure $log, private readonly bool $afterExit)
        {
            parent::__construct();
        }

        protected function signalEngine(Process $process, int $signal): void
        {
            ($this->log)($signal);
            if ($this->afterExit) {
                $deadline = microtime(true) + 20;
                while ($process->isRunning() && microtime(true) < $deadline) {
                    usleep(10000);
                }
            }
            parent::signalEngine($process, $signal);
        }
    };
    $fake = is_array($config['fake'] ?? null) ? $config['fake'] : [];
    /** @var list<array<string, string|int>> $steps */
    $steps = is_array($fake['steps'] ?? null) ? $fake['steps'] : [];
    unset($fake['steps']);
    $manager->setMockSteps($steps);
    /** @var array<string, mixed> $fake */
    $manager->setMockScript($fake);
    $manager->setMockExitCode(is_int($config['exit'] ?? null) ? $config['exit'] : 0);
    $gate = $config['gate'] ?? null;
    $margin = $config['margin'] ?? null;
    if ((is_float($gate) || is_int($gate)) && (is_float($margin) || is_int($margin))) {
        $manager->setStopTimings((float) $gate, (float) $margin);
    }
    $definition = [];
}

$die = static function (string $how): void {
    if ($how === 'big') {
        ini_set('memory_limit', (string) (memory_get_usage() + 4 * 1024 * 1024));
        echo strlen(str_repeat('x', 64 * 1024 * 1024));
    }
    if ($how === 'small') {
        ini_set('memory_limit', (string) (memory_get_usage(true) + 8 * 1024 * 1024));
        // PHP frees local variables before its shutdown functions run, but not globals.
        $GLOBALS['kept'] = [];
        for ($i = 0; ; $i++) {
            $GLOBALS['kept'][intdiv($i, 1000)][] = str_repeat('x', $i * 37 % 3000);
        }
    }
    if ($how === 'timeout') {
        set_time_limit(1);
        for ($i = 0; ; $i++) {
        }
    }
    if ($how === 'exit') {
        exit(7);
    }
    if ($how === 'throw') {
        throw new HostHandlerException('onProgress');
    }
    if ($how === 'fork' && pcntl_fork() === 0) {
        exit(3);
    }
};

$progressMark = $text($config['progress_mark'] ?? '');
$progressSleep = is_int($config['progress_sleep_ms'] ?? null) ? $config['progress_sleep_ms'] : 0;
$windows = 0;
$onProgress = static function (Progress $progress) use ($progressMark, $progressSleep, &$windows, $die, $config, $text): void {
    if ($windows++ > 0) {
        return;
    }
    if ($progressMark !== '') {
        file_put_contents($progressMark, sprintf('%.6F', microtime(true)));
    }
    // usleep() ends early when a handled signal arrives.
    $deadline = microtime(true) + $progressSleep / 1000;
    while (($left = $deadline - microtime(true)) > 0) {
        usleep((int) min(10000, $left * 1_000_000));
    }
    $die($text($config['die'] ?? ''));
};

/** @var list<array<string, mixed>> $hostCalls */
$hostCalls = [];
if (($config['host_handlers'] ?? false) === true) {
    $enginePidFile = $text($config['pid_file'] ?? '');
    $hostHandler = static function (int $signal, mixed $info) use (&$hostCalls, &$hostHandler, $enginePidFile, $config, $text): void {
        $enginePid = (int) @file_get_contents($enginePidFile);
        $hostCalls[] = [
            'signal' => $signal,
            'args' => func_num_args(),
            'engine_alive' => $enginePid > 0 && posix_kill($enginePid, 0),
            'handler_restored' => pcntl_signal_get_handler($signal) === $hostHandler,
            'async' => pcntl_async_signals(),
        ];
        $action = $config['host_action'] ?? null;
        if ($action === 'exit' || $action === 'throw') {
            file_put_contents($text($config['host_call_file'] ?? ''), json_encode(end($hostCalls)));
        }
        if ($action === 'exit') {
            exit(7);
        }
        if ($action === 'throw') {
            throw new HostHandlerException('host handler');
        }
    };
    pcntl_signal(SIGINT, $hostHandler);
    pcntl_signal(SIGTERM, $hostHandler);
    pcntl_async_signals(false);
}

if (is_int($config['exit_on'] ?? null)) {
    pcntl_signal($config['exit_on'], static function (): void {
        exit(7);
    });
}
if (is_int($config['fatal_on'] ?? null)) {
    pcntl_signal($config['fatal_on'], static function (): void {
        ini_set('memory_limit', (string) (memory_get_usage() + 4 * 1024 * 1024));
        echo strlen(str_repeat('x', 64 * 1024 * 1024));
    });
}

$report = ['outcome' => null, 'class' => null, 'message' => null, 'exit_code' => null, 'status' => null];

try {
    $cloud = $config['cloud'] ?? null;
    if ($cloud !== null && $manager instanceof TestableProcessManager) {
        $manager->setMockEngineVersion(0, '{"engine_version":"test","protocol_version":3,"supported_schema_versions":["1","2.0"]}');
        $seconds = static fn (mixed $value): float => is_int($value) || is_float($value) ? (float) $value : 0.0;
        $rule = new StopRule($seconds($config['kill_after'] ?? null), $seconds($config['forward_after'] ?? null));
        $other = new StopRule(60.0);
        $env = ['VOLTTEST_API_KEY' => 'vt_driver'];
        if (($config['through_volttest'] ?? false) === true) {
            $test = VoltTest::create('Stop driver');
            register_shutdown_function(static function (): void {
                if ((error_get_last()['type'] ?? 0) === E_ERROR) {
                    throw new \RuntimeException('app shutdown');
                }
            });
            $test->scenario('S')->step('a')->get('http://127.0.0.1:9/');
            // The engine run() and cloud() start is the fake one.
            (fn () => $this->processManager = $manager)->call($test);
            if ($cloud === 'wait') {
                $manager->setMockSteps([['stdout' => (string) file_get_contents(__DIR__ . '/../Units/files/cloud/receipt.json')]]);
                $manager->setMockScript([]);
                $run = $test->cloud('vt_driver')->dispatch();
                $manager->setMockSteps($steps);
                $manager->setMockScript($fake);
                $run->wait();
            } else {
                $run = $test->cloud('vt_driver')->dispatch();
                $report['run_id'] = $run->id;
            }
        } elseif ($cloud === 'dispatch') {
            $run = (new CloudClient(new CloudEngine(static fn (): ProcessManager => $manager, $rule, $other), '{}', $env))->dispatch();
            $report['run_id'] = $run->id;
        } else {
            $engine = new CloudEngine(static fn (): ProcessManager => $manager, $other, $rule);
            $run = (new CloudRun($engine, new CloudReceipt('run-1', 'test-1', 'https://volt-test.com/runs/run-1'), '{}', $env))->wait();
        }
        $result = $cloud === 'wait' ? $run->result() : null;
    } elseif (($config['print'] ?? false) === true) {
        $test = VoltTest::create('Stop driver');
        $test->scenario('S')->step('a')->get('http://127.0.0.1:9/');
        (fn () => $this->processManager = $manager)->call($test);
        $result = $test->run($onProgress);
    } else {
        $result = $manager->execute($definition, $onProgress);
    }
    $report['outcome'] = 'result';
    $report['status'] = $result?->status;
} catch (RunStoppedException|EngineException $e) {
    $report['outcome'] = $e instanceof RunStoppedException ? 'stopped' : 'engine';
    $report['class'] = $e::class;
    $report['message'] = $e->getMessage();
    $report['exit_code'] = $e->exitCode();
    $report['run_id'] = $e instanceof RunStoppedException ? $e->runId() : null;
    $result = $e->result();
    $report['status'] = $result instanceof Result ? $result->status : null;
} catch (\Throwable $e) {
    $report['outcome'] = 'error';
    $report['class'] = $e::class;
    $report['message'] = $e->getMessage();
    $previous = $e->getPrevious();
    $report['previous_class'] = $previous === null ? null : $previous::class;
    $previousResult = $previous instanceof RunStoppedException ? $previous->result() : null;
    $report['previous_status'] = $previousResult instanceof Result ? $previousResult->status : null;
}
$report['returned_at'] = microtime(true);
$report['sends'] = $sends;
$report['windows'] = $windows;
$report['host_calls'] = $hostCalls;

file_put_contents($text($config['report_file'] ?? ''), json_encode($report));
