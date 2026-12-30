<?php

namespace VoltTest;

use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Exception\LogicException as ProcessLogicException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\UnsupportedByEngineException;
use VoltTest\Result\Progress;
use VoltTest\Result\Result;

/**
 * Runs the engine for the SDK. Its methods can change in any version.
 *
 * @internal
 */
class ProcessManager
{
    private const SCHEMA_VERSION = '2.0';

    // The first 2.0 preview that starts every iteration as a new visitor. An older one takes the
    // same tests, but keeps cookies and extracted values between iterations.
    private const OLDEST_PREVIEW = 3;

    private const PREVIEW_ENV = 'VOLTTEST_SCHEMA_PREVIEW';

    // The engine's exit codes: the run did not pass, an error, a signal stopped it.
    private const EXIT_NOT_PASSED = 1;

    private const EXIT_ERROR = 2;

    private const EXIT_STOPPED = 130;

    // The first protocol_version with the cloud modes.
    private const CLOUD_PROTOCOL_VERSION = 3;

    private const RUN_ARGUMENTS = ['--output', 'json', '--progress', 'jsonl'];

    // Microseconds between reads when the engine wrote nothing. Shorter until the engine's first
    // line, because Symfony writes the definition to stdin only while we poll.
    private const IDLE_SLEEP = 20000;

    private const IDLE_SLEEP_BEFORE_OUTPUT = 1000;

    // Bytes of each stream kept from --version, and microseconds between its reads.
    private const VERSION_OUTPUT_LIMIT = 65536;

    private const VERSION_POLL = 10000;

    // Seconds after PHP's stop signal (and the engine's started event) before the SDK sends the
    // engine the signal itself. A signal sent to the process group, e.g. a terminal's Ctrl-C,
    // reached the engine directly, and its aborting event follows within about 50 ms.
    private const FORWARD_GATE = 2.0;

    // Seconds the SDK waits for the engine after a stop before each escalation step: the engine's
    // own 10 s wait for the run to end, plus a margin.
    private const STOP_MARGIN = 15.0;

    // Seconds the engine gets to stop when PHP ends during a run. It needs a few hundredths; only a
    // teardown() scenario that still has to run takes longer, and PHP should not hang for it.
    private const SHUTDOWN_SECONDS = 2.0;

    private const SIGTERM = 15;

    private const SIGKILL = 9;

    /** Seconds the version check waits for the engine to answer. */
    protected float $engineVersionTimeout = 10.0;

    protected float $forwardGate = self::FORWARD_GATE;

    protected float $stopMargin = self::STOP_MARGIN;

    private bool $engineChecked = false;

    // From the engine's version report: null when it has none or it is not an integer.
    private ?int $protocolVersion = null;

    private string $engineVersion = 'unknown';

    private string $binaryPath;

    /** @var 'VOLTTEST_BINARY'|'PATH'|null */
    private ?string $foundIn;

    /**
     * @param 'VOLTTEST_BINARY'|'PATH'|null $foundIn where Engine::locate() found the binary, named
     *                                              when the version check refuses it
     */
    public function __construct(string $binaryPath, ?string $foundIn = null)
    {
        $this->binaryPath = $binaryPath;
        $this->foundIn = $foundIn;
    }

