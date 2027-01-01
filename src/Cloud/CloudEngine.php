<?php

namespace VoltTest\Cloud;

use VoltTest\Exceptions\VoltTestException;
use VoltTest\ProcessManager;
use VoltTest\ProgressStream;
use VoltTest\Result\LiveLine;
use VoltTest\Result\Result;
use VoltTest\Result\ResultPrinter;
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

    // Bytes of the key. A shorter piece says nothing, and could be normal text.
    private const SHORTEST_KEY_PIECE = 6;

    // Microseconds between reads. Short at first, because Symfony writes the definition to stdin
    // only while we poll; the engine then writes nothing for seconds.
    private const IDLE_SLEEP = 20000;

    private const IDLE_SLEEP_AT_START = 1000;

    private const START_SECONDS = 1.0;

    /**
     * @param \Closure(): ProcessManager $manager called for every engine process, so the engine is
     *                                            looked up when the first one starts
     * @param array<string, list<string>> $classes the scenario names of each class, for Result::scenario()
     * @param string $name the test's name, for the printed result
     */
    public function __construct(
        private \Closure $manager,
        public StopRule $dispatchStop = new StopRule(StopRule::DISPATCH_KILL_AFTER),
        public StopRule $waitStop = new StopRule(StopRule::WAIT_KILL_AFTER),
        private array $classes = [],
        private string $name = 'Cloud run',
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
            static fn (#[\SensitiveParameter] EngineExit $exit): CloudReceipt => (new CloudOutput(CloudMode::Dispatch, $exit))->receipt()
        );
    }

    /**
     * Waits for the run to end, reads its result and, with $printResult, shows that it waits and prints
     * the result.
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
        bool $printResult,
    ): Result {
        // Not $this->classes in the closure: a trace that holds a bound $this shows the whole test.
        $classes = $this->classes;
        $name = $this->name;
        $link = $run->dashboardUrl;
        $onResult = $printResult ? static fn (Result $result) => ResultPrinter::print($name, $result, $link) : null;

        return $this->call(
            ['--cloud', '--attach', $run->runId, '--output', 'json', '--progress', 'jsonl', '--cloud-timeout', $timeout],
            $definition,
            $env,
            $this->waitStop,
            // In here, so before call() gives the signal handlers back: one of the app's can end PHP.
            static fn (#[\SensitiveParameter] EngineExit $exit): Result => ProcessManager::handOver(
                static fn (): Result => (new CloudOutput(CloudMode::Wait, $exit, $run))->result($classes),
                $onResult
            ),
            $printResult ? LiveLine::open($name, cloud: true, link: $link) : null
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
            static fn (#[\SensitiveParameter] EngineExit $exit): string => (new CloudOutput(CloudMode::Status, $exit, $run))->status()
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
     * @param LiveLine|null $live cleared before $read is called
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
        ?LiveLine $live = null,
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
            $stream = new ProgressStream(live: $live);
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

                    $live?->tick($signalAt !== null);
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
                $live?->clear();
            }

            return $read(new EngineExit(
                $process->getExitCode() ?? -1,
                self::withoutKey($process->getOutput(), $env, asJson: true),
                self::withoutCutKey(self::withoutKey($stream->errorText(), $env), $env),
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

    /**
     * $text with the engine's own word in place of the API key. $asJson looks for the key as JSON
     * writes it, so the document stays valid.
     *
     * @param array<string, string> $env
     */
    private static function withoutKey(#[\SensitiveParameter] string $text, #[\SensitiveParameter] array $env, bool $asJson = false): string
    {
        $key = $env[self::API_KEY_ENV] ?? '';
        if ($asJson) {
            $key = substr((string) json_encode($key, JSON_UNESCAPED_SLASHES), 1, -1);
        }

        return $key === '' ? $text : str_replace($key, '[REDACTED]', $text);
    }

    /**
     * $text without the piece of the API key that is left where ProgressStream shortened it: before a
     * "...", which can be in an address, after the one that starts the text, or between the two.
     *
     * @param array<string, string> $env
     */
    private static function withoutCutKey(#[\SensitiveParameter] string $text, #[\SensitiveParameter] array $env): string
    {
        $key = $env[self::API_KEY_ENV] ?? '';
        for ($length = strlen($key) - 1; $length >= self::SHORTEST_KEY_PIECE; $length--) {
            $text = (string) preg_replace([
                '~' . preg_quote(substr($key, 0, $length), '~') . '(?=\.{3})~',
                '~\A\.{3}\K' . preg_quote(substr($key, -$length), '~') . '~',
            ], '[REDACTED]', $text);
        }
        if (preg_match('~\A\.{3}(.{' . self::SHORTEST_KEY_PIECE . ',})\.{3}$~m', $text, $line) === 1 && str_contains($key, $line[1])) {
            $text = '...[REDACTED]...' . substr($text, strlen($line[0]));
        }

        return $text;
    }
}
