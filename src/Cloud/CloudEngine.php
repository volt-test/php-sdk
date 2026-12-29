<?php

namespace VoltTest\Cloud;

use VoltTest\Exceptions\VoltTestException;
use VoltTest\ProcessManager;
use VoltTest\ProgressStream;
use VoltTest\Result\Result;
use VoltTest\ShutdownStop;

/**
 * Runs the engine's cloud modes. The engine makes every call to VoltTest Cloud; the SDK only
 * starts it, passes on a stop signal and reads what it writes.
 *
 * @internal
 */
final readonly class CloudEngine
{
    private const API_KEY_ENV = 'VOLTTEST_API_KEY';

    // Microseconds between reads. Short at first, because Symfony writes the definition to stdin
    // only while we poll; the engine then writes nothing for seconds.
    private const IDLE_SLEEP = 20000;

    private const IDLE_SLEEP_AT_START = 1000;

    private const START_SECONDS = 1.0;

    /**
     * @param \Closure(): ProcessManager $manager called for every engine process, so the engine is
     *                                            looked up when the first one starts
     * @param array<string, list<string>> $classes the scenario names of each class, for Result::scenario()
     */
    public function __construct(
        private \Closure $manager,
        public StopRule $dispatchStop = new StopRule(StopRule::DISPATCH_KILL_AFTER),
        public StopRule $waitStop = new StopRule(StopRule::WAIT_KILL_AFTER),
        private array $classes = [],
    ) {
    }

    /**
     * Submits the definition and starts a run.
     *
     * @param array<string, string> $env the API key and the ${env.NAME} values, by variable name
     *
     * @throws VoltTestException
     */
    public function dispatch(#[\SensitiveParameter] string $definition, #[\SensitiveParameter] array $env): CloudReceipt
    {
        return $this->call(
            ['--cloud', '--detach', '--progress', 'jsonl'],
            $definition,
            $env,
            $this->dispatchStop,
            static fn (EngineExit $exit): CloudReceipt => (new CloudOutput(CloudMode::Dispatch, $exit))->receipt()
        );
    }

    /**
     * Waits for the run to end and reads its result.
     *
     * @param array<string, string> $env the API key, and the ${env.NAME} values, which the engine
     *                                   keeps out of the text it writes
     *
     * @throws VoltTestException
     */
    public function wait(
        CloudReceipt $run,
        string $timeout,
        #[\SensitiveParameter]
        string $definition,
        #[\SensitiveParameter]
        array $env,
    ): Result {
        // Not $this->classes in the closure: a trace that holds a bound $this shows the whole test.
        $classes = $this->classes;

        return $this->call(
            ['--cloud', '--attach', $run->runId, '--output', 'json', '--progress', 'jsonl', '--cloud-timeout', $timeout],
            $definition,
            $env,
            $this->waitStop,
            static fn (EngineExit $exit): Result => (new CloudOutput(CloudMode::Wait, $exit, $run))->result($classes)
        );
    }

    /**
     * Reads the run's status once.
     *
     * @param array<string, string> $env the API key is the only entry passed on
     *
     * @throws VoltTestException
     */
    public function status(CloudReceipt $run, #[\SensitiveParameter] array $env): string
    {
        return $this->call(
            ['--cloud-status', $run->runId],
            null,
            array_intersect_key($env, [self::API_KEY_ENV => true]),
            null,
            static fn (EngineExit $exit): string => (new CloudOutput(CloudMode::Status, $exit, $run))->status()
        );
    }

    /**
     * Runs one engine process to its end and returns what $read makes of it. With a stop rule,
     * SIGINT and SIGTERM to PHP are handled until $read is done.
     *
     * @template T
     *
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @param \Closure(EngineExit): T $read
     *
     * @return T
     *
     * @throws VoltTestException
     */
    private function call(
        array $arguments,
        #[\SensitiveParameter]
        ?string $input,
        #[\SensitiveParameter]
        array $env,
        ?StopRule $stop,
        \Closure $read,
    ): mixed {
        $manager = ($this->manager)();
        $manager->checkCloudSupport();

        // Installed before the start, so a signal never finds PHP's default handler while the engine runs.
        $signalAt = null;
        $restoreSignals = $stop === null ? null : ProcessManager::catchStopSignals($signalAt);

        try {
            $process = $manager->startCloud($arguments, $input, $env);
            if ($stop !== null) {
                ShutdownStop::arm($process, $stop->killAfter);
            }
            $stream = new ProgressStream();
            $startedAt = ProcessManager::now();
            $forwardAt = null;
            $killedAfter = null;

            try {
                while ($process->isRunning()) {
                    $progress = $process->getIncrementalErrorOutput();
                    $process->clearErrorOutput();
                    $stream->write($progress);

                    $now = ProcessManager::now();
                    $signal = $stop === null || $signalAt === null
                        ? null
                        : $stop->next($signalAt, $forwardAt, $now, $stream->aborting());
                    if ($signal === StopRule::SIGKILL) {
                        if ($manager->send($process, $signal)) {
                            while ($process->isRunning()) {
                                usleep(1000);
                            }
                            // Null when the engine ended by itself just before the kill.
                            $killedAfter = ProcessManager::termSignal($process) === $signal ? $now - $signalAt : null;
                        }
                    } elseif ($signal !== null) {
                        $forwardAt = $now;
                        $manager->send($process, $signal);
                    }

                    if ($progress === '') {
                        usleep($now - $startedAt < self::START_SECONDS ? self::IDLE_SLEEP_AT_START : self::IDLE_SLEEP);
                    }
                }
                $stream->write($process->getIncrementalErrorOutput());
                $stream->finish();
            } finally {
                // Still running only when something threw, such as a signal handler of the caller's.
                // SIGTERM first, with time to stop a run whose start is in flight.
                if ($process->isRunning()) {
                    $process->stop($stop === null ? 0 : $stop->killAfter);
                }
                ShutdownStop::disarm($process);
            }

            return $read(new EngineExit(
                $process->getExitCode() ?? -1,
                $process->getOutput(),
                $stream->errorText(),
                ProcessManager::termSignal($process),
                $signalAt !== null,
                $killedAfter
            ));
        } finally {
            if ($restoreSignals !== null) {
                $restoreSignals();
            }
        }
    }
}
