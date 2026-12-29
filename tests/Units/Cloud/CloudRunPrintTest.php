<?php

namespace Tests\Units\Cloud;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use VoltTest\Exceptions\CloudException;
use VoltTest\Exceptions\CloudTimeoutException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\RunFailedException;

/**
 * What wait() prints. The suite itself is muted, so each test runs a script in a PHP process of its
 * own, on the fake engine. The script gets $test, its $engine and a started $run, whose wait() reads
 * the document of the test. $report(...) writes what the script wants to tell to a file, because
 * stdout is under test.
 */
class CloudRunPrintTest extends CloudTestCase
{
    private const PASSED = <<<'TEXT'

        Checkout: Passed
          Errors         5x b
                         1x a
          Only counted   Zeta/login: check "is 200" failed 1 of 4 (75% passed)
          Requests       100 in 30.0s (50.0 per second), 2 failed (2%)
          Response time  p50 10ms, p95 30ms, max 250ms
          Iterations     12 finished, 1 cut off at the end (a request still waiting then is not counted), 2 not started (every virtual user was busy)
          Details        https://volt-test.com/runs/7f3c2a9e-4b1d-4e8a-9c2f-1a2b3c4d5e6f


        TEXT;

    private const LIMIT = <<<'TEXT'

        Checkout: Failed
          Why            p95 < 20 (actual 30ms)
          Errors         5x b
                         1x a
          Only counted   Zeta/login: check "is 200" failed 1 of 4 (75% passed)
          Requests       100 in 30.0s (50.0 per second), 2 failed (2%)
          Response time  p50 10ms, p95 30ms, max 250ms
          Iterations     12 finished, 1 cut off at the end (a request still waiting then is not counted), 2 not started (every virtual user was busy)
          Details        https://volt-test.com/runs/7f3c2a9e-4b1d-4e8a-9c2f-1a2b3c4d5e6f


        TEXT;

    private const STOPPED_EARLY = <<<'TEXT'

        Checkout: Failed
          Why            stopped early by a limit
          Errors         5x b
                         1x a
          Requests       100 in 30.0s (50.0 per second), 2 failed (2%)
          Response time  p50 10ms, p95 30ms, max 250ms
          Iterations     12 finished, 1 cut off at the end (a request still waiting then is not counted), 2 not started (every virtual user was busy)
          Details        https://volt-test.com/runs/7f3c2a9e-4b1d-4e8a-9c2f-1a2b3c4d5e6f


        TEXT;

    private const STOPPED = <<<'TEXT'

        Checkout: Failed
          Why            the test was stopped before its end
          Errors         5x b
                         1x a
          Requests       100 in 30.0s (50.0 per second), 2 failed (2%)
          Response time  p50 10ms, p95 30ms, max 250ms
          Iterations     12 finished, 1 cut off at the end (a request still waiting then is not counted), 2 not started (every virtual user was busy)
          Details        https://volt-test.com/runs/7f3c2a9e-4b1d-4e8a-9c2f-1a2b3c4d5e6f


        TEXT;

    private const NO_NUMBERS = <<<'TEXT'

        Checkout: Failed
          Why            the test was stopped before its end
          Requests       no numbers from the cloud, see the link
          Details        https://volt-test.com/runs/7f3c2a9e-4b1d-4e8a-9c2f-1a2b3c4d5e6f


        TEXT;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/volt-test-cloud-print-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function texts(): array
    {
        return [
            'passed' => ['document-completed-passed.json', 0, self::PASSED],
            'a limit' => ['document-threshold-failed.json', 1, self::LIMIT],
            'stopped early by a limit' => ['document-aborted.json', 1, self::STOPPED_EARLY],
            'stopped from the dashboard' => ['document-stopped-by-signal.json', 1, self::STOPPED],
            'no numbers' => ['document-stopped-elsewhere.json', 1, self::NO_NUMBERS],
        ];
    }

    #[DataProvider('texts')]
    public function testWaitPrintsTheResultAndTheLink(string $file, int $exitCode, string $text): void
    {
        $process = $this->runScript('$report($run->wait()->result()->passed());', self::fixture($file), $exitCode);

        $this->assertSame($text, $process->getOutput());
        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame($exitCode === 0, $this->report());
    }

    public function testPrintResultFalsePrintsNothing(): void
    {
        $process = $this->runScript('$report($run->wait(printResult: false)->result()->passed());');

        $this->assertSame('', $process->getOutput() . $process->getErrorOutput());
        $this->assertTrue($this->report());
    }

    public function testOnlyWaitPrints(): void
    {
        $process = $this->runScript(<<<'PHP'
            echo "started\n";
            $run->wait();
            echo "waited\n";
            $run->result();
            $engine->setMockOutput(file_get_contents($files . 'status-completed-passed.json'));
            echo $run->status();
            PHP);

        $this->assertSame("started\n" . self::PASSED . "waited\ncompleted", $process->getOutput());
    }

