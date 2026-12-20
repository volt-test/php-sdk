<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\TestableProcessManager;
use VoltTest\Engine;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\ProcessManager;
use VoltTest\Result\Result;
use VoltTest\VoltTest;

/**
 * How the SDK starts the engine: the version check, the process environment, a refused
 * definition and the cloud refusal.
 */
class EngineProcessTest extends TestCase
{
    private const VERSION_2_0 = '{"engine_version":"2.0.0-preview.1","protocol_version":2,"supported_schema_versions":["1","2.0"]}';

    private const VERSION_1_ONLY = '{"engine_version":"2.0.0-preview.1","protocol_version":2,"supported_schema_versions":["1"]}';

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

        $this->assertTrue($processManager->execute([])->passed());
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
        $processManager->setMockEngineVersion(0, self::VERSION_1_ONLY);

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

        $processManager->execute([]);
        $processManager->execute([]);

        $this->assertSame(1, $processManager->engineVersionReads());
    }

    // --- version check, on real processes ---

    public function testVersionCheckRunsTheEngineThroughProcess(): void
    {
        $processManager = new TestableProcessManager(PHP_BINARY);
        $processManager->useFakeEngineForVersion();

        $this->assertTrue($processManager->execute([])->passed());
        $this->assertSame(1, $processManager->engineVersionReads());
    }

    public function testVersionAnswerOver64KiBIsCutAndRefused(): void
    {
        $processManager = new TestableProcessManager(PHP_BINARY);
        $processManager->useFakeEngineForVersion();
        $processManager->setMockEngineVersion(0, str_repeat(' ', 70000) . self::VERSION_2_0 . "\n");

        $message = $this->versionCheckError($processManager);

        $this->assertStringContainsString('answered --version --json with "no output", not a version report', $message);
        $this->assertFalse($processManager->wasProcessStarted());
    }

    public function testVersionAnswerReadWhileReadingStderrIsKept(): void
    {
        // Reading stderr also reads stdout into Process's buffer; here the whole answer lands there.
        $processManager = new class (PHP_BINARY) extends TestableProcessManager {
            protected function newProcess(array $command): Process
            {
                if (! in_array('--version', $command, true)) {
                    return parent::newProcess($command);
                }

                return new class ($command) extends Process {
                    private bool $waited = false;

                    public function getIncrementalErrorOutput(): string
                    {
                        $deadline = microtime(true) + 5.0;
                        while (! $this->waited && $this->isRunning() && microtime(true) < $deadline) {
                            usleep(5000);
                        }
                        $this->waited = true;

                        return parent::getIncrementalErrorOutput();
                    }
                };
            }
        };
        $processManager->useFakeEngineForVersion();

        $this->assertTrue($processManager->execute([])->passed());
        $this->assertSame(1, $processManager->engineVersionReads());
    }

    public function testFromJsonTestOnAnEngineWithout20FailsBeforeTheRun(): void
    {
        $test = VoltTest::fromJson(
            '{"schema_version":"2.0","name":"Imported","virtual_users":1,"duration":"1s","scenarios":[{"name":"S","steps":[{"name":"Home","request":{"method":"GET","url":"https://example.com/"}}]}]}'
        );
        $processManager = new TestableProcessManager(PHP_BINARY);
        $processManager->useFakeEngineForVersion();
        $processManager->setMockEngineVersion(0, self::VERSION_1_ONLY);
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        try {
            $test->run();
            $this->fail('run() started an engine that only supports schema version 1');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('(version 2.0.0-preview.1) supports schema versions 1, not 2.0', $e->getMessage());
            $this->assertStringContainsString('SDK 2.x needs the 2.0 preview engine', $e->getMessage());
        }
        $this->assertSame(1, $processManager->engineVersionReads());
        $this->assertFalse($processManager->wasProcessStarted());
    }

    public function testMissingEngineIsReported(): void
    {
        $path = sys_get_temp_dir() . '/vt-missing-' . bin2hex(random_bytes(4)) . '/volt-test';

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('engine binary not found or not executable at ' . $path);

        (new ProcessManager($path))->execute([]);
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

        (new ProcessManager($path))->execute([]);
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
            $processManager->execute([]);
            $this->fail('execute() ran an engine that never answered --version');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('did not answer --version --json within 1 s', $e->getMessage());
            $this->assertStringContainsString($script, $e->getMessage());
        }

        $this->assertLessThan(5.0, microtime(true) - $started);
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
            . "cat > /dev/null\necho '{\"passed\":true,\"status\":\"completed\"}'\n");
        chmod($script, 0755);
        $this->tempPaths[] = $script;

        $this->assertTrue((new ProcessManager($script))->execute([])->passed());
    }

    // --- the engine's environment ---

    public function testEngineGetsThePreviewVariableAndTheInheritedEnvironment(): void
    {
        $this->setEnv('VOLTTEST_SCHEMA_PREVIEW', 'bogus');
        $this->setEnv('VOLTTEST_PASSTHRU', 'x');
        $processManager = new TestableProcessManager();
        $processManager->reportEnv(['VOLTTEST_SCHEMA_PREVIEW', 'VOLTTEST_PASSTHRU', 'PATH']);

        $processManager->execute([]);

        $env = $processManager->reportedEnv();
        $this->assertSame('2.0', $env['VOLTTEST_SCHEMA_PREVIEW']);
        $this->assertSame('x', $env['VOLTTEST_PASSTHRU']);
        $this->assertSame(getenv('PATH'), $env['PATH']);
    }

    public function testVariablesSetWithPutenvAfterAnEarlierRunReachTheEngine(): void
    {
        // Symfony's default environment only has variables PHP started with.
        $processManager = new TestableProcessManager();
        $processManager->execute([]);
        $this->setEnv('VOLT_TEST_ENV_X', 'v');
        // The engine counts a set-but-empty VOLT_TEST_ENV_* as set, so it must still arrive.
        $this->setEnv('VOLT_TEST_ENV_Y', '');
        $processManager->reportEnv(['VOLT_TEST_ENV_X', 'VOLT_TEST_ENV_Y', 'VOLT_TEST_ENV_UNSET']);

        $processManager->execute([]);

        $expected = ['VOLT_TEST_ENV_X' => 'v', 'VOLT_TEST_ENV_Y' => '', 'VOLT_TEST_ENV_UNSET' => false];
        if (getenv('VOLT_TEST_ENV_Y') === false) {
            // Windows can't hold an empty variable: putenv('X=') removes it.
            $expected['VOLT_TEST_ENV_Y'] = false;
        }
        $this->assertSame($expected, $processManager->reportedEnv());
    }

    public function testRunLeavesThisProcessEnvironmentAlone(): void
    {
        $this->setEnv('VOLTTEST_SCHEMA_PREVIEW', 'bogus');
        (new TestableProcessManager())->execute([]);
        $this->assertSame('bogus', getenv('VOLTTEST_SCHEMA_PREVIEW', true));

        putenv('VOLTTEST_SCHEMA_PREVIEW');
        (new TestableProcessManager())->execute([]);
        $this->assertFalse(getenv('VOLTTEST_SCHEMA_PREVIEW', true));
    }

    // --- a definition the engine refuses ---

    public function testRefusedDefinitionThrowsWithTheEngineMessage(): void
    {
        $processManager = new TestableProcessManager();
        $processManager->setMockOutput('');
        $processManager->setMockStderr(
            '{"event":"log","time":"2026-12-19T14:29:33.996402Z","message":"Error: test definition: unknown field for schema_version \"2.0\": scenarios[0].steps[0].validate"}' . "\n"
        );
        $processManager->setMockExitCode(2);

        try {
            $processManager->execute([]);
            $this->fail('execute() returned after the engine refused the definition');
        } catch (EngineException $e) {
            $this->assertSame(
                'The engine could not run the test: Error: test definition: unknown field for schema_version "2.0": scenarios[0].steps[0].validate',
                $e->getMessage()
            );
            $this->assertSame(2, $e->exitCode());
            $this->assertNull($e->result());
        }
    }

    public function testFailedRunStillReturnsItsResult(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/')->checkStatus(200, name: 'ok');
        $processManager = new TestableProcessManager();
        $processManager->setMockOutput('{"passed":false,"status":"completed","summary":{"total_requests":12}}' . "\n");
        $processManager->setMockStderr("check failed\n");
        $processManager->setMockExitCode(1);
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertFalse($result->passed());
        $this->assertSame(['total_requests' => 12], $result->toArray()['summary']);
    }

    // --- the run payload ---

    public function testBuiltTestPayloadCarriesSchemaVersion20(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->assertSame('2.0', $this->runPayload($test)['schema_version']);
    }

    public function testImportedTestPayloadCarriesSchemaVersion20(): void
    {
        $test = VoltTest::fromJson(
            '{"schema_version":"2.0","name":"Imported","virtual_users":1,"duration":"1s","scenarios":[{"name":"S","steps":[{"name":"Home","request":{"method":"GET","url":"https://example.com/"}}]}]}'
        );

        $this->assertSame('2.0', $this->runPayload($test)['schema_version']);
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
            $processManager->execute([]);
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
     * @return array<array-key, mixed>
     */
    private function runPayload(VoltTest $test): array
    {
        $processManager = new TestableProcessManager();
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);
        $test->run();

        $payload = json_decode($processManager->getWrittenInput(), true);
        $this->assertIsArray($payload);

        return $payload;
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
