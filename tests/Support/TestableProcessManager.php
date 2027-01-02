<?php

namespace Tests\Support;

use Symfony\Component\Process\Process;
use VoltTest\ProcessManager;

/**
 * A ProcessManager whose engine is tests/fixtures/fake-engine.php, run with PHP_BINARY so it
 * works on every OS. The version check is mocked unless useFakeEngineForVersion() is called.
 */
class TestableProcessManager extends ProcessManager
{
    public const PASSED_DOCUMENT = '{"schema_version":"2.0","protocol_version":2,"engine_version":"2.0.0","passed":true,"status":"completed"}';

    private const FAKE_ENGINE = __DIR__ . '/../fixtures/fake-engine.php';

    /** @var list<int> the microseconds of each pause, once fixtures/recorded-usleep.php is loaded */
    public static array $pauses = [];

    private string $mockOutput = self::PASSED_DOCUMENT . "\n";

    private string $mockStderr = '';

    private int $mockExitCode = 0;

    /** @var list<array<string, string|int>>|null */
    private ?array $mockSteps = null;

    /** @var list<string> */
    private array $envNames = [];

    private ?string $envFile = null;

    private ?string $stdinFile = null;

    private ?string $argvFile = null;

    /** @var list<string> */
    private array $scriptFiles = [];

    private bool $processStarted = false;

    private ?Process $lastProcess = null;

    private int $mockEngineVersionExitCode = 0;

    private string $mockEngineVersionOutput = '{"engine_version":"2.0.0","protocol_version":2,"supported_schema_versions":["1","2.0"]}';

    private string $mockEngineVersionStderr = '';

    private bool $fakeEngineVersion = false;

    private int $engineVersionReads = 0;

    /** @var array<string, mixed> */
    private array $mockScript = [];

    /**
     * @param 'VOLTTEST_BINARY'|'PATH'|null $foundIn
     */
    public function __construct(string $binaryPath = '/never/used', ?string $foundIn = null)
    {
        parent::__construct($binaryPath, $foundIn);
    }

