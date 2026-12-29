<?php

namespace Tests\Units\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\LocalServer;
use VoltTest\Result\ResultPrinter;

/**
 * Where run() prints its result. The suite itself is muted, so each test runs a script in a PHP
 * process of its own, on the fake engine. The script gets $test, and $report(...) writes what it
 * wants to tell to a file, because stdout is under test.
 */
class ResultPrinterTest extends TestCase
{
    private const RECORDED = __DIR__ . '/../files/result/printed/limit';

    private const COLORED = "\r\nCheckout: \e[1;31mFailed\e[0m\r\n";

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        // Real, because open_basedir compares resolved paths.
        $this->dir = realpath(sys_get_temp_dir()) . '/volt-test-print-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    public function testTheTextGoesToStdoutBetweenEmptyLines(): void
    {
        $process = $this->runScript('$result = $test->run(); $report($result->passed());');

        $this->assertSame("\n" . self::text() . "\n", $process->getOutput());
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame(false, $this->report());
    }

    public function testPrintResultFalsePrintsNothing(): void
    {
        $process = $this->runScript('$result = $test->run(printResult: false); $report($result->passed());');

        $this->assertSame('', $process->getOutput() . $process->getErrorOutput());
        $this->assertSame(false, $this->report());
    }

    public function testTheTextOfAStoppedRunComesBeforeItsException(): void
    {
        $process = $this->runScript(
            'try { $test->run(); } catch (VoltTest\Exceptions\RunStoppedException $e) { echo "stopped"; }',
            exitCode: 130
        );

        $this->assertSame("\n" . self::text() . "\nstopped", $process->getOutput());
    }

    public function testNothingIsPrintedWhenTheEngineCouldNotRunTheTest(): void
    {
        $process = $this->runScript('try { $test->run(); } catch (VoltTest\Exceptions\EngineException $e) { $report("thrown"); }', exitCode: 2);

        $this->assertSame('', $process->getOutput() . $process->getErrorOutput());
        $this->assertSame('thrown', $this->report());
    }

    public function testTheFlagOfThisSuitePrintsNothing(): void
    {
        $process = $this->runScript('VoltTest\Result\ResultPrinter::$muted = true; $test->run();');

        $this->assertSame('', $process->getOutput() . $process->getErrorOutput());
        $this->assertTrue(ResultPrinter::$muted, 'phpunit.xml does not load tests/bootstrap.php');
    }

    /**
     * PHPUnit marks a test that echoes as risky, and reads that from an output buffer.
     */
    public function testAnOutputBufferDoesNotCatchTheText(): void
    {
        $process = $this->runScript('ob_start(); $test->run(); $report(ob_get_clean());');

        $this->assertSame("\n" . self::text() . "\n", $process->getOutput());
        $this->assertSame('', $this->report());
    }

    // --- stdout that can't be written to ---

    /**
     * @return array<string, array{string}>
     */
    public static function errorHandlers(): array
    {
        return [
            'none' => ['null'],
            'one that throws' => ['static function (int $level, string $message) use ($report): never { $report($message); throw new ErrorException($message); }'],
        ];
    }

