<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Result\Progress;
use VoltTest\Result\Result;

/**
 * How run() reads the engine: the exit code and result document, and the progress stream on
 * stderr, with tests/fixtures/fake-engine.php as the engine.
 */
class ProcessManagerTest extends TestCase
{
    private const FAILED_DOCUMENT = '{"schema_version":"2.0","passed":false,"status":"failed"}';

    // samples/aborted/progress.jsonl from the contract, unchanged; see files/contract/SOURCE.md.
    private const ABORTED_PROGRESS = __DIR__ . '/files/contract/samples/aborted/progress.jsonl';

    private TestableProcessManager $processManager;

    protected function setUp(): void
    {
        $this->processManager = new TestableProcessManager();
    }

    // --- the result document and the exit code ---

    public function testPassingRunReturnsTheDocument(): void
    {
        $result = $this->processManager->execute(['name' => 'T']);

        $this->assertTrue($result->passed());
        $this->assertSame('completed', $result->status);
        $this->assertNull($result->abortReason);
        $this->assertSame(TestableProcessManager::PASSED_DOCUMENT, $result->toJson());
        $this->assertSame('2.0.0', $result->toArray()['engine_version']);
    }

    public function testRunThatDoesNotPassIsAResultWhateverIsOnStderr(): void
    {
        $document = '{"passed":false,"status":"completed","thresholds":[{"expr":"p95 < 1ms","passed":false}]}';
        $this->processManager->setMockOutput($document . "\n");
        $this->processManager->setMockStderr("warning: something odd\n\e[31mnot json\e[0m\n");
        $this->processManager->setMockExitCode(1);

        $result = $this->processManager->execute([]);

        $this->assertFalse($result->passed());
        $this->assertSame('completed', $result->status);
        $this->assertSame($document, $result->toJson());
    }

    public function testAbortedRunHasItsReason(): void
    {
        $this->processManager->setMockOutput(
            '{"passed":false,"status":"aborted","abort_reason":{"reason":"threshold","time":"2026-12-16T14:47:26.169844Z","thresholds":[]}}' . "\n"
        );
        $this->processManager->setMockExitCode(1);

        $result = $this->processManager->execute([]);

        $this->assertSame('aborted', $result->status);
        $this->assertSame('threshold', $result->abortReason);
    }

    public function testExit2WithAFailedDocumentThrowsWithTheResult(): void
    {
        $this->processManager->setMockOutput(self::FAILED_DOCUMENT . "\n");
        $this->processManager->setMockStderr('{"event":"log","time":"2026-12-19T14:29:33Z","message":"Error starting test: boom"}' . "\n");
        $this->processManager->setMockExitCode(2);

        $e = $this->engineException();

        $this->assertSame('The engine could not run the test: Error starting test: boom', $e->getMessage());
        $this->assertSame(2, $e->exitCode());
        $this->assertNotNull($e->result());
        $this->assertSame('failed', $e->result()->status);
        $this->assertFalse($e->result()->passed());
    }

    public function testExit2WithAPlainTextUsageErrorHasItInTheMessage(): void
    {
        $this->processManager->setMockOutput('');
        $this->processManager->setMockStderr("flag provided but not defined: -bogus\nUsage of volt-test:\n  -json\n    \tWith -version, print version information as JSON\n");
        $this->processManager->setMockExitCode(2);

        $e = $this->engineException();

        $this->assertStringStartsWith('The engine could not run the test: flag provided but not defined: -bogus', $e->getMessage());
        $this->assertStringContainsString('Usage of volt-test:', $e->getMessage());
        $this->assertNull($e->result());
    }

    public function testExit2WithoutAnyErrorTextSaysSo(): void
    {
        $this->processManager->setMockOutput('');
        $this->processManager->setMockExitCode(2);

        $this->assertSame(
            'The engine could not run the test: it exited with code 2 and wrote no error',
            $this->engineException()->getMessage()
        );
    }

