<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\TestableProcessManager;
use Tests\Units\Cloud\CloudTestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\UnsupportedByEngineException;
use VoltTest\Platform;

/**
 * An engine that completes the version check but can't run 2.0 definitions, and the engine
 * failures that stay a plain ConfigException. The real version check runs in each.
 */
class UnsupportedEngineTest extends CloudTestCase
{
    private const FIX = ' SDK 2.x needs the final 2.0 engine or a newer one. If Engine::at() names this one, point it at one that works '
        . 'or leave engine() out, so the SDK finds or installs one. Otherwise the SDK installed it: delete the file and run your script again.';

    private ?string $file = null;

    protected function tearDown(): void
    {
        if ($this->file !== null) {
            unlink($this->file);
        }
        parent::tearDown();
    }

    /**
     * The exit code, stdout and stderr of --version --json, and how the message goes on after the path.
     *
     * @return array<string, array{int, string, string, string}>
     */
    public static function unsupportedEngines(): array
    {
        return [
            // What the 1.2.2 engine writes.
            '1.x, without --json' => [
                2,
                '',
                "flag provided but not defined: -json\nUsage of /usr/local/bin/volt-test:\n"
                . "  -status string\n    \tGet the status of the test ID\n  -version\n    \tPrint the version of the test engine\n",
                'exited with code 2 on --version --json (flag provided but not defined: -json).',
            ],
            'schema version 1 only' => [
                0,
                '{"engine_version":"1.9.0","protocol_version":3,"supported_schema_versions":["1"]}' . "\n",
                '',
                '(version 1.9.0) supports schema versions 1, not 2.0.',
            ],
            'no supported_schema_versions' => [
                0,
                '{"engine_version":"1.9.0","protocol_version":3}' . "\n",
                '',
                '(version 1.9.0) supports schema versions none, not 2.0.',
            ],
            'not JSON' => [
                0,
                "Volt-Test Engine Version:  1.2.2\n",
                '',
                'answered --version --json with "Volt-Test Engine Version:  1.2.2", not a version report.',
            ],
            'no output' => [
                0,
                '',
                '',
                'answered --version --json with "no output", not a version report.',
            ],
        ];
    }

    #[DataProvider('unsupportedEngines')]
    public function testRunRefusesTheEngineBeforeTheRun(int $exit, string $stdout, string $stderr, string $problem): void
    {
        $manager = self::answering($exit, $stdout, $stderr);
        $test = $this->test($manager);

        $this->assertUnsupported($problem, $manager, static fn () => $test->run());
    }

    #[DataProvider('unsupportedEngines')]
    public function testDispatchRefusesTheEngineBeforeTheSubmit(int $exit, string $stdout, string $stderr, string $problem): void
    {
        $manager = self::answering($exit, $stdout, $stderr);
        $client = $this->test($manager)->cloud(self::KEY);
        $this->assertSame(0, $manager->engineVersionReads(), 'cloud() asked the engine for its version');

        $this->assertUnsupported($problem, $manager, static fn () => $client->dispatch());
    }

    public function testStatusAndWaitRefuseTheEngine(): void
    {
        [$exit, $stdout, $stderr, $problem] = self::unsupportedEngines()['1.x, without --json'];

        $manager = self::answering($exit, $stdout, $stderr);
        $run = $this->cloudRun($manager);
        $this->assertUnsupported($problem, $manager, static fn () => $run->status());
        $this->assertUnsupported($problem, $manager, static fn () => $run->wait());
    }

    public function testTheOldestVersionIsTheOneTheSdkInstalls(): void
    {
        $pin = Platform::getCurrentVersion();
        $this->assertSame((new \ReflectionClassConstant(Platform::class, 'ENGINE_CURRENT_VERSION'))->getValue(), $pin);

        try {
            $this->test(self::answering(0, '', ''))->run();
            $this->fail('An engine that can\'t run 2.0 definitions was used');
        } catch (UnsupportedByEngineException $e) {
            $this->assertStringEndsWith(' The oldest engine version that works is ' . $pin . '.', $e->getMessage());
        }

        // The code that builds the message takes the version from the pin.
        $src = dirname(__DIR__, 2) . '/src';
        $exceptions = glob($src . '/Exceptions/*.php');
        $this->assertNotFalse($exceptions);
        $this->assertNotEmpty($exceptions);
        foreach ([$src . '/ProcessManager.php', ...$exceptions] as $file) {
            $this->assertSame(0, substr_count((string) file_get_contents($file), ltrim($pin, 'v')), basename($file) . ' has the engine version written in it');
        }
    }