    #[DataProvider('errorHandlers')]
    public function testAClosedPipeDoesNotStopTheScript(string $handler): void
    {
        // As in "php test.php | head -1": the reader is gone before the result is there.
        $script = $this->script(<<<PHP
            set_error_handler({$handler});
            fgets(STDIN);
            \$passed = \$test->run()->passed();
            restore_error_handler();
            \$report(['passed' => \$passed]);
            PHP);
        $errors = $this->dir . '/errors';
        $process = proc_open([PHP_BINARY, $script], [['pipe', 'r'], ['pipe', 'w'], ['file', $errors, 'w']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[1]);
        fwrite($pipes[0], "go\n");
        fclose($pipes[0]);

        $this->assertSame(0, proc_close($process), (string) file_get_contents($errors));
        $this->assertSame('', file_get_contents($errors));
        $this->assertSame(['passed' => false], $this->report());
    }

    #[DataProvider('errorHandlers')]
    public function testAScriptStartedWithoutStdoutGetsItsResult(string $handler): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Needs a POSIX shell to start PHP with a closed stdout');
        }
        $process = $this->runScript(
            "set_error_handler({$handler}); \$report(['passed' => \$test->run()->passed()]);",
            command: ['/bin/sh', '-c', 'exec "$@" >&-', 'sh', PHP_BINARY]
        );

        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame(['passed' => false], $this->report());
    }

    public function testAFileOpenedAfterStdoutWasClosedGetsNoText(): void
    {
        $file = $this->dir . '/other';
        $process = $this->runScript('fclose(STDOUT); $file = fopen(' . var_export($file, true) . ', "w"); $report($test->run()->passed());');

        $this->assertSame('', $process->getOutput() . $process->getErrorOutput());
        $this->assertSame('', file_get_contents($file));
        $this->assertSame(false, $this->report());
    }

    public function testOpenBasedirIsNoProblem(): void
    {
        // The temp folder too, for the fake engine's files. Not with -d: a ";" there starts a comment,
        // and Windows puts one between two folders.
        $allowed = dirname(__DIR__, 3) . PATH_SEPARATOR . dirname($this->dir);
        $process = $this->runScript(sprintf(
            'ini_set("open_basedir", %s); $report(["set" => ini_get("open_basedir"), "passed" => $test->run()->passed()]);',
            var_export($allowed, true)
        ));

        $this->assertSame("\n" . self::text() . "\n", $process->getOutput());
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame(['set' => $allowed, 'passed' => false], $this->report());
    }

    public function testAWebRequestPrintsNothing(): void
    {
        $server = new LocalServer(dirname(__DIR__, 2) . '/fixtures/web-run.php');
        $server->start();

        try {
            $this->assertSame('Failed', file_get_contents($server->url() . '/run'));
            // The server's own stdout goes there.
            $this->assertStringNotContainsString('Checkout', (string) file_get_contents((string) $server->logFile()));
        } finally {
            $server->stop();
        }
    }

    public function testTheErrorHandlerOfTheAppStays(): void
    {
        $this->runScript(<<<'PHP'
            $handler = static fn (): bool => false;
            set_error_handler($handler);
            $test->run();
            $report(Tests\Support\PhpHandlers::current()[0] === $handler);
            PHP);

        $this->assertSame(true, $this->report());
    }

    // --- colors ---

    /**
     * @return array<string, array{array<string, string|false>, bool}>
     */
    public static function terminals(): array
    {
        return [
            'a terminal' => [[], true],
            'NO_COLOR' => [['NO_COLOR' => '1'], false],
            'a dumb terminal' => [['TERM' => 'dumb'], false],
        ];
    }

    /**
     * @param array<string, string|false> $env
     */
    #[DataProvider('terminals')]
    public function testColorsInATerminal(array $env, bool $colored): void
    {
        if (! Process::isPtySupported()) {
            $this->markTestSkipped('This PHP can\'t give a process a terminal');
        }
        $process = new Process([PHP_BINARY, $this->script('$test->run();')], env: $env + ['NO_COLOR' => false, 'TERM' => 'xterm']);
        $process->setPty(true);
        $process->run();

        $output = $process->getOutput();
        $this->assertStringContainsString('Response time', $output);
        $colored
            ? $this->assertStringContainsString(self::COLORED, $output)
            : $this->assertStringNotContainsString("\e", $output);
    }

    public function testWhenThereAreColors(): void
    {
        $this->assertTrue(ResultPrinter::hasColors(true, '', 'xterm-256color', 'Linux'));
        $this->assertTrue(ResultPrinter::hasColors(true, '', '', 'Darwin'));
        $this->assertFalse(ResultPrinter::hasColors(false, '', 'xterm', 'Linux'), 'a file or a pipe');
        $this->assertFalse(ResultPrinter::hasColors(true, '0', 'xterm', 'Linux'), 'NO_COLOR');
        $this->assertFalse(ResultPrinter::hasColors(true, '', 'dumb', 'Linux'), 'TERM=dumb');
        $this->assertFalse(ResultPrinter::hasColors(true, '', 'xterm', 'Windows'), 'Windows');
    }

    // --- helpers ---

    /**
     * Runs the code to its end, with exit code 0. The engine gives the recorded result.
     *
     * @param list<string> $command
     */
    private function runScript(string $code, int $exitCode = 1, array $command = [PHP_BINARY]): Process
    {
        $process = new Process([...$command, $this->script($code, $exitCode)], $this->dir);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return $process;
    }

    private function script(string $code, int $exitCode = 1): string
    {
        $script = $this->dir . '/script.php';
        file_put_contents($script, sprintf(
            "<?php\nrequire %s;\n\$test = Tests\\Support\\FakeRun::test(file_get_contents(%s), %d);\n"
                . "\$report = static fn (mixed \$value) => file_put_contents(%s, json_encode(\$value));\n%s\n",
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export(self::RECORDED . '.json', true),
            $exitCode,
            var_export($this->dir . '/report', true),
            $code
        ));

        return $script;
    }

    private function report(): mixed
    {
        $this->assertFileExists($this->dir . '/report', 'The script did not get to its report');

        return json_decode((string) file_get_contents($this->dir . '/report'), true);
    }

    private static function text(): string
    {
        return (string) file_get_contents(self::RECORDED . '.txt');
    }
}
