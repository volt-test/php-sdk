<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Engine;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\ProcessManager;
use VoltTest\TestableProcessManager;
use VoltTest\TestResult;
use VoltTest\VoltTest;

/**
 * How the SDK starts the engine: the version check, the process environment, a refused
 * definition and the cloud refusal.
 */
class EngineProcessTest extends TestCase
{
    private const VERSION_2_0 = '{"engine_version":"2.0.0-preview.1","protocol_version":2,"supported_schema_versions":["1","2.0"]}';

    private const SUMMARY = "Test Metrics Summary:\n===================\nDuration:     1s\nTotal Reqs:   12\n"
        . "Success Rate: 50.00%\nReq/sec:      12.00\nSuccess Requests: 6\nFailed Requests: 6\n";

    /** @var list<string> */
    private array $tempPaths = [];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        foreach (array_reverse($this->tempPaths) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- version check, through the test double ---

    public function testVersionCheckPassesForA20Engine(): void
    {
        $processManager = new TestableProcessManager('/opt/volt-test');
        $processManager->setMockOutput('done');

        $this->assertSame('done', $processManager->execute([], false));
    }

    public function testVersionCheckRefusesAnEngineWithoutJsonVersion(): void
    {
        $processManager = new TestableProcessManager('/opt/volt-test');
        $processManager->setMockEngineVersion(2, "flag provided but not defined: -json\nUsage of /opt/volt-test:\n  -status string\n");

        $message = $this->versionCheckError($processManager);

        $this->assertStringContainsString('/opt/volt-test', $message);
        $this->assertStringContainsString('flag provided but not defined: -json', $message);
        $this->assertStringNotContainsString('Usage of', $message);
        $this->assertFalse($processManager->wasProcessStarted());
    }

    public function testVersionCheckRefusesAnEngineWithout20(): void
    {
        $processManager = new TestableProcessManager('/opt/volt-test');
        $processManager->setMockEngineVersion(0, '{"engine_version":"2.0.0-preview.1","protocol_version":2,"supported_schema_versions":["1"]}');

        $message = $this->versionCheckError($processManager);

        $this->assertStringContainsString('2.0.0-preview.1', $message);
        $this->assertStringContainsString('supports schema versions 1', $message);
        $this->assertFalse($processManager->wasProcessStarted());
    }

    public function testVersionCheckRefusesOutputThatIsNotAJsonObject(): void
    {
        $processManager = new TestableProcessManager('/opt/volt-test');
        $processManager->setMockEngineVersion(0, "Volt-Test Engine Version:  1.2.2\n");

        $message = $this->versionCheckError($processManager);

        $this->assertStringContainsString('Volt-Test Engine Version:  1.2.2', $message);
        $this->assertFalse($processManager->wasProcessStarted());
    }

    public function testVersionCheckMessageHasNoControlCharacters(): void
    {
        $processManager = new TestableProcessManager('/opt/volt-test');
        $processManager->setMockEngineVersion(1, "\e[31mbad\e[0m\x07 " . str_repeat('x', 500));

        $message = $this->versionCheckError($processManager);

        $this->assertDoesNotMatchRegularExpression('/[\x00-\x09\x0B-\x1F\x7F]/', $message);
        $this->assertLessThan(800, strlen($message));
    }

    public function testVersionCheckRunsOncePerProcessManager(): void
    {
        $processManager = new TestableProcessManager('/opt/volt-test');

        $processManager->execute([], false);
        $processManager->execute([], false);

        $this->assertSame(1, $processManager->engineVersionReads());
    }

    // --- version check, on real processes ---

    public function testMissingEngineIsReported(): void
    {
        $this->skipOnWindows();
        $path = sys_get_temp_dir() . '/vt-missing-' . bin2hex(random_bytes(4)) . '/volt-test';

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('engine binary not found or not executable at ' . $path);

        (new ProcessManager($path))->execute([], false);
    }

    public function testNonExecutableEngineIsReported(): void
    {
        $this->skipOnWindows();
        $path = $this->tempDir() . '/volt-test';
        file_put_contents($path, "#!/bin/sh\nexit 0\n");
        chmod($path, 0644);
        $this->tempPaths[] = $path;

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('engine binary not found or not executable at ' . $path);

        (new ProcessManager($path))->execute([], false);
    }

    public function testEngineThatHangsOnVersionIsStopped(): void
    {
        $this->skipOnWindows();
        $script = $this->tempDir() . '/engine';
        file_put_contents($script, "#!/bin/sh\nexec sleep 30\n");
        chmod($script, 0755);
        $this->tempPaths[] = $script;
        $processManager = new class ($script) extends ProcessManager {
            protected float $engineVersionTimeout = 1.0;
        };

        $started = microtime(true);

        try {
            $processManager->execute([], false);
            $this->fail('execute() ran an engine that never answered --version');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('did not answer --version --json within 1 s', $e->getMessage());
            $this->assertStringContainsString($script, $e->getMessage());
        }

        $this->assertLessThan(5.0, microtime(true) - $started);
    }

    public function testEngineGetsThePreviewVariableAndTheInheritedEnvironment(): void
    {
        $this->skipOnWindows();
        $this->setEnv('VOLTTEST_SCHEMA_PREVIEW', 'bogus');
        $this->setEnv('VOLTTEST_PASSTHRU', 'x');
        $script = $this->script(
            "cat > /dev/null\n"
            . "printf 'preview=%s passthru=%s\\n' \"\$VOLTTEST_SCHEMA_PREVIEW\" \"\$VOLTTEST_PASSTHRU\"\n"
        );

        $output = (new ProcessManager($script))->execute([], false);

        $this->assertSame("preview=2.0 passthru=x\n", $output);
    }

    public function testEngineGetsAnEmptyValuedVariable(): void
    {
        $this->skipOnWindows();
        // The engine counts a set-but-empty VOLT_TEST_ENV_* as set, so it must still arrive.
        $this->setEnv('VOLT_TEST_ENV_EMPTY', '');
        $script = $this->script("cat > /dev/null\necho \"empty=\${VOLT_TEST_ENV_EMPTY+set}\"\n");

        $this->assertSame("empty=set\n", (new ProcessManager($script))->execute([], false));
    }

    public function testPreviewVariableIsRestoredAfterTheRun(): void
    {
        $this->skipOnWindows();
        $script = $this->script("cat > /dev/null\necho ran\n");

        $this->setEnv('VOLTTEST_SCHEMA_PREVIEW', 'bogus');
        (new ProcessManager($script))->execute([], false);
        $this->assertSame('bogus', getenv('VOLTTEST_SCHEMA_PREVIEW', true));

        putenv('VOLTTEST_SCHEMA_PREVIEW');
        (new ProcessManager($script))->execute([], false);
        $this->assertFalse(getenv('VOLTTEST_SCHEMA_PREVIEW', true));
    }

    public function testVersionCheckSeesThePreviewVariable(): void
    {
        $this->skipOnWindows();
        $this->setEnv('VOLTTEST_SCHEMA_PREVIEW', 'bogus');
        // Answers like the preview engine: 2.0 only with VOLTTEST_SCHEMA_PREVIEW=2.0.
        $script = $this->tempDir() . '/engine';
        file_put_contents($script, "#!/bin/sh\n"
            . "if [ \"\$1\" = '--version' ]; then\n"
            . "  if [ \"\$VOLTTEST_SCHEMA_PREVIEW\" = '2.0' ]; then echo '" . self::VERSION_2_0 . "';"
            . " else echo '{\"supported_schema_versions\":[\"1\"]}'; fi\n"
            . "  exit 0\n"
            . "fi\n"
            . "cat > /dev/null\necho ran\n");
        chmod($script, 0755);
        $this->tempPaths[] = $script;

        $this->assertSame("ran\n", (new ProcessManager($script))->execute([], false));
    }

    // --- a definition the engine refuses ---

    public function testRefusedDefinitionThrowsWithTheEngineMessage(): void
    {
        $this->skipOnWindows();
        $script = $this->script(
            "cat > /dev/null\n"
            . "printf '\\rPreparing Test...   0%% |   | (0/4)\\r\\033[K\\rRunning test  50%% |##  |' >&2\n"
            . "echo 'Error: test definition: unknown fields for schema_version \"2.0\": scenarios[0].steps[0].validate' >&2\n"
            . "exit 2\n"
        );

        try {
            (new ProcessManager($script))->execute([], false);
            $this->fail('execute() returned after the engine refused the definition');
        } catch (VoltTestException $e) {
            $this->assertSame(
                'The engine could not run the test: Error: test definition: unknown fields for schema_version "2.0": scenarios[0].steps[0].validate',
                $e->getMessage()
            );
        }
    }

    public function testEngineErrorAfterProgressKeepsOnlyTheLogLine(): void
    {
        $this->skipOnWindows();
        $script = $this->script(
            "cat > /dev/null\n"
            . "printf '\\rRunning test  50%% |##  | [1s:1s]2026/12/17 16:35:29 Error starting test: boom\\n' >&2\n"
            . "exit 2\n"
        );

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('The engine could not run the test: 2026/12/17 16:35:29 Error starting test: boom');

        (new ProcessManager($script))->execute([], false);
    }

    public function testRefusedDefinitionThroughTheTestDouble(): void
    {
        $processManager = new TestableProcessManager('/opt/volt-test');
        $processManager->setMockStderr("Error: test definition: scenarios[0].name: required\n");
        $processManager->setMockExitCode(2);

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Error: test definition: scenarios[0].name: required');

        $processManager->execute([], false);
    }

    public function testFailedRunStillReturnsItsResult(): void
    {
        $this->skipOnWindows();
        $script = $this->script(
            "cat > /dev/null\n"
            . 'printf ' . escapeshellarg(str_replace('%', '%%', self::SUMMARY)) . "\n"
            . "echo 'check failed' >&2\n"
            . "exit 1\n"
        );
        $test = VoltTest::create('T')->engine(Engine::at($script));
        $test->scenario('Browse')->step('Home')->get('https://example.com/')->checkStatus(200, name: 'ok');

        ob_start();
        $result = $test->run();
        ob_end_clean();

        $this->assertInstanceOf(TestResult::class, $result);
        $this->assertSame(12, $result->getTotalRequests());
    }

    // --- cloud ---

    public function testCloudRunIsRefusedBeforeAnyProcessStarts(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("Cloud runs aren't available in SDK 2.x yet");

        (new ProcessManager('/nonexistent/volt-test'))->executeCloud([]);
    }

    public function testCloudRunFromTheBuilderIsRefused(): void
    {
        $test = VoltTest::create('T')->engine(Engine::at('/nonexistent/volt-test'))->cloud('vt_key');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("Cloud runs aren't available in SDK 2.x yet");

        $test->run();
    }

    // --- helpers ---

    private function versionCheckError(TestableProcessManager $processManager): string
    {
        try {
            $processManager->execute([], false);
        } catch (ConfigException $e) {
            $message = $e->getMessage();
            $this->assertStringContainsString('SDK 2.x needs the 2.0 preview engine', $message);
            $this->assertStringContainsString('composer install', $message);
            $this->assertStringContainsString('Engine::at()', $message);

            return $message;
        }

        $this->fail('execute() ran an engine that failed the version check');
    }

    /**
     * An executable sh script that answers --version --json like a 2.0 engine and otherwise
     * runs $body.
     */
    private function script(string $body): string
    {
        $path = $this->tempDir() . '/engine';
        file_put_contents(
            $path,
            "#!/bin/sh\nif [ \"\$1\" = '--version' ]; then echo '" . self::VERSION_2_0 . "'; exit 0; fi\n" . $body
        );
        chmod($path, 0755);
        $this->tempPaths[] = $path;

        return $path;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/vt-process-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->tempPaths[] = $dir;

        return $dir;
    }

    private function setEnv(string $name, string $value): void
    {
        if (! array_key_exists($name, $this->savedEnv)) {
            $this->savedEnv[$name] = getenv($name);
        }
        putenv($name . '=' . $value);
    }

    private function skipOnWindows(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Uses a POSIX sh script as the engine.');
        }
    }
}