    // --- failures that say nothing about what the engine supports ---

    public function testAnEngineThatDoesNotAnswerIsAPlainConfigException(): void
    {
        $manager = new class (PHP_BINARY) extends TestableProcessManager {
            protected float $engineVersionTimeout = 0.5;

            protected function newProcess(array $command): Process
            {
                return new Process([PHP_BINARY, '-r', 'sleep(30);']);
            }
        };
        $manager->useFakeEngineForVersion();

        $this->assertPlainConfigException(
            'The engine at ' . PHP_BINARY . ' did not answer --version --json within 0.5 s.' . self::FIX,
            $manager
        );
    }

    public function testAnEngineThatCannotBeStartedIsAPlainConfigException(): void
    {
        $manager = new class (PHP_BINARY) extends TestableProcessManager {
            protected function newProcess(array $command): Process
            {
                return new Process($command, '/nonexistent/directory');
            }
        };
        $manager->useFakeEngineForVersion();

        $this->assertPlainConfigException('Could not start the engine at ' . PHP_BINARY . ' to check its version.', $manager);
    }

    public function testAMissingEngineIsAPlainConfigException(): void
    {
        $manager = new TestableProcessManager('/nonexistent/volt-test');
        $manager->useFakeEngineForVersion();

        $this->assertPlainConfigException(self::notExecutable('/nonexistent/volt-test'), $manager);
    }

    public function testANonExecutableEngineIsAPlainConfigException(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows has no executable bit');
        }
        $this->file = (string) tempnam(sys_get_temp_dir(), 'vt-not-executable-');
        chmod($this->file, 0644);
        $manager = new TestableProcessManager($this->file);
        $manager->useFakeEngineForVersion();

        $this->assertPlainConfigException(self::notExecutable($this->file), $manager);
    }

    // --- helpers ---

    /**
     * An engine at PHP_BINARY that answers the version check with these, and would run any test.
     */
    private static function answering(int $exit, string $stdout, string $stderr): TestableProcessManager
    {
        $manager = new TestableProcessManager(PHP_BINARY);
        $manager->useFakeEngineForVersion();
        $manager->setMockEngineVersion($exit, $stdout, $stderr);

        return $manager;
    }

    /**
     * Caught as ConfigException, as code written before UnsupportedByEngineException does.
     *
     * @param \Closure(): mixed $call
     */
    private function assertUnsupported(string $problem, TestableProcessManager $manager, \Closure $call): void
    {
        try {
            $call();
        } catch (ConfigException $e) {
            $this->assertSame(UnsupportedByEngineException::class, $e::class);
            $this->assertSame(
                'The engine at ' . PHP_BINARY . ' ' . $problem . self::FIX . self::oldestVersion(),
                $e->getMessage()
            );
            $this->assertNothingRan($manager);

            return;
        }
        $this->fail('An engine that can\'t run 2.0 definitions was used');
    }

    /**
     * For run() and dispatch(): exactly ConfigException, with exactly this message.
     */
    private function assertPlainConfigException(string $message, TestableProcessManager $manager): void
    {
        $test = $this->test($manager);
        $client = $test->cloud(self::KEY);

        foreach ([static fn () => $test->run(), static fn () => $client->dispatch()] as $call) {
            try {
                $call();
                $this->fail('An engine that failed the version check was used');
            } catch (ConfigException $e) {
                $this->assertSame([ConfigException::class, $message], [$e::class, $e->getMessage()]);
            }
            $this->assertNothingRan($manager);
        }
    }

    private function assertNothingRan(TestableProcessManager $manager): void
    {
        $this->assertFalse($manager->wasProcessStarted());
        $this->assertSame('', $manager->getWrittenInput());
    }

    private static function notExecutable(string $path): string
    {
        return 'VoltTest engine binary not found or not executable at ' . $path . '. If Engine::at() names it, correct the path or make the file executable, '
            . 'or leave engine() out, so the SDK finds or installs one. Otherwise the SDK installed it: delete the file and run your script again.';
    }
}