    public function testExit130WithADocumentThrowsRunStoppedWithTheResult(): void
    {
        $this->processManager->setMockOutput('{"passed":false,"status":"stopped"}' . "\n");
        $this->processManager->setMockExitCode(130);

        try {
            $this->processManager->execute([]);
            $this->fail('A stopped run returned a result');
        } catch (RunStoppedException $e) {
            $this->assertSame(130, $e->exitCode());
            $this->assertNotNull($e->result());
            $this->assertSame('stopped', $e->result()->status);
            $this->assertStringContainsString('result() holds the results up to the stop', $e->getMessage());
        }
    }

    public function testExit130WithoutADocumentThrowsRunStoppedWithoutAResult(): void
    {
        $this->processManager->setMockOutput('{"passed":false,"sta');
        $this->processManager->setMockExitCode(130);

        try {
            $this->processManager->execute([]);
            $this->fail('A stopped run returned a result');
        } catch (RunStoppedException $e) {
            $this->assertSame(130, $e->exitCode());
            $this->assertNull($e->result());
            $this->assertStringContainsString('before the engine wrote a result', $e->getMessage());
        }
    }

    public function testExit0WithStdoutCutShortThrows(): void
    {
        $this->processManager->setMockOutput('{"passed":true,"status":"compl');

        $e = $this->engineException();

        $this->assertSame(0, $e->exitCode());
        $this->assertSame('The engine exited with code 0 without a complete result.', $e->getMessage());
    }

    public function testDocumentWithoutItsNewlineIsNotADocument(): void
    {
        $this->processManager->setMockOutput(TestableProcessManager::PASSED_DOCUMENT);

        $this->assertSame(0, $this->engineException()->exitCode());
    }

    public function testKeysAreCaseSensitive(): void
    {
        $this->processManager->setMockOutput('{"Passed":true,"status":"completed"}' . "\n");

        $this->assertSame(0, $this->engineException()->exitCode());
    }

    public function testDuplicatePassedKeyKeepsTheLastValue(): void
    {
        $this->processManager->setMockOutput('{"passed":false,"status":"completed","passed":true}' . "\n");

        $this->assertTrue($this->processManager->execute([])->passed());
    }

