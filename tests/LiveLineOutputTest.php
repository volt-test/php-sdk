<?php

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\LiveRun;
use Tests\Support\LocalServer;

/**
 * What a run writes to stderr when that is a file or a pipe. There is no line in a PHPUnit process, so
 * each test runs a script of its own, on the fake engine.
 */
class LiveLineOutputTest extends TestCase
{
    private const LINE = "Checkout: 0s of 1m\n";

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/volt-test-live-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testALongTestSaysOnStderrThatItRuns(): void
    {
        $process = $this->runScript('LiveRun::test(60, [["sleep_ms" => 600]])->run();');

        $this->assertSame(self::LINE, $process->getErrorOutput());
        $this->assertSame(self::text(), $process->getOutput());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function silent(): array
    {
        return [
            'a short test' => ['LiveRun::test(29, [["sleep_ms" => 600]])->run();', true],
            'printResult: false' => ['LiveRun::test(60, [["sleep_ms" => 600]])->run(printResult: false);', false],
            'onProgress' => ['LiveRun::test(60, [["sleep_ms" => 600]])->run(fn () => null);', true],
            'the flag of this suite' => ['VoltTest\Result\ResultPrinter::$muted = true; LiveRun::test(60, [["sleep_ms" => 600]])->run();', false],
        ];
    }

    #[DataProvider('silent')]
    public function testNothingOnStderr(string $code, bool $printsResult): void
    {
        $process = $this->runScript($code);

        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame($printsResult ? self::text() : '', $process->getOutput());
    }

    public function testAWebRequestHasNoLine(): void
    {
        $server = new LocalServer(__DIR__ . '/fixtures/web-run.php');
        $server->start();

        try {
            $this->assertSame('Passed', file_get_contents($server->url() . '/live'));
            // The server's own stdout and stderr go there.
            $this->assertStringNotContainsString('Checkout', (string) file_get_contents((string) $server->logFile()));
        } finally {
            $server->stop();
        }
    }

    public function testAPhpunitTestHasNoLine(): void
    {
        file_put_contents($this->dir . '/InnerTest.php', <<<'PHP'
            <?php
            use PHPUnit\Framework\Attributes\RunInSeparateProcess;
            use Tests\Support\LiveRun;

            final class InnerTest extends PHPUnit\Framework\TestCase
            {
                public function testHere(): void
                {
                    $this->assertTrue(LiveRun::test(60, [['sleep_ms' => 600]])->run()->passed());
                }

                #[RunInSeparateProcess]
                public function testInAProcessOfItsOwn(): void
                {
                    $this->assertTrue(LiveRun::test(60, [['sleep_ms' => 600]])->run()->passed());
                }
            }
            PHP);
        $process = new Process([
            PHP_BINARY,
            dirname(__DIR__) . '/vendor/bin/phpunit',
            '--no-configuration',
            '--do-not-cache-result',
            '--bootstrap', dirname(__DIR__) . '/vendor/autoload.php',
            $this->dir . '/InnerTest.php',
        ], $this->dir);
        $process->run();

        $output = $process->getOutput() . $process->getErrorOutput();
        $this->assertStringContainsString('OK (2 tests, 2 assertions)', $output);
        $this->assertStringNotContainsString(trim(self::LINE), $output);
    }

    public function testARunThatFailsLeavesItsExceptionAsItWas(): void
    {
        $code = 'try { LiveRun::test(60, [["sleep_ms" => 600], ["stderr" => "Error: no\n"]], 2)->run(); } catch (VoltTest\Exceptions\EngineException $e) { echo $e->getMessage(); }';
        $process = $this->runScript($code);

        $this->assertSame(self::LINE, $process->getErrorOutput());
        $this->assertSame('The engine could not run the test: Error: no', $process->getOutput());
    }

    // --- a cloud run ---

    private const CLOUD_STEPS = '[["stderr" => LiveRun::log("run 7f3c2a9e is provisioning")], ["sleep_ms" => 600]]';

    public function testTheWaitForACloudRunSaysOnStderrWhereItIs(): void
    {
        $process = $this->runScript('LiveRun::cloud(' . self::CLOUD_STEPS . ')->wait();');

        $this->assertSame("Checkout: servers are starting, see https://volt-test.com/runs/7f3c2a9e-4b1d-4e8a-9c2f-1a2b3c4d5e6f\n", $process->getErrorOutput());
        $this->assertStringStartsWith("\nCheckout: Passed\n", $process->getOutput());
    }

    public function testOnlyAWaitThatPrintsSaysSomething(): void
    {
        $process = $this->runScript('$run = LiveRun::cloud(' . self::CLOUD_STEPS . '); $run->wait(printResult: false); $run->result();');

        $this->assertSame('', $process->getOutput() . $process->getErrorOutput());
    }

    public function testAStatusSaysNothing(): void
    {
        $process = $this->runScript('echo LiveRun::cloud(' . self::CLOUD_STEPS . ', "status-running.json")->status();');

        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame('running', $process->getOutput());
    }

    // --- a stderr that can't be written to ---

    public function testAFullPipeDoesNotHoldUpTheRun(): void
    {
        [$process, $pipes] = $this->startWithFullStderr();

        try {
            $this->assertSame([true, true], $this->report(10));
        } finally {
            proc_terminate($process, 9);
            fclose($pipes[2]);
            proc_close($process);
        }
        $this->assertSame(self::text(), file_get_contents($this->dir . '/stdout'));
    }

    public function testAPipeThatIsReadLateStillGetsTheLine(): void
    {
        [$process, $pipes] = $this->startWithFullStderr();
        $this->waitFor($this->dir . '/full', 10);
        usleep(600_000);

        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process));
        $this->assertSame([true, true], $this->report());
        $this->assertMatchesRegularExpression('~\Ax+Checkout: \ds of 1m\n\z~', (string) $stderr);
    }

    public function testAReaderThatIsGoneDoesNotStopTheScript(): void
    {
        $script = $this->script(<<<'PHP'
            set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message));
            fgets(STDIN);
            $passed = LiveRun::test(60, [['sleep_ms' => 600]])->run()->passed();
            file_put_contents($report, json_encode($passed));
            PHP);
        $process = proc_open([PHP_BINARY, $script], [['pipe', 'r'], ['file', $this->dir . '/stdout', 'w'], ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[2]);
        fwrite($pipes[0], "go\n");
        fclose($pipes[0]);

        $this->assertSame(0, proc_close($process));
        $this->assertTrue($this->report());
        $this->assertSame(self::text(), file_get_contents($this->dir . '/stdout'));
    }

    public function testAScriptStartedWithoutStderr(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Needs a POSIX shell to start PHP with a closed stderr');
        }
        // A file opened now can get the number that stderr had.
        $process = $this->runScript(
            '$file = fopen($dir . "/other", "w"); LiveRun::test(60, [["sleep_ms" => 600]])->run();',
            ['/bin/sh', '-c', 'exec "$@" 2>&-', 'sh', PHP_BINARY]
        );

        $this->assertSame(self::text(), $process->getOutput());
        $this->assertSame('', file_get_contents($this->dir . '/other'));
    }

    public function testAFileOpenedAfterStderrWasClosedGetsNoLine(): void
    {
        $process = $this->runScript('fclose(STDERR); $file = fopen($dir . "/other", "w"); LiveRun::test(60, [["sleep_ms" => 600]])->run();');

        $this->assertSame(self::text(), $process->getOutput());
        $this->assertSame('', file_get_contents($this->dir . '/other'));
    }

    // --- events the line can't read ---

    public function testOddEventsChangeNothingButTheLine(): void
    {
        $process = $this->runScript(<<<'PHP'
            set_error_handler(static fn (int $level, string $message): never => throw new ErrorException($message));
            $odd = ['active_virtual_users' => ['x'], 'failed_requests' => new stdClass(), 'requests_per_second' => 'x', 'window_start' => 5, 'phase' => []];
            LiveRun::test(60, [
                ['stderr' => LiveRun::event('window', $odd)],
                ['stderr' => LiveRun::event('started', ['load' => 'x'])],
                ['stderr' => LiveRun::event('aborting', ['reason' => [], 'grace_ms' => 'x'])],
                ['stderr' => LiveRun::event('log', ['message' => [1]])],
                ['stderr' => LiveRun::event('moon', [])],
                ['sleep_ms' => 600],
            ])->run();
            PHP);

        $this->assertSame(self::text(), $process->getOutput());
    }

    /**
     * With debug on, the engine's log holds what the app answers, and an answer can say anything.
     */
    public function testAnAnswerThatLooksLikeTheEngineIsNotRead(): void
    {
        $process = $this->runScript(<<<'PHP'
            LiveRun::test(20, [
                ['stderr' => LiveRun::log('=== Response ===')],
                ['stderr' => LiveRun::log('Running run_once scenario "x"')],
                ['stderr' => LiveRun::log('===================')],
                ['stderr' => LiveRun::event('started', ['load' => ['duration_ms' => 60000]])],
                ['sleep_ms' => 600],
            ])->http(debug: true)->run();
            PHP);

        $this->assertSame(self::LINE, $process->getErrorOutput());
    }

    // --- helpers ---

    /**
     * Runs the code to its end, with exit code 0. It has $dir, and $report for what it wants to tell.
     *
     * @param list<string> $command
     */
    private function runScript(string $code, array $command = [PHP_BINARY]): Process
    {
        $process = new Process([...$command, $this->script($code)], $this->dir);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return $process;
    }

    private function script(string $code): string
    {
        $script = $this->dir . '/script.php';
        file_put_contents($script, sprintf(
            "<?php\nuse Tests\\Support\\LiveRun;\nrequire %s;\n\$dir = %s;\n\$report = \$dir . '/report';\n%s\n",
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export($this->dir, true),
            $code
        ));

        return $script;
    }

    /**
     * Starts a run that takes 2 seconds, in a script whose stderr is a full pipe. It reports whether the
     * run passed and whether it took less than 6 seconds.
     *
     * @return array{resource, array<int, resource>} the process and its pipes
     */
    private function startWithFullStderr(): array
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows can\'t tell whether a pipe is full');
        }
        $script = $this->script(<<<'PHP'
            LiveRun::fillStderr();
            file_put_contents($dir . '/full', 'x');
            $started = microtime(true);
            $passed = LiveRun::test(60, [['sleep_ms' => 2000]])->run()->passed();
            file_put_contents($report, json_encode([$passed, microtime(true) - $started < 6]));
            PHP);
        $process = proc_open([PHP_BINARY, $script], [['file', '/dev/null', 'r'], ['file', $this->dir . '/stdout', 'w'], ['pipe', 'w']], $pipes);
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    private function report(float $timeout = 0): mixed
    {
        $this->waitFor($this->dir . '/report', $timeout);

        return json_decode((string) file_get_contents($this->dir . '/report'), true);
    }

    private function waitFor(string $file, float $timeout): void
    {
        $deadline = microtime(true) + $timeout;
        while ((! is_file($file) || filesize($file) === 0) && microtime(true) < $deadline) {
            usleep(20000);
            clearstatcache(true, $file);
        }
        $this->assertFileExists($file, 'The script did not get that far');
    }

    private static function text(): string
    {
        return "\n" . file_get_contents(LiveRun::TEXT) . "\n";
    }
}