    public function __destruct()
    {
        foreach ([$this->envFile, $this->stdinFile, $this->argvFile, ...$this->scriptFiles] as $file) {
            if ($file !== null && is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * What the engine answers to `--version --json`: its exit code, stdout and stderr. By default,
     * a 2.0 engine.
     */
    public function setMockEngineVersion(int $exitCode, string $output, string $stderr = ''): void
    {
        $this->mockEngineVersionExitCode = $exitCode;
        $this->mockEngineVersionOutput = $output;
        $this->mockEngineVersionStderr = $stderr;
    }

    /**
     * Runs the real version check against the fake engine; needs an executable binary path,
     * such as PHP_BINARY.
     */
    public function useFakeEngineForVersion(): void
    {
        $this->fakeEngineVersion = true;
    }

    public function engineVersionReads(): int
    {
        return $this->engineVersionReads;
    }

    /**
     * The engine's stdout, exactly. By default, a passing result document.
     */
    public function setMockOutput(string $output): void
    {
        $this->mockOutput = $output;
    }

    public function setMockStderr(string $stderr): void
    {
        $this->mockStderr = $stderr;
    }

    public function setMockExitCode(int $exitCode): void
    {
        $this->mockExitCode = $exitCode;
    }

    /**
     * Replaces the stdout and stderr above with steps run in order: ['stdout' => ...],
     * ['stderr' => ...] or ['sleep_ms' => ...].
     *
     * @param list<array<string, string|int>> $steps
     */
    public function setMockSteps(array $steps): void
    {
        $this->mockSteps = $steps;
    }

    /**
     * Adds keys to the fake engine's script, e.g. its signal mode (see fake-engine.php).
     *
     * @param array<string, mixed> $script
     */
    public function setMockScript(array $script): void
    {
        $this->mockScript = $script;
    }

    /**
     * Seconds before the SDK forwards PHP's stop signal, and before each escalation step.
     */
    public function setStopTimings(float $forwardGate, float $stopMargin): void
    {
        $this->forwardGate = $forwardGate;
        $this->stopMargin = $stopMargin;
    }

    /**
     * Makes the engine report these variables; read them with reportedEnv().
     *
     * @param list<string> $names
     */
    public function reportEnv(array $names): void
    {
        $this->envNames = $names;
    }

    /**
     * The variables named in reportEnv(), as the engine saw them: false when not set.
     *
     * @return array<string, string|false>
     */
    public function reportedEnv(): array
    {
        if ($this->envFile === null || ! is_file($this->envFile)) {
            return [];
        }
        $env = json_decode((string) file_get_contents($this->envFile), true);
        if (! is_array($env)) {
            return [];
        }

        $reported = [];
        foreach ($env as $name => $value) {
            if (is_string($name) && (is_string($value) || $value === false)) {
                $reported[$name] = $value;
            }
        }

        return $reported;
    }

    /**
     * The last engine process of a run, kept so its destructor doesn't stop it.
     */
    public function lastProcess(): ?Process
    {
        return $this->lastProcess;
    }

    public function wasProcessStarted(): bool
    {
        return $this->processStarted;
    }

    /**
     * What the engine read on stdin in the last run; '' when nothing ran.
     */
    public function getWrittenInput(): string
    {
        if ($this->stdinFile !== null && is_file($this->stdinFile)) {
            return (string) file_get_contents($this->stdinFile);
        }

        return '';
    }

    /**
     * The engine arguments of each run, --version not included, as the engine processes saw them.
     *
     * @return list<list<string>>
     */
    public function engineArguments(): array
    {
        $runs = [];
        foreach ($this->argvFile === null ? [] : (file($this->argvFile, FILE_IGNORE_NEW_LINES) ?: []) as $line) {
            $arguments = json_decode($line, true);
            $runs[] = is_array($arguments) ? array_values(array_filter($arguments, 'is_string')) : [];
        }

        return $runs;
    }

    protected function readEngineVersion(): array
    {
        $this->engineVersionReads++;
        if ($this->fakeEngineVersion) {
            return parent::readEngineVersion();
        }

        return [
            $this->mockEngineVersionExitCode,
            trim($this->mockEngineVersionOutput) !== '' ? $this->mockEngineVersionOutput : $this->mockEngineVersionStderr,
        ];
    }

    protected function createProcess(array $arguments): Process
    {
        $script = [
            'version' => [
                'exit' => $this->mockEngineVersionExitCode,
                'stdout' => $this->mockEngineVersionOutput,
                'stderr' => $this->mockEngineVersionStderr,
            ],
            'steps' => $this->mockSteps ?? [['stderr' => $this->mockStderr], ['stdout' => $this->mockOutput]],
            'exit' => $this->mockExitCode,
        ] + $this->mockScript;

        if (! in_array('--version', $arguments, true)) {
            $this->processStarted = true;
            $this->stdinFile ??= $this->tempFile();
            $script['stdin_file'] = $this->stdinFile;
            $this->argvFile ??= $this->tempFile();
            $script['argv_file'] = $this->argvFile;
            if ($this->envNames !== []) {
                $this->envFile ??= $this->tempFile();
                $script['env_file'] = $this->envFile;
                $script['env'] = $this->envNames;
            }
        }

        // A file, not an argument: scripts can pass Windows' 32K command-line limit.
        $scriptFile = $this->tempFile();
        $this->scriptFiles[] = $scriptFile;
        file_put_contents($scriptFile, (string) json_encode($script));

        $process = $this->newProcess([
            PHP_BINARY,
            self::FAKE_ENGINE,
            $scriptFile,
            ...$arguments,
        ]);
        if (! in_array('--version', $arguments, true)) {
            $this->lastProcess = $process;
        }

        return $process;
    }

    /**
     * Builds the fake engine's process; tests override it to use a Process subclass.
     *
     * @param list<string> $command
     */
    protected function newProcess(array $command): Process
    {
        return new Process($command);
    }

    private function tempFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'vt-fake-engine-');
        if ($file === false) {
            throw new \RuntimeException('Could not create a temp file for the fake engine');
        }

        return $file;
    }
}