    #[DataProvider('notDocuments')]
    public function testStdoutThatIsNotADocument(string $stdout): void
    {
        $this->processManager->setMockOutput($stdout);
        $this->processManager->setMockExitCode(1);

        $this->assertSame(1, $this->engineException()->exitCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notDocuments(): array
    {
        return [
            'empty' => [''],
            'a list' => ["[true]\n"],
            'passed as a string' => ['{"passed":"true","status":"completed"}' . "\n"],
            'no status' => ['{"passed":false}' . "\n"],
            'text first' => ["Test Metrics Summary\n" . '{"passed":false,"status":"completed"}' . "\n"],
        ];
    }

    public function testDebugLogOfADeadEngineIsLeftOutAndTheMessageSaysWhy(): void
    {
        $log = '';
        foreach (['=== Prepared Request ===', 'URL            : http://bob:PW9@h/', 'Body           : pin=PW9'] as $line) {
            $log .= json_encode(['event' => 'log', 'message' => $line]) . "\n";
        }
        $note = " The engine's log is left out, because with http(debug: true) it holds requests and responses. To see the rest of it, turn debug off and run again.";
        $this->processManager->setMockOutput('');
        $this->processManager->setMockStderr($log);

        $this->processManager->setMockExitCode(137);
        $this->assertSame(
            'The engine exited with code 137 without a complete result.' . $note,
            $this->engineException(['http_debug' => true])->getMessage()
        );
        $this->processManager->setMockExitCode(2);
        $this->assertSame(
            'The engine could not run the test: it exited with code 2.' . $note,
            $this->engineException(['http_debug' => true])->getMessage()
        );

        // An error of the engine says more, and with debug off there is nothing to leave out.
        $this->processManager->setMockStderr($log . "panic: out of memory\n");
        $this->assertSame('The engine could not run the test: panic: out of memory', $this->engineException(['http_debug' => true])->getMessage());
        $this->assertStringContainsString("\nBody           : pin=PW9\n", $this->engineException()->getMessage());
        $this->processManager->setMockStderr('');
        $this->assertSame(
            'The engine could not run the test: it exited with code 2 and wrote no error',
            $this->engineException(['http_debug' => true])->getMessage()
        );
    }

    public function testOtherExitCodeIsNamedWithTheEngineText(): void
    {
        $this->processManager->setMockOutput('');
        $this->processManager->setMockStderr("panic: runtime error\n");
        $this->processManager->setMockExitCode(3);

        $e = $this->engineException();

        $this->assertSame(3, $e->exitCode());
        $this->assertSame('The engine exited with code 3 without a complete result: panic: runtime error', $e->getMessage());
    }

    public function testExceptionsAreVoltTestExceptions(): void
    {
        $this->assertInstanceOf(VoltTestException::class, new EngineException('x', 2));
        $this->assertInstanceOf(VoltTestException::class, new RunStoppedException('x', 130));
    }

    // --- engine text in error messages ---

    public function testFinalLineWithoutNewlineIsRead(): void
    {
        $this->processManager->setMockOutput('');
        $this->processManager->setMockStderr("first\nError: last words");
        $this->processManager->setMockExitCode(2);

        $this->assertSame("The engine could not run the test: first\nError: last words", $this->engineException()->getMessage());
    }

    public function testMessageKeepsTheLast20LinesWithoutControlCharacters(): void
    {
        $lines = '';
        for ($i = 1; $i <= 30; $i++) {
            $lines .= "\e[2Kline {$i}\x07\n";
        }
        $this->processManager->setMockOutput('');
        $this->processManager->setMockStderr($lines);
        $this->processManager->setMockExitCode(2);

        $message = $this->engineException()->getMessage();

        $this->assertStringStartsWith("The engine could not run the test: line 11\nline 12\n", $message);
        $this->assertStringEndsWith("line 30", $message);
        $this->assertDoesNotMatchRegularExpression('/[\x00-\x09\x0B-\x1F\x7F]/', $message);
    }

    public function testMessageIsCappedAt4000BytesKeepingTheEnd(): void
    {
        $lines = '';
        for ($i = 1; $i <= 20; $i++) {
            $lines .= '{"event":"log","time":"2026-12-19T14:29:33Z","message":"' . str_repeat('é', 300) . " {$i}\"}\n";
        }
        $this->processManager->setMockOutput('');
        $this->processManager->setMockStderr($lines);
        $this->processManager->setMockExitCode(2);

        $message = $this->engineException()->getMessage();
        $text = substr($message, strlen('The engine could not run the test: '));

        $this->assertLessThanOrEqual(4003, strlen($text));
        $this->assertStringStartsWith('...', $text);
        $this->assertStringEndsWith(' 20', $text);
        $this->assertTrue(mb_check_encoding($message, 'UTF-8'));
    }

    // --- the progress stream ---

    public function testWindowsReachOnProgressInOrder(): void
    {
        $this->processManager->setMockStderr(
            self::event('started', ['time' => '2026-12-19T14:29:18.290418Z'])
            . self::window(['window_start' => '2026-12-19T14:29:18.290418Z', 'window_end' => '2026-12-19T14:29:19Z'])
            . self::event('log', ['message' => 'Load duration reached'])
            . self::window([
                'window_start' => '2026-12-19T14:29:19Z',
                'window_end' => '2026-12-19T14:29:20Z',
                'phase' => 'grace',
                'active_virtual_users' => 0,
                'total_requests' => 0,
                'failed_requests' => 0,
                'requests_per_second' => 0,
                'error_rate' => 0,
                'percentiles' => null,
            ], unset: ['percentiles'])
            . self::event('completed', ['status' => 'completed'])
        );

        $windows = $this->runWithProgress();

        $this->assertCount(2, $windows);
        [$first, $second] = $windows;
        $this->assertSame(709.582, $first->elapsed->toMilliseconds());
        $this->assertSame(2, $first->activeVirtualUsers);
        $this->assertSame(30, $first->requests);
        $this->assertSame(3, $first->failedRequests);
        $this->assertSame(36.5, $first->rps);
        $this->assertSame(10.0, $first->errorRate);
        $this->assertSame(
            [51_487_000, 53_215_000, 60_000_000],
            [$first->p50?->toNanoseconds(), $first->p95?->toNanoseconds(), $first->p99?->toNanoseconds()]
        );
        $this->assertSame('load', $first->phase);
        $this->assertSame(1709.582, $second->elapsed->toMilliseconds());
        $this->assertSame('grace', $second->phase);
        $this->assertSame(0.0, $second->rps);
        $this->assertNull($second->p95);
    }

    public function testTimestampsWithAnyFractionParse(): void
    {
        $this->processManager->setMockStderr(
            self::window(['window_start' => '2026-12-19T14:29:18.290418123Z', 'window_end' => '2026-12-19T14:29:19Z'])
            . self::window(['window_start' => '2026-12-19T14:29:19Z', 'window_end' => '2026-12-19T14:29:20.1893Z'])
            . self::window(['window_start' => '2026-12-19T14:29:20.1893Z', 'window_end' => '2026-12-19T16:29:20.5+02:00'])
        );

        $elapsed = array_map(fn (Progress $p) => $p->elapsed->toMilliseconds(), $this->runWithProgress());

        $this->assertSame([709.582, 1898.882, 2209.582], $elapsed);
    }

    public function testElapsedIsNeverNegative(): void
    {
        $this->processManager->setMockStderr(
            self::window(['window_start' => '2026-12-19T14:29:19Z', 'window_end' => '2026-12-19T14:29:18Z'])
        );

        $windows = $this->runWithProgress();

        $this->assertCount(1, $windows);
        $this->assertSame(0.0, $windows[0]->elapsed->toMilliseconds());
    }

    public function testElapsedFallsBackToTheStartedTimeWhenTheFirstWindowStartIsUnreadable(): void
    {
        $this->processManager->setMockStderr(
            self::event('started', ['time' => '2026-12-19T14:29:18Z'])
            . self::window(['window_start' => 'not a time', 'window_end' => '2026-12-19T14:29:19Z'])
            . self::window(['window_start' => '2026-12-19T14:29:19Z', 'window_end' => '2026-12-19T14:29:20Z'])
        );

        $windows = $this->runWithProgress();

        $this->assertCount(1, $windows);
        $this->assertSame(2000.0, $windows[0]->elapsed->toMilliseconds());
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $unset
     */
    #[DataProvider('malformedWindows')]
    public function testMalformedWindowIsSkipped(array $fields, array $unset = []): void
    {
        $this->processManager->setMockStderr(
            self::window($fields, $unset)
            . self::window(['window_start' => '2026-12-19T14:29:19Z', 'window_end' => '2026-12-19T14:29:20Z', 'total_requests' => 7])
        );

        $windows = $this->runWithProgress();

        $this->assertCount(1, $windows);
        $this->assertSame(7, $windows[0]->requests);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1?: list<string>}>
     */
    public static function malformedWindows(): array
    {
        return [
            'no active_virtual_users' => [[], ['active_virtual_users']],
            'error_rate as a string' => [['error_rate' => '0']],
            'users as a float' => [['active_virtual_users' => 2.0]],
            'total_requests beyond 64 bits' => [['total_requests' => 1e20]],
            'rps as null' => [['requests_per_second' => null]],
            'phase as a number' => [['phase' => 1]],
            'phase as null' => [['phase' => null]],
            'percentiles as a list' => [['percentiles' => [1, 2]]],
            'percentile as a string' => [['percentiles' => ['p50' => '1', 'p95' => 2]]],
            'no window_end' => [[], ['window_end']],
            'window_end not a time' => [['window_end' => 'tomorrow']],
            'window_end as a number' => [['window_end' => 1734618559]],
            'impossible date' => [['window_end' => '2026-13-45T99:99:99Z']],
            'window_end 300 years on' => [['window_end' => '2326-12-19T14:29:19Z']],
        ];
    }

    public function testUnknownEventsPropertiesAndJsonValuesAreIgnored(): void
    {
        $this->processManager->setMockStderr(
            self::event('stage_changed', ['stage' => 1])
            . self::event('something_new', ['data' => [1, 2]])
            . self::window(['window_start' => '2026-12-19T14:29:18Z', 'window_end' => '2026-12-19T14:29:19Z', 'new_property' => ['x' => 1]])
            . '{"no_event":true}' . "\n"
            . "\n"
            . self::event('aborting', ['reason' => 'threshold'])
        );

        $windows = $this->runWithProgress();

        $this->assertCount(1, $windows);
        $this->assertSame(1000.0, $windows[0]->elapsed->toMilliseconds());
    }

    public function testLastWindowWithoutNewlineIsDispatched(): void
    {
        $this->processManager->setMockStderr(rtrim(self::window([]), "\n"));

        $this->assertCount(1, $this->runWithProgress());
    }

    public function testRunWithoutOnProgressStillReadsTheStream(): void
    {
        $this->processManager->setMockStderr(str_repeat(self::window([]), 200));

        $this->assertTrue($this->processManager->execute([])->passed());
    }

    public function testContractSampleWindowsBecomeProgress(): void
    {
        $sample = (string) file_get_contents(self::ABORTED_PROGRESS);
        $this->processManager->setMockStderr($sample);
        $this->processManager->setMockExitCode(1);
        $this->processManager->setMockOutput('{"passed":false,"status":"aborted","abort_reason":{"reason":"threshold"}}' . "\n");

        $windows = $this->runWithProgress();

        $this->assertCount(2, $windows);
        $this->assertSame(832.039, $windows[0]->elapsed->toMilliseconds());
        $this->assertSame(2, $windows[0]->activeVirtualUsers);
        $this->assertSame(53_215_000, $windows[0]->p95?->toNanoseconds());
        $this->assertSame('53.215ms', (string) $windows[0]->p95);
        $this->assertSame(1021.413, $windows[1]->elapsed->toMilliseconds());
        $this->assertSame(8, $windows[1]->requests);
    }

    public function testWindowWithoutPercentilesHasNullPercentiles(): void
    {
        $this->processManager->setMockStderr(self::window([], ['percentiles']));

        $windows = $this->runWithProgress();

        $this->assertCount(1, $windows);
        $this->assertSame([null, null, null], [$windows[0]->p50, $windows[0]->p95, $windows[0]->p99]);
    }

    public function testPercentileThatIsNotADurationIsNullAndTheWindowStays(): void
    {
        $this->processManager->setMockStderr(
            self::window(['percentiles' => ['p50' => -1, 'p75' => 52, 'p95' => 1e300, 'p99' => 60]])
        );

        $windows = $this->runWithProgress();

        $this->assertCount(1, $windows);
        $this->assertNull($windows[0]->p50);
        $this->assertNull($windows[0]->p95);
        $this->assertSame(60_000_000, $windows[0]->p99?->toNanoseconds());
        $this->assertSame(30, $windows[0]->requests);
    }

    public function testDuplicatePercentileKeepsTheLastValue(): void
    {
        // Written by hand: json_encode() can't write a duplicate key.
        $line = str_replace('"percentiles":{"p95":1}', '"percentiles":{"p95":1,"p95":2}', self::window(['percentiles' => ['p95' => 1]]));
        $this->assertStringContainsString('{"p95":1,"p95":2}', $line);
        $this->processManager->setMockStderr($line);

        $windows = $this->runWithProgress();

        $this->assertCount(1, $windows);
        $this->assertSame(2_000_000, $windows[0]->p95?->toNanoseconds());
    }

    public function testUpperCasePercentileIsNotReadAndTheWindowStays(): void
    {
        $this->processManager->setMockStderr(self::window(['percentiles' => ['P95' => 53]]));

        $windows = $this->runWithProgress();

        $this->assertCount(1, $windows);
        $this->assertNull($windows[0]->p95);
        $this->assertSame(30, $windows[0]->requests);
    }

    public function testElapsedUpToTheLongestDurationIsKept(): void
    {
        // intdiv(PHP_INT_MAX, 1000) microseconds after the origin, then one microsecond more.
        $this->processManager->setMockStderr(
            self::window(['window_start' => '1970-01-01T00:00:00Z', 'window_end' => '2262-04-11T23:47:16.854775Z'])
            . self::window(['window_start' => '2262-04-11T23:47:15Z', 'window_end' => '2262-04-11T23:47:16.854776Z'])
        );

        $windows = $this->runWithProgress();

        $this->assertCount(1, $windows);
        $this->assertSame(9_223_372_036_854_775_000, $windows[0]->elapsed->toNanoseconds());
    }

    public function testReadmeExampleRunsWithoutWarnings(): void
    {
        $sample = (string) file_get_contents(self::ABORTED_PROGRESS);
        $this->processManager->setMockStderr(
            $sample . self::window(['window_start' => '2026-12-16T14:47:26Z', 'window_end' => '2026-12-16T14:47:27Z'], ['percentiles'])
        );
        $windows = $this->runWithProgress();
        $this->assertCount(3, $windows);
        $this->assertNull($windows[2]->p95);

        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });

        try {
            ob_start();
            foreach ($windows as $p) {
                printf("%s  users: %d  p95: %s\n", $p->elapsed, $p->activeVirtualUsers, $p->p95);
            }
            $printed = (string) ob_get_clean();
        } finally {
            restore_error_handler();
        }

        $this->assertSame("832.039ms  users: 2  p95: 53.215ms\n1s21.413ms  users: 0  p95: 51.583ms\n1s832.039ms  users: 2  p95: \n", $printed);
    }

    public function testOnProgressExceptionStopsTheEngineAndIsRethrown(): void
    {
        $this->processManager->setMockSteps([
            ['stderr' => self::window([])],
            ['sleep_ms' => 10000],
            ['stdout' => TestableProcessManager::PASSED_DOCUMENT . "\n"],
        ]);
        $thrown = new \LogicException('stop here');
        $started = microtime(true);

        $caught = null;

        try {
            $this->processManager->execute([], function () use ($thrown): void {
                throw $thrown;
            });
        } catch (\Throwable $e) {
            $caught = $e;
        }

        $this->assertSame($thrown, $caught);

        $this->assertLessThan(5.0, microtime(true) - $started);
        $process = $this->processManager->lastProcess();
        $this->assertNotNull($process);
        $this->assertFalse($process->isRunning(), 'The engine kept running after onProgress threw');
    }

    // --- the process ---

    public function testDefinitionGoesToStdin(): void
    {
        $config = ['name' => 'test', 'options' => ['timeout' => 30, 'empty' => new \stdClass()]];

        $this->processManager->execute($config);

        $this->assertSame(
            json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $this->processManager->getWrittenInput()
        );
    }

    // Alone: for recorded-usleep.php, and because its 20 MB definition is copied several times while written, which on top of the rest of the suite can exceed PHP's 128M default.
    #[RunInSeparateProcess]
    public function testLargeDefinitionIsWrittenInFullAndQuickly(): void
    {
        require __DIR__ . '/../fixtures/recorded-usleep.php';
        $config = ['name' => 'big', 'blob' => str_repeat('x', 20_000_000)];

        $this->processManager->execute($config);

        $this->assertSame(strlen((string) json_encode($config, JSON_PRETTY_PRINT)), strlen($this->processManager->getWrittenInput()));
        // Symfony writes stdin only while run() polls, so each of the 150 or more pauses holds up the write: 1 ms before
        // the engine's first line, 20 ms after it. Not the time: the copies alone take 1 to 6 s, as the machine allows.
        $this->assertNotSame([], TestableProcessManager::$pauses);
        $this->assertLessThan(5000, max([0, ...TestableProcessManager::$pauses]));
    }

    public function testEngineGetsTheJsonOutputAndProgressFlags(): void
    {
        $processManager = new class () extends TestableProcessManager {
            /** @var list<list<string>> */
            public array $arguments = [];

            protected function createProcess(array $arguments): Process
            {
                $this->arguments[] = $arguments;

                return parent::createProcess($arguments);
            }
        };

        $processManager->execute([]);

        $this->assertSame([['--output', 'json', '--progress', 'jsonl']], $processManager->arguments);
    }

    // --- the hand-over of the result ---

    public function testTheResultIsHandedOverOnce(): void
    {
        $this->processManager->setMockExitCode(1);
        $this->processManager->setMockOutput('{"passed":false,"status":"completed"}' . "\n");
        $given = [];

        $result = $this->processManager->execute([], onResult: static function (Result $result) use (&$given): void {
            $given[] = $result;
        });

        $this->assertSame([$result], $given);
    }

    public function testTheResultOfAStoppedRunIsHandedOverBeforeTheException(): void
    {
        $this->processManager->setMockExitCode(130);
        $this->processManager->setMockOutput('{"passed":false,"status":"stopped"}' . "\n");
        $given = [];

        try {
            $this->processManager->execute([], onResult: static function (Result $result) use (&$given): void {
                $given[] = $result;
            });
            $this->fail('execute() returned a result');
        } catch (RunStoppedException $e) {
            $this->assertNotNull($e->result());
            $this->assertSame([$e->result()], $given);
        }
    }

    /**
     * @return array<string, array{int, string, class-string<VoltTestException>}>
     */
    public static function runsWithoutAResult(): array
    {
        return [
            'the engine could not run the test' => [2, '{"passed":false,"status":"failed"}' . "\n", EngineException::class],
            'the engine wrote no result' => [0, '', EngineException::class],
            'stopped before there was a result' => [130, '', RunStoppedException::class],
        ];
    }

    /**
     * @param class-string<VoltTestException> $exception
     */
    #[DataProvider('runsWithoutAResult')]
    public function testNothingIsHandedOverWithoutAResult(int $exitCode, string $output, string $exception): void
    {
        $this->processManager->setMockExitCode($exitCode);
        $this->processManager->setMockOutput($output);
        $thrown = null;

        try {
            $this->processManager->execute([], onResult: static fn (Result $result) => self::fail('A result was handed over'));
        } catch (VoltTestException $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf($exception, $thrown);
    }

    // --- helpers ---

    /**
     * @param array<string, mixed> $config
     */
    private function engineException(array $config = []): EngineException
    {
        try {
            $this->processManager->execute($config);
        } catch (EngineException $e) {
            return $e;
        }

        $this->fail('execute() returned a result');
    }

    /**
     * @return list<Progress>
     */
    private function runWithProgress(): array
    {
        $windows = [];
        $this->processManager->execute([], function (Progress $p) use (&$windows): void {
            $windows[] = $p;
        });

        return $windows;
    }

    /**
     * A window event line; $fields replace the defaults and $unset removes properties.
     *
     * @param array<string, mixed> $fields
     * @param list<string> $unset
     */
    private static function window(array $fields, array $unset = []): string
    {
        $window = $fields + [
            'event' => 'window',
            'time' => '2026-12-19T14:29:19Z',
            'window_start' => '2026-12-19T14:29:18.290418Z',
            'window_end' => '2026-12-19T14:29:19Z',
            'phase' => 'load',
            'active_virtual_users' => 2,
            'total_requests' => 30,
            'failed_requests' => 3,
            'requests_per_second' => 36.5,
            'error_rate' => 10,
            'percentiles' => ['p50' => 51.487, 'p95' => 53.215, 'p99' => 60],
        ];
        foreach ($unset as $name) {
            unset($window[$name]);
        }

        return json_encode($window, JSON_PRESERVE_ZERO_FRACTION) . "\n";
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function event(string $event, array $fields): string
    {
        return json_encode(['event' => $event, 'time' => '2026-12-19T14:29:18Z'] + $fields) . "\n";
    }
}
