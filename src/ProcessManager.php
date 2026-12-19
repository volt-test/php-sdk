<?php

namespace VoltTest;

use Symfony\Component\Process\Exception\ExceptionInterface as ProcessExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\RunStoppedException;

class ProcessManager
{
    private const SCHEMA_VERSION = '2.0';

    private const PREVIEW_ENV = 'VOLTTEST_SCHEMA_PREVIEW';

    // The engine's exit codes: the run did not pass, an error, a signal stopped it.
    private const EXIT_NOT_PASSED = 1;

    private const EXIT_ERROR = 2;

    private const EXIT_STOPPED = 130;

    private const RUN_ARGUMENTS = ['--output', 'json', '--progress', 'jsonl'];

    // Microseconds between reads when the engine wrote nothing. Shorter until the engine's first
    // line, because Symfony writes the definition to stdin only while we poll.
    private const IDLE_SLEEP = 20000;

    private const IDLE_SLEEP_BEFORE_OUTPUT = 1000;

    // Bytes of each stream kept from --version, and microseconds between its reads.
    private const VERSION_OUTPUT_LIMIT = 65536;

    private const VERSION_POLL = 10000;

    /** Seconds the version check waits for the engine to answer. */
    protected float $engineVersionTimeout = 10.0;

    private bool $engineChecked = false;

    private string $binaryPath;

    public function __construct(string $binaryPath)
    {
        $this->binaryPath = $binaryPath;
    }

    /**
     * The stdin payload the engine reads.
     *
     * @param array<array-key, mixed> $config
     *
     * @throws ConfigException when the definition can't be encoded, e.g. invalid UTF-8
     */
    protected static function encodeDefinition(array $config): string
    {
        try {
            return DefinitionJson::encode($config, pretty: true);
        } catch (\JsonException $e) {
            throw new ConfigException('The test definition cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Cloud runs need the 2.0 cloud path, which SDK 2.x doesn't have yet.
     *
     * @param array<array-key, mixed> $config
     *
     * @throws ConfigException always, before any process starts
     */
    public function executeCloud(array $config): string
    {
        throw new ConfigException(
            "Cloud runs aren't available in SDK 2.x yet. Remove cloud() to run the test locally, "
            . 'or use SDK 1.x for cloud runs.'
        );
    }

    /**
     * Runs the test on the engine and returns its result. The first call on an instance checks
     * that the engine can run 2.0 definitions. Writes nothing to stdout or stderr.
     *
     * @param array<array-key, mixed> $config
     * @param (callable(Progress): void)|null $onProgress Called on this loop for each progress window.
     *
     * @throws ConfigException when the definition can't be encoded, or the engine is missing,
     *                         can't be started or can't run 2.0 definitions
     * @throws EngineException when the engine could not run the test or wrote no complete result
     * @throws RunStoppedException when a signal stopped the run (exit code 130)
     *
     * @internal
     */
    public function execute(array $config, ?callable $onProgress = null): Result
    {
        // Encoded first, so a definition that can't be written never starts a process.
        $input = self::encodeDefinition($config);
        $this->checkEngineVersion();

        $process = $this->createProcess(self::RUN_ARGUMENTS);
        $process->setEnv(self::environment());
        $process->setTimeout(null);
        $process->setInput($input);

        try {
            $process->start();
        } catch (ProcessRuntimeException $e) {
            throw new ConfigException(sprintf('Could not start the engine at %s: %s', $this->binaryPath, $e->getMessage()), 0, $e);
        }

        $stream = new ProgressStream();

        try {
            while ($process->isRunning()) {
                $read = $this->readProgress($process, $stream);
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
        }

        return $this->result($process, $stream);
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
    private function readProgress(Process $process, ProgressStream $stream): bool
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
     * engine could run the test at all.
     *
     * @throws EngineException
     * @throws RunStoppedException
     */
    private function result(Process $process, ProgressStream $stream): Result
    {
        $exitCode = $process->getExitCode() ?? -1;
        $result = Result::fromEngineOutput($process->getOutput());
        $errorText = $stream->errorText();

        if ($result !== null && ($exitCode === 0 || $exitCode === self::EXIT_NOT_PASSED)) {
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
                . ($errorText !== '' ? $errorText : 'it exited with code 2 and wrote no error'),
                $exitCode,
                $result
            );
        }

        $signal = self::termSignal($process);
        $what = $signal !== null
            ? sprintf('The engine was ended by signal %d (exit code %d)', $signal, $exitCode)
            : sprintf('The engine exited with code %d', $exitCode);

        throw new EngineException(
            $what . ' without a complete result' . ($errorText !== '' ? ': ' . $errorText : '.'),
            $exitCode,
            $result
        );
    }

    private static function termSignal(Process $process): ?int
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
                'VoltTest engine binary not found or not executable at %s. Run `composer install` '
                . '(or `composer volt-test`) to download it, or point Engine::at() at the engine binary.',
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
            throw new ConfigException(self::engineVersionMessage(sprintf(
                'The engine at %s did not answer --version --json within %s s.',
                $this->binaryPath,
                rtrim(rtrim(number_format($this->engineVersionTimeout, 3, '.', ''), '0'), '.')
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
     * @throws ConfigException when the engine can't run 2.0 definitions
     */
    private function checkEngineVersion(): void
    {
        if ($this->engineChecked) {
            return;
        }

        [$exitCode, $output] = $this->readEngineVersion();
        if ($exitCode !== 0) {
            throw new ConfigException(self::engineVersionMessage(sprintf(
                'The engine at %s exited with code %d on --version --json (%s).',
                $this->binaryPath,
                $exitCode,
                self::firstLine($output)
            )));
        }

        $report = json_decode($output);
        if (! $report instanceof \stdClass) {
            throw new ConfigException(self::engineVersionMessage(sprintf(
                'The engine at %s answered --version --json with "%s", not a version report.',
                $this->binaryPath,
                self::firstLine($output)
            )));
        }

        $supported = $report->supported_schema_versions ?? null;
        if (! is_array($supported) || ! in_array(self::SCHEMA_VERSION, $supported, true)) {
            $version = $report->engine_version ?? null;

            throw new ConfigException(self::engineVersionMessage(sprintf(
                'The engine at %s (version %s) supports schema versions %s, not %s.',
                $this->binaryPath,
                is_string($version) ? self::firstLine($version) : 'unknown',
                is_array($supported) ? self::firstLine(implode(', ', array_filter($supported, 'is_string'))) : 'none',
                self::SCHEMA_VERSION
            )));
        }

        $this->engineChecked = true;
    }

    private static function engineVersionMessage(string $problem): string
    {
        return $problem . ' SDK 2.x needs the 2.0 preview engine: run `composer install` (or `composer volt-test`) '
            . 'to download it, or point Engine::at() at a 2.0 preview binary.';
    }

    /**
     * The first non-blank line of $text, without control characters, cut to 200 bytes.
     */
    private static function firstLine(string $text): string
    {
        foreach (preg_split('/[\r\n]+/', $text) ?: [] as $line) {
            $line = trim(ProgressStream::printable($line));
            if ($line !== '') {
                return strlen($line) > 200 ? substr($line, 0, 200) . '...' : $line;
            }
        }

        return 'no output';
    }
}