    public function testEachWaitPrintsItsResult(): void
    {
        $process = $this->runScript('$run->wait()->wait();');

        $this->assertSame(self::PASSED . self::PASSED, $process->getOutput());
    }

    public function testTheNameIsTheOneAtTheCloudCall(): void
    {
        $process = $this->runScript(<<<'PHP'
            $document = file_get_contents($files . 'document-completed-passed.json');
            $engine->setMockOutput(file_get_contents($files . 'receipt.json'));
            $client = $test->cloud('vt_key');
            $test->setName('Renamed');
            $run = $client->dispatch();
            $engine->setMockOutput($document);
            $run->wait();
            PHP);

        $this->assertSame(self::PASSED, $process->getOutput());
    }

    public function testTheTextOfAStoppedWaitComesBeforeItsException(): void
    {
        $process = $this->runScript(
            'try { $run->wait(); } catch (VoltTest\Exceptions\RunStoppedException $e) { echo $e->result()->status; }',
            self::fixture('document-stopped-by-signal.json'),
            130
        );

        $this->assertSame(self::STOPPED . 'stopped', $process->getOutput());
    }

    /**
     * @return array<string, array{string, int, class-string}>
     */
    public static function failures(): array
    {
        return [
            'failed without a verdict' => ['document-failed-no-verdict.json', 2, RunFailedException::class],
            'timeout' => ['error-wait-timeout.json', 2, CloudTimeoutException::class],
            'no results' => ['error-no-results.json', 2, CloudException::class],
            'a result and an engine error' => ['document-completed-passed.json', 3, EngineException::class],
        ];
    }

    #[DataProvider('failures')]
    public function testNothingIsPrintedForAnyOtherException(string $file, int $exitCode, string $class): void
    {
        $process = $this->runScript('try { $run->wait(); } catch (Exception $e) { $report($e::class); }', self::fixture($file), $exitCode);

        $this->assertSame('', $process->getOutput() . $process->getErrorOutput());
        $this->assertSame($class, $this->report());
    }

    public function testAClosedPipeDoesNotStopTheScript(): void
    {
        // As in "php test.php | head -1": the reader is gone before the result is there.
        $script = $this->script('fgets(STDIN); $report($run->wait()->result()->passed());', self::fixture('document-completed-passed.json'), 0);
        $errors = $this->dir . '/errors';
        $process = proc_open([PHP_BINARY, $script], [['pipe', 'r'], ['pipe', 'w'], ['file', $errors, 'w']], $pipes);
        $this->assertIsResource($process);
        fclose($pipes[1]);
        fwrite($pipes[0], "go\n");
        fclose($pipes[0]);

        $this->assertSame(0, proc_close($process), (string) file_get_contents($errors));
        $this->assertSame('', file_get_contents($errors));
        $this->assertTrue($this->report());
    }

    public function testTheKeyIsNotPrinted(): void
    {
        $document = str_replace('"message":"b"', '"message":"[Home] GET https://example.com/' . self::KEY . ': http_500"', self::fixture('document-completed-passed.json'));
        $process = $this->runScript('$run->wait();', $document);

        $this->assertStringContainsString("  Errors         5x [Home] GET https://example.com/[REDACTED]: http_500\n", $process->getOutput());
        $this->assertStringNotContainsString('SENTINEL', $process->getOutput());
    }

    // --- helpers ---

    /**
     * Runs the code to its end, with exit code 0. By default the run passed.
     */
    private function runScript(string $code, ?string $document = null, int $exitCode = 0): Process
    {
        $process = new Process([PHP_BINARY, $this->script($code, $document ?? self::fixture('document-completed-passed.json'), $exitCode)], $this->dir);
        $process->run();
        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());

        return $process;
    }

    private function script(string $code, string $document, int $exitCode): string
    {
        $script = $this->dir . '/script.php';
        file_put_contents($this->dir . '/document', $document);
        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                require %s;
                $files = %s;
                $report = static fn (mixed $value) => file_put_contents(%s, json_encode($value));
                [$test, $engine] = Tests\Support\FakeCloud::test();
                $run = $test->cloud(%s)->dispatch();
                $engine->setMockOutput(file_get_contents(%s));
                $engine->setMockExitCode(%d);
                %s
                PHP,
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            var_export(self::FIXTURES, true),
            var_export($this->dir . '/report', true),
            var_export(self::KEY, true),
            var_export($this->dir . '/document', true),
            $exitCode,
            $code
        ));

        return $script;
    }

    private function report(): mixed
    {
        $this->assertFileExists($this->dir . '/report', 'The script did not get to its report');

        return json_decode((string) file_get_contents($this->dir . '/report'), true);
    }
}