    /**
     * The stdin payload the engine reads.
     *
     * @param array<array-key, mixed> $config
     *
     * @throws ConfigException when the definition can't be encoded, e.g. invalid UTF-8
     */
    protected static function encodeDefinition(#[\SensitiveParameter] array $config): string
    {
        try {
            return DefinitionJson::encode($config, pretty: true);
        } catch (\JsonException $e) {
            throw new ConfigException('The test definition cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Runs the test on the engine and returns its result. The first call on an instance checks
     * that the engine can run 2.0 definitions. Prints nothing itself: that is for $onResult. SIGINT
     * and SIGTERM to PHP are handled as VoltTest::run() describes.
     *
     * @param array<array-key, mixed> $config
     * @param (callable(Progress): void)|null $onProgress Called on this loop for each progress window.
     * @param bool $histograms Whether the result holds each step's response time histogram.
     * @param array<string, list<string>> $classes The scenario names of each class, for Result::scenario().
     * @param array<string, string> $env Variables for this run that win over PHP's own of the same name.
     * @param (\Closure(Result): void)|null $onResult Called once with the result, as handOver() does.
     *
     * @throws ConfigException when the definition can't be encoded, or the engine is missing,
     *                         can't be started or doesn't report its version in time
     * @throws UnsupportedByEngineException when the engine can't run 2.0 definitions, or is a 2.0
     *                                      preview too old for this SDK
     * @throws EngineException when the engine could not run the test or wrote no complete result
     * @throws RunStoppedException when a signal stopped the run (exit code 130), PHP got a stop
     *                             signal during it, or the engine had to be killed
     *
     * @internal
     */
    public function execute(
        #[\SensitiveParameter]
        array $config,
        ?callable $onProgress = null,
        bool $histograms = false,
        array $classes = [],
        #[\SensitiveParameter]
        array $env = [],
        ?\Closure $onResult = null,
    ): Result {
        // Encoded first, so a definition that can't be written never starts a process.
        $input = self::encodeDefinition($config);
        $this->checkEngineVersion();

        // The engine needs --output json, which RUN_ARGUMENTS has, for --include-histograms.
        $process = $this->createProcess($histograms ? [...self::RUN_ARGUMENTS, '--include-histograms'] : self::RUN_ARGUMENTS);
        $process->setEnv($env + self::environment());
        $process->setTimeout(null);
        $process->setInput($input);

        // Installed before start(), so a signal never finds PHP's default handler while the engine runs.
        $signalAt = null;
        $restoreSignals = self::catchStopSignals($signalAt);

        try {
            try {
                $process->start();
            } catch (ProcessExceptionInterface $e) {
                // Not passed on as the previous exception: it holds the process, and so the env values.
                throw new ConfigException(sprintf('Could not start the engine at %s: %s', $this->binaryPath, $e->getMessage()));
            }

            $stream = new ProgressStream(debug: ($config['http_debug'] ?? false) === true);
            // Seconds on the monotonic clock: when the started event was read, when we sent SIGTERM.
            $startedAt = null;
            $forwardAt = null;

            try {
                // In here, so that an app's signal handler that throws can't skip disarm().
                ShutdownStop::arm($process, self::SHUTDOWN_SECONDS);
                while ($process->isRunning()) {
                    // readProgress() returns after a read that found nothing, so the decision
                    // sees every event written before it, even after a slow onProgress.
                    $read = $this->readProgress($process, $stream);
                    $startedAt ??= $stream->started() ? self::now() : null;
                    if ($signalAt !== null) {
                        $this->stopEngine($process, $stream, $signalAt, $startedAt, $forwardAt);
                    }
                    $this->dispatchProgress($stream, $onProgress);
                    if (! $read) {
                        usleep($stream->hasReadAny() ? self::IDLE_SLEEP : self::IDLE_SLEEP_BEFORE_OUTPUT);
                    }
                }
                $this->readProgress($process, $stream);
                $stream->finish();
                $this->dispatchProgress($stream, $onProgress);
            } finally {
                // Reached with the engine running only when onProgress threw.
                if ($process->isRunning()) {
                    $process->stop(0);
                }
                ShutdownStop::disarm($process);
            }

            $signalled = $signalAt !== null;

            // Before the previous signal handlers are called: one of them can end PHP.
            return self::handOver(static fn (): Result => self::result($process, $stream, $signalled, $classes), $onResult);
        } finally {
            $restoreSignals();
        }
    }

    /**
     * Returns the result $read gives, after a call of $onResult with it. When $read throws a
     * RunStoppedException that holds a result, $onResult gets that one first.
     *
     * @param \Closure(): Result $read static, and out of the traces, because it can hold a process
     * @param (\Closure(Result): void)|null $onResult
     *
     * @internal
     */
    public static function handOver(#[\SensitiveParameter] \Closure $read, ?\Closure $onResult): Result
    {
        $stopped = null;

        try {
            $result = $read();
        } catch (RunStoppedException $stopped) {
            $result = $stopped->result();
        }
        if ($result !== null && $onResult !== null) {
            $onResult($result);
        }

        return $stopped === null ? $result : throw $stopped;
    }

    /**
     * Checks once per instance that the engine can run 2.0 definitions, and that it has the cloud modes.
     *
     * @throws UnsupportedByEngineException when it can't run 2.0 definitions or cloud tests, or is a
     *                                      2.0 preview too old for this SDK
     * @throws ConfigException when it is missing, can't be started or doesn't report its version in time
     *
     * @internal
     */
    public function checkCloudSupport(): void
    {
        $this->checkEngineVersion();
        if ($this->protocolVersion === null || $this->protocolVersion < self::CLOUD_PROTOCOL_VERSION) {
            throw new UnsupportedByEngineException(self::withOldestVersion(sprintf(
                'The engine at %s (version %s) can\'t run cloud tests: it reports %s, and cloud() needs an engine with '
                . 'protocol_version %d or higher. Point VOLTTEST_BINARY or Engine::at() at one.',
                $this->binaryPath,
                $this->engineVersion,
                $this->protocolVersion === null ? 'no protocol_version' : 'protocol_version ' . $this->protocolVersion,
                self::CLOUD_PROTOCOL_VERSION
            )));
        }
    }

    /**
     * Starts the engine in a cloud mode and returns the running process. Nothing secret may be in
     * $arguments: other users of the machine can read them.
     *
     * @param list<string> $arguments
     * @param string|null $input the definition for stdin; null gives the engine an empty stdin
     * @param array<string, string> $env variables that win over PHP's own of the same name
     *
     * @throws ConfigException when the engine can't be started
     *
     * @internal
     */
    public function startCloud(array $arguments, #[\SensitiveParameter] ?string $input, #[\SensitiveParameter] array $env): Process
    {
        $process = $this->createProcess($arguments);
        $process->setEnv($env + self::environment());
        $process->setTimeout(null);
        if ($input !== null) {
            $process->setInput($input);
        }

        try {
            $process->start();
        } catch (ProcessExceptionInterface $e) {
            // Not passed on as the previous exception: it holds the process, and so the API key.
            throw new ConfigException(sprintf('Could not start the engine at %s: %s', $this->binaryPath, $e->getMessage()));
        }

        return $process;
    }

    /**
     * Sends the engine a signal. Throws as Process::signal() does.
     */
    protected function signalEngine(#[\SensitiveParameter] Process $process, int $signal): void
    {
        $process->signal($signal);
    }

    /**
     * The stop rule once PHP got SIGINT or SIGTERM: the engine gets one SIGTERM, and only when
     * its progress shows no stop of its own; it is killed when it doesn't end in time.
     *
     * @throws RunStoppedException when the engine was killed
     */
    private function stopEngine(#[\SensitiveParameter] Process $process, ProgressStream $stream, float $signalAt, ?float $startedAt, ?float &$forwardAt): void
    {
        $now = self::now();

        // Counted from PHP's signal or our SIGTERM, never from an aborting event: a threshold
        // wind-down has no limit until the engine gets a signal.
        if ($now >= max($signalAt, $forwardAt ?? $signalAt) + $this->stopMargin) {
            if ($forwardAt === null && ! $stream->completed()) {
                // The engine's first signal (PHP's came during a threshold wind-down or before
                // started), or one to an engine that is past its own 10 s and stuck.
                $forwardAt = $now;
                $this->send($process, self::SIGTERM);

                return;
            }
            if ($this->send($process, self::SIGKILL)) {
                while ($process->isRunning()) {
                    usleep(1000);
                }
                // Not when the engine ended by itself just before the kill.
                if (self::termSignal($process) === self::SIGKILL) {
                    throw new RunStoppedException(sprintf(
                        'The engine was still running %s s after the stop signal and was killed; it wrote no result.',
                        self::seconds(round(self::now() - $signalAt))
                    ), $process->getExitCode() ?? -1);
                }
            }

            return;
        }

        if ($forwardAt === null && $startedAt !== null && $process->isRunning()
            && ! $stream->aborting() && ! $stream->completed()
            && $now >= max($signalAt, $startedAt) + $this->forwardGate) {
            $forwardAt = $now;
            $this->send($process, self::SIGTERM);
        }
    }

    /**
     * @return bool false when the engine had exited, or the signal could not be sent
     *
     * @internal
     */
    public function send(#[\SensitiveParameter] Process $process, int $signal): bool
    {
        try {
            $this->signalEngine($process, $signal);

            return true;
        } catch (ProcessLogicException|ProcessRuntimeException) {
            return false;
        }
    }

    /**
     * Installs handlers that record when PHP first got SIGINT or SIGTERM into $signalAt, on
     * Unix with pcntl only. Returns the function that puts back the previous handlers and the
     * async signals setting, then calls each previous handler that is a callable once for each
     * of those signals that arrived.
     *
     * @param-out float|null $signalAt
     *
     * @return \Closure(): void
     *
     * @internal
     */
    public static function catchStopSignals(?float &$signalAt): \Closure
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('pcntl_signal')
            || ! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal_get_handler')) {
            return static function (): void {
            };
        }

        // pcntl calls a handler with the signal number and its siginfo.
        /** @var array<int, (callable(int, mixed): mixed)|int> $previous */
        $previous = [\SIGINT => pcntl_signal_get_handler(\SIGINT), \SIGTERM => pcntl_signal_get_handler(\SIGTERM)];
        // Signal number => the siginfo of its first arrival, in arrival order.
        $received = [];
        $handler = static function (int $signal, mixed $info = null) use (&$signalAt, &$received): void {
            $signalAt ??= self::now();
            if (! array_key_exists($signal, $received)) {
                $received[$signal] = $info;
            }
        };
        pcntl_signal(\SIGINT, $handler);
        pcntl_signal(\SIGTERM, $handler);
        $async = pcntl_async_signals(true);

        return static function () use ($previous, $async, &$received): void {
            foreach ($previous as $signal => $handler) {
                pcntl_signal($signal, $handler);
            }
            pcntl_async_signals($async);

            // After the restore, so a handler that exits or throws leaves nothing of ours behind.
            // SIG_DFL and SIG_IGN are ints: a plain script keeps RunStoppedException.
            foreach ($received as $signal => $info) {
                $handler = $previous[$signal] ?? null;
                if (is_callable($handler)) {
                    $handler($signal, $info);
                }
            }
        };
    }

    /**
     * Seconds on the monotonic clock.
     *
     * @internal
     */
    public static function now(): float
    {
        return hrtime(true) / 1e9;
    }

    private static function seconds(float $seconds): string
    {
        return rtrim(rtrim(number_format($seconds, 3, '.', ''), '0'), '.');
    }

    /**
     * The engine process with $arguments, not started yet. The caller sets its environment,
     * input and timeout.
     *
     * @param list<string> $arguments
     */
    protected function createProcess(array $arguments): Process
    {
        return new Process([$this->binaryPath, ...$arguments]);
    }

    /**
     * Reads stderr until nothing is left for now.
     *
     * @return bool whether anything was read
     */
    private function readProgress(#[\SensitiveParameter] Process $process, ProgressStream $stream): bool
    {
        $read = false;
        while (($chunk = $process->getIncrementalErrorOutput()) !== '') {
            $process->clearErrorOutput();
            $stream->write($chunk);
            $read = true;
        }

        return $read;
    }

    /**
     * @param (callable(Progress): void)|null $onProgress
     */
    private function dispatchProgress(ProgressStream $stream, ?callable $onProgress): void
    {
        foreach ($stream->takeProgress() as $progress) {
            if ($onProgress !== null) {
                $onProgress($progress);
            }
        }
    }

    /**
     * The verdict comes only from the document's passed field; the exit code says whether the
     * engine could run the test at all. A run during which PHP got a stop signal never returns.
     *
     * @param array<string, list<string>> $classes
     *
     * @throws EngineException
     * @throws RunStoppedException
     */
    private static function result(#[\SensitiveParameter] Process $process, ProgressStream $stream, bool $signalled, array $classes): Result
    {
        $exitCode = $process->getExitCode() ?? -1;
        $result = Result::fromEngineOutput($process->getOutput(), $classes);
        $errorText = $stream->errorText();
        $leftOut = $errorText === '' && $stream->leftOut()
            ? " The engine's log is left out, because with http(debug: true) it holds requests and responses. To see the rest of it, turn debug off and run again."
            : '';

        if ($result !== null && ($exitCode === 0 || $exitCode === self::EXIT_NOT_PASSED)) {
            if ($signalled) {
                throw new RunStoppedException(sprintf(
                    'PHP got a stop signal during the run, which ended with status "%s" (engine exit code %d). result() holds the results.',
                    ProgressStream::printable($result->status),
                    $exitCode
                ), $exitCode, $result);
            }

            return $result;
        }

        if ($exitCode === self::EXIT_STOPPED) {
            throw new RunStoppedException(
                $result !== null
                    ? 'The run was stopped by a signal (engine exit code 130). result() holds the results up to the stop.'
                    : 'The run was stopped by a signal (engine exit code 130) before the engine wrote a result.',
                $exitCode,
                $result
            );
        }

        if ($exitCode === self::EXIT_ERROR) {
            throw new EngineException(
                'The engine could not run the test: '
                . ($errorText !== '' ? $errorText : ($leftOut !== '' ? 'it exited with code 2.' . $leftOut : 'it exited with code 2 and wrote no error')),
                $exitCode,
                $result
            );
        }

        $signal = self::termSignal($process);
        $what = $signal !== null
            ? sprintf('The engine was ended by signal %d (exit code %d)', $signal, $exitCode)
            : sprintf('The engine exited with code %d', $exitCode);

        throw new EngineException(
            $what . ' without a complete result' . ($errorText !== '' ? ': ' . $errorText : '.' . $leftOut),
            $exitCode,
            $result
        );
    }

    /**
     * The signal that ended the engine, or null.
     *
     * @internal
     */
    public static function termSignal(#[\SensitiveParameter] Process $process): ?int
    {
        try {
            return $process->hasBeenSignaled() ? $process->getTermSignal() : null;
        } catch (ProcessExceptionInterface) {
            // PHP built with --enable-sigchild can't tell.
            return null;
        }
    }

    /**
     * The engine's environment: this process's, read now so variables set with putenv() count,
     * plus the 2.0 preview switch. Passed in full because Symfony's default drops variables that
     * were set after PHP started.
     *
     * @return array<string, string>
     */
    private static function environment(): array
    {
        return [self::PREVIEW_ENV => self::SCHEMA_VERSION] + getenv();
    }

    /**
     * Runs `<binary> --version --json` with the preview variable set, waiting at most
     * $engineVersionTimeout.
     *
     * @return array{0: int, 1: string} the exit code, and stdout (stderr when stdout is blank)
     *
     * @throws ConfigException when the binary is missing, not executable, can't be started, or
     *                         doesn't answer in time
     */
    protected function readEngineVersion(): array
    {
        if (! is_file($this->binaryPath) || ! is_executable($this->binaryPath)) {
            throw new ConfigException(sprintf(
                'VoltTest engine binary not found or not executable at %s. If Engine::at() names it, correct '
                . 'the path or make the file executable, or leave engine() out, so the SDK finds or installs one. '
                . 'Otherwise the SDK installed it: delete the file and run your script again.',
                $this->binaryPath
            ));
        }

        $process = $this->createProcess(['--version', '--json']);
        $process->setEnv(self::environment());
        $process->setTimeout($this->engineVersionTimeout);
        $stdout = '';
        $stderr = '';

        try {
            $process->start();
            // Read as it comes, keeping at most VERSION_OUTPUT_LIMIT bytes of each stream.
            do {
                $running = $process->isRunning();
                // Each read also buffers the other stream, so a stream is cleared only right after its own read.
                $stdout = self::capped($stdout, $process->getIncrementalOutput());
                $process->clearOutput();
                $stderr = self::capped($stderr, $process->getIncrementalErrorOutput());
                $process->clearErrorOutput();
                if ($running) {
                    $process->checkTimeout();
                    usleep(self::VERSION_POLL);
                }
            } while ($running);
        } catch (ProcessTimedOutException) {
            throw new ConfigException($this->engineVersionMessage(sprintf(
                'The engine at %s did not answer --version --json within %s s.',
                $this->binaryPath,
                self::seconds($this->engineVersionTimeout)
            )));
        } catch (ProcessExceptionInterface) {
            throw new ConfigException(sprintf('Could not start the engine at %s to check its version.', $this->binaryPath));
        }

        return [$process->getExitCode() ?? -1, trim($stdout) !== '' ? $stdout : $stderr];
    }

    private static function capped(string $kept, string $more): string
    {
        return strlen($kept) >= self::VERSION_OUTPUT_LIMIT ? $kept : substr($kept . $more, 0, self::VERSION_OUTPUT_LIMIT);
    }

    /**
     * @throws UnsupportedByEngineException when the engine can't run 2.0 definitions, or is a 2.0
     *                                      preview too old for this SDK
     * @throws ConfigException when it is missing, can't be started or doesn't report its version in time
     */
    private function checkEngineVersion(): void
    {
        if ($this->engineChecked) {
            return;
        }

        [$exitCode, $output] = $this->readEngineVersion();
        if ($exitCode !== 0) {
            throw new UnsupportedByEngineException(self::withOldestVersion($this->engineVersionMessage(sprintf(
                'The engine at %s exited with code %d on --version --json (%s).',
                $this->binaryPath,
                $exitCode,
                self::firstLine($output)
            ))));
        }

        $report = json_decode($output);
        if (! $report instanceof \stdClass) {
            throw new UnsupportedByEngineException(self::withOldestVersion($this->engineVersionMessage(sprintf(
                'The engine at %s answered --version --json with "%s", not a version report.',
                $this->binaryPath,
                self::firstLine($output)
            ))));
        }

        $version = $report->engine_version ?? null;
        $this->engineVersion = is_string($version) ? self::firstLine($version) : 'unknown';
        $protocol = $report->protocol_version ?? null;
        $this->protocolVersion = is_int($protocol) ? $protocol : null;

        $supported = $report->supported_schema_versions ?? null;
        if (! is_array($supported) || ! in_array(self::SCHEMA_VERSION, $supported, true)) {
            throw new UnsupportedByEngineException(self::withOldestVersion($this->engineVersionMessage(sprintf(
                'The engine at %s (version %s) supports schema versions %s, not %s.',
                $this->binaryPath,
                $this->engineVersion,
                is_array($supported) ? self::firstLine(implode(', ', array_filter($supported, 'is_string'))) : 'none',
                self::SCHEMA_VERSION
            ))));
        }

        if (is_string($version)
            && preg_match('/\A2\.0\.0-preview\.([0-9]+)\z/', $version, $preview) === 1
            && (int) $preview[1] < self::OLDEST_PREVIEW) {
            throw new UnsupportedByEngineException(self::withOldestVersion($this->oldPreviewMessage()));
        }

        $this->engineChecked = true;
    }

    private function oldPreviewMessage(): string
    {
        return sprintf(
            'The engine at %s (version %s) is too old for this SDK: it keeps cookies and extracted values from one '
            . 'iteration to the next, and 2.0 tests start every iteration as a new visitor.',
            $this->binaryPath,
            $this->engineVersion
        ) . match ($this->foundIn) {
            'VOLTTEST_BINARY' => ' It is the binary VOLTTEST_BINARY names: point VOLTTEST_BINARY or Engine::at() at a '
                . 'newer engine, or unset VOLTTEST_BINARY.',
            'PATH' => ' It was found on PATH: replace or remove it there, or point VOLTTEST_BINARY or Engine::at() at a '
                . 'newer engine.',
            null => ' If Engine::at() names this one, point it at a newer engine or leave engine() out, so the SDK '
                . 'finds or installs one. Otherwise the SDK installed it: delete the file and run your script again.',
        };
    }

    private function engineVersionMessage(string $problem): string
    {
        return $problem . match ($this->foundIn) {
            'VOLTTEST_BINARY' => ' It is the binary VOLTTEST_BINARY names. SDK 2.x needs the 2.0 preview engine: point '
                . 'VOLTTEST_BINARY or Engine::at() at a 2.0 preview binary, or unset VOLTTEST_BINARY.',
            'PATH' => ' It was found on PATH. SDK 2.x needs the 2.0 preview engine: upgrade or remove the engine on '
                . 'PATH, or point VOLTTEST_BINARY or Engine::at() at a 2.0 preview binary.',
            null => ' SDK 2.x needs the 2.0 preview engine. If Engine::at() names this one, point it at a 2.0 '
                . 'preview binary or leave engine() out, so the SDK finds or installs one. Otherwise the SDK '
                . 'installed it: delete the file and run your script again.',
        };
    }

    /**
     * $message with the last sentence of every UnsupportedByEngineException.
     */
    private static function withOldestVersion(string $message): string
    {
        return $message . ' The oldest engine version that works is ' . Platform::getCurrentVersion() . '.';
    }

    /**
     * The first non-blank line of $text, without control characters, cut to at most 200 bytes
     * on a UTF-8 character boundary.
     */
    private static function firstLine(string $text): string
    {
        foreach (preg_split('/[\r\n]+/', $text) ?: [] as $line) {
            $line = trim(ProgressStream::printable($line));
            if ($line !== '') {
                if (strlen($line) <= 200) {
                    return $line;
                }

                $cut = 200;
                // Step back over continuation bytes (10xxxxxx) to the start of a character.
                while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                    $cut--;
                }

                return substr($line, 0, $cut) . '...';
            }
        }

        return 'no output';
    }
}
