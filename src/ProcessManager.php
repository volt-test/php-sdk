<?php

namespace VoltTest;

use RuntimeException;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\VoltTestException;

class ProcessManager
{
    private const SCHEMA_VERSION = '2.0';

    private const PREVIEW_ENV = 'VOLTTEST_SCHEMA_PREVIEW';

    // The engine's exit code for a definition it refused or a test it could not start.
    private const EXIT_ERROR = 2;

    private const VERSION_OUTPUT_LIMIT = 65536;

    /** Seconds the version check waits for the engine to answer. */
    protected float $engineVersionTimeout = 10.0;

    private bool $engineChecked = false;

    private string $binaryPath;

    private $currentProcess = null;

    private mixed $pipes;

    public function __construct(string $binaryPath)
    {
        $this->binaryPath = $binaryPath;
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, [$this, 'handleSignal']);
            pcntl_signal(SIGTERM, [$this, 'handleSignal']);
        }
    }

    public function handleSignal(int $signal): void
    {
        if ($this->currentProcess && is_resource($this->currentProcess)) {
            // Send SIGTERM to the process
            proc_terminate($this->currentProcess, SIGTERM);

            // Wait a bit for it to exit gracefully
            sleep(1);

            // Capture final output before closing the process
            $output = '';
            if ($this->pipes && isset($this->pipes[1]) && is_resource($this->pipes[1])) {
                stream_set_blocking($this->pipes[1], false); // Ensure non-blocking mode
                $output = stream_get_contents($this->pipes[1]);
                fclose($this->pipes[1]);
            }

            // Ensure the process is closed
            proc_close($this->currentProcess);
            $this->currentProcess = null;

            // Print the final output
            if (! empty($output)) {
                echo "\n$output\n";
            }
        }

        exit(0);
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
     * Runs the test on the engine and returns its stdout. The first call on an instance checks
     * that the engine can run 2.0 definitions.
     *
     * @throws ConfigException when the definition can't be encoded, or the engine is missing or
     *                         can't run 2.0 definitions
     * @throws VoltTestException when the engine exits with code 2: it refused the definition or
     *                           failed to start the test
     */
    public function execute(array $config, bool $streamOutput): string
    {
        // Encoded first, so a definition that can't be written never starts a process.
        $input = self::encodeDefinition($config);
        $this->checkEngineVersion();

        [$success, $process, $pipes] = $this->openProcess();
        $this->currentProcess = $process;
        $this->pipes = $pipes;

        if (! $success || ! is_array($pipes)) {
            throw new RuntimeException('Failed to start process of volt test');
        }

        try {
            $this->writeInput($pipes[0], $input);
            fclose($pipes[0]);

            [$output, $stderrContent] = $this->handleProcess($pipes, $streamOutput);

            // Clean up pipes
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }

            if (is_resource($process)) {
                $exitCode = $this->closeProcess($process);
                $this->currentProcess = null;
                if ($exitCode === self::EXIT_ERROR) {
                    throw new VoltTestException('The engine could not run the test: ' . self::engineError($stderrContent));
                }
                if ($exitCode !== 0 && ! empty(trim($stderrContent))) {
                    echo "\nError: " . trim($stderrContent) . "\n";
                }
            }

            return $output;
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            if (is_resource($process)) {
                $this->closeProcess($process);
                $this->currentProcess = null;
            }
        }
    }

    protected function openProcess(): array
    {
        $pipes = [];
        // The array form execs the binary directly, so no shell splits or expands the path.
        $process = $this->withPreviewEnv(function () use (&$pipes) {
            return proc_open(
                [$this->binaryPath],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
        });

        if (! is_resource($process)) {
            return [false, null, []];
        }

        return [true, $process, $pipes];
    }

    /**
     * Calls $open with VOLTTEST_SCHEMA_PREVIEW set to the 2.0 switch, then restores this
     * process's own value.
     *
     * The child inherits the environment as is (env null): an explicit env array would drop
     * every empty-valued variable, and the engine counts an empty VOLT_TEST_ENV_* as set.
     *
     * @template T
     *
     * @param callable(): T $open
     *
     * @return T
     */
    private function withPreviewEnv(callable $open): mixed
    {
        $saved = getenv(self::PREVIEW_ENV, true);
        putenv(self::PREVIEW_ENV . '=' . self::SCHEMA_VERSION);

        try {
            return $open();
        } finally {
            putenv($saved === false ? self::PREVIEW_ENV : self::PREVIEW_ENV . '=' . $saved);
        }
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

        $pipes = [];
        $process = $this->withPreviewEnv(function () use (&$pipes) {
            return @proc_open(
                [$this->binaryPath, '--version', '--json'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
        });
        if (! is_resource($process)) {
            throw new ConfigException(sprintf('Could not start the engine at %s to check its version.', $this->binaryPath));
        }

        fclose($pipes[0]);
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $output = [1 => '', 2 => ''];
        $deadline = microtime(true) + $this->engineVersionTimeout;
        $exitCode = null;

        try {
            foreach ($open as $pipe) {
                stream_set_blocking($pipe, false);
            }
            while ($open !== [] && microtime(true) < $deadline) {
                $read = array_values($open);
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 0, 100000) === false) {
                    usleep(10000);

                    continue;
                }
                foreach ($open as $type => $pipe) {
                    if (! in_array($pipe, $read, true)) {
                        continue;
                    }
                    $chunk = fread($pipe, 8192);
                    if (($chunk === false || $chunk === '') && feof($pipe)) {
                        fclose($pipe);
                        unset($open[$type]);

                        continue;
                    }
                    if (is_string($chunk) && strlen($output[$type]) < self::VERSION_OUTPUT_LIMIT) {
                        $output[$type] .= $chunk;
                    }
                }
            }
            // Both pipes closed is not an exit: wait for one, up to the same deadline.
            while ($open === [] && microtime(true) < $deadline) {
                $status = proc_get_status($process);
                if (! $status['running']) {
                    $exitCode = $status['exitcode'];

                    break;
                }
                usleep(10000);
            }
        } finally {
            foreach ($open as $pipe) {
                fclose($pipe);
            }
            if ($exitCode === null) {
                $this->stopProcess($process);
            }
            proc_close($process);
        }

        if ($exitCode === null) {
            throw new ConfigException(self::engineVersionMessage(sprintf(
                'The engine at %s did not answer --version --json within %s s.',
                $this->binaryPath,
                rtrim(rtrim(number_format($this->engineVersionTimeout, 3, '.', ''), '0'), '.')
            )));
        }

        return [$exitCode, trim($output[1]) !== '' ? $output[1] : $output[2]];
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
            $line = trim(self::printable($line));
            if ($line !== '') {
                return strlen($line) > 200 ? substr($line, 0, 200) . '...' : $line;
            }
        }

        return 'no output';
    }

    /**
     * The engine's error from the stderr of a run that exited with code 2: its last log or
     * "Error: " line, without the progress bars that share stderr.
     */
    private static function engineError(string $stderr): string
    {
        $last = null;
        $fallback = null;
        foreach (preg_split('/[\r\n]+/', self::printable($stderr, keepLineBreaks: true)) ?: [] as $segment) {
            // A log line or an "Error: " line can follow a progress bar on the same line.
            if (preg_match('#(\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2} |Error: ).*$#', $segment, $match) === 1) {
                $last = trim($match[0]);
            } elseif (trim($segment) !== '') {
                $fallback = trim($segment);
            }
        }

        $message = $last ?? $fallback ?? 'the engine exited with code 2 and printed no error';

        return strlen($message) > 4000 ? substr($message, 0, 4000) . '...' : $message;
    }

    /**
     * $text without ANSI escape sequences and control characters.
     */
    private static function printable(string $text, bool $keepLineBreaks = false): string
    {
        $text = preg_replace('/\e\[[0-9;?]*[ -\/]*[@-~]/', '', $text) ?? $text;

        return preg_replace($keepLineBreaks ? '/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', '', $text) ?? $text;
    }

    /**
     * Stops a process that is still running: SIGTERM, then SIGKILL after a second.
     *
     * @param resource $process
     */
    private function stopProcess($process): void
    {
        proc_terminate($process, 15);
        $until = microtime(true) + 1.0;
        while (microtime(true) < $until) {
            if (! proc_get_status($process)['running']) {
                return;
            }
            usleep(10000);
        }
        proc_terminate($process, 9);
    }

    /**
     * @return array{0: string, 1: string} stdout and stderr
     */
    private function handleProcess(array $pipes, bool $streamOutput): array
    {
        $output = '';
        $stderr = '';

        // Set non-blocking mode for stdout and stderr
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        while (true) {
            $read = array_filter($pipes, 'is_resource');
            if (empty($read)) {
                break;
            }

            $write = null;
            $except = null;

            if (stream_select($read, $write, $except, 1) === false) {
                break;
            }

            foreach ($read as $pipe) {
                $type = array_search($pipe, $pipes, true);
                $data = fread($pipe, 4096);

                if ($data === false || $data === '') {
                    if (feof($pipe)) {
                        fclose($pipe);
                        unset($pipes[$type]);

                        continue;
                    }
                }

                if ($type === 1) { // stdout
                    $output .= $data;
                    if ($streamOutput) {
                        echo $data;
                    }
                } elseif ($type === 2) { // stderr
                    $stderr .= $data;
                    if ($streamOutput) {
                        fwrite(STDERR, $data);
                    }
                }
            }
        }

        return [$output, $stderr];
    }

    protected function writeInput($pipe, string $input): void
    {
        if (is_resource($pipe)) {
            fwrite($pipe, $input);
        }
    }

    protected function closeProcess($process): int
    {
        if (! is_resource($process)) {
            return -1;
        }

        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process);
        }


        return proc_close($process);
    }
}
