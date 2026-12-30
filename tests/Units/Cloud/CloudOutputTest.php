<?php

namespace Tests\Units\Cloud;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ChecksTraces;
use VoltTest\Exceptions\AuthenticationException;
use VoltTest\Exceptions\CloudConnectionException;
use VoltTest\Exceptions\CloudException;
use VoltTest\Exceptions\CloudTimeoutException;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\PlanLimitException;
use VoltTest\Exceptions\RunFailedException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\VoltTestException;

/**
 * What dispatch(), status() and wait() make of the engine's output. files/cloud/ holds output
 * recorded from the engine.
 */
class CloudOutputTest extends CloudTestCase
{
    use ChecksTraces;

    /**
     * file => [the exception, engine exit code, error code, has run id, has test id, parts of the message].
     */
    private const DISPATCH_ERRORS = [
        'error-authentication.json' => [AuthenticationException::class, 2, 'UNAUTHORIZED', false, false,
            ['refused the API key', 'Invalid or expired API key', 'https://volt-test.com/settings?tab=api_keys']],
        'error-cloud-error.json' => [CloudException::class, 2, 'START_FAILED', false, true, ['START_FAILED', 'may have started']],
        'error-conflict.json' => [CloudException::class, 2, 'TEST_HAS_ACTIVE_RUNS', false, true, ['wait for it or stop it']],
        'error-connection.json' => [CloudConnectionException::class, 2, '', false, false,
            ['Could not reach VoltTest Cloud', 'Submit again: no run was started']],
        'error-plan-limit.json' => [PlanLimitException::class, 2, 'CONCURRENT_RUN_LIMIT', false, true, ['plan', 'concurrent run limit reached']],
        'error-rate-limited.json' => [CloudException::class, 2, 'RATE_LIMITED', false, true, ['no run was started']],
        'error-timeout.json' => [CloudTimeoutException::class, 2, '', false, true, ['may have been started: check the dashboard']],
    ];

    private const WAIT_ERRORS = [
        'error-client-error.json' => [CloudException::class, 2, 'NOT_FOUND', true, true, ['refused', 'Test run not found']],
        'error-no-results.json' => [CloudException::class, 2, 'FETCH_FAILED', true, true, ['has no results']],
        'error-wait-timeout.json' => [CloudTimeoutException::class, 2, '', true, true, [self::RUN_ID, 'keeps going', 'Call wait() again']],
    ];

    /** file => what status() returns */
    private const STATUSES = [
        'status-aborted.json' => 'aborted',
        'status-completed-not-passed.json' => 'completed',
        'status-completed-passed.json' => 'completed',
        'status-failed.json' => 'failed',
        'status-provisioning.json' => 'provisioning',
        'status-running.json' => 'running',
        'status-starting.json' => 'starting',
        'status-stopped.json' => 'stopped',
    ];

    /** file => [engine exit code, status, passed()] */
    private const RESULTS = [
        'document-aborted.json' => [1, 'aborted', false],
        'document-completed-passed.json' => [0, 'completed', true],
        'document-stopped-elsewhere.json' => [1, 'stopped', false],
        'document-threshold-failed.json' => [1, 'completed', false],
    ];

    // Each has a test of its own below.
    private const OTHERS = [
        'document-failed-no-verdict.json',
        'document-stopped-by-signal.json',
        'error-config.json',
        'error-stop-not-confirmed.json',
        'error-stopped-before-start.json',
        'error-stopped.json',
        'error-wait-stop-not-confirmed.json',
        'receipt.json',
    ];

    public function testEveryRecordedOutputIsUsed(): void
    {
        $used = [
            ...array_keys(self::DISPATCH_ERRORS), ...array_keys(self::WAIT_ERRORS),
            ...array_keys(self::STATUSES), ...array_keys(self::RESULTS), ...self::OTHERS,
        ];
        sort($used);

        $files = array_map('basename', glob(self::FIXTURES . '*.json') ?: []);
        sort($files);
        $this->assertSame($files, $used);
        $this->assertCount(30, $files);
    }

    // --- error lines ---

    /**
     * @param class-string<CloudException> $class
     * @param list<string> $parts
     */
    #[DataProvider('dispatchErrors')]
    public function testDispatchError(string $file, string $class, int $exit, string $code, bool $hasRun, bool $hasTest, array $parts): void
    {
        $manager = $this->engine(self::fixture($file), $exit);
        $e = $this->failure(fn () => $this->test($manager)->cloud(self::KEY)->dispatch());

        $this->assertCloudError($e, $class, $code, $hasRun, $hasTest, $parts);
        $this->assertCount(1, $manager->engineArguments(), 'The SDK retried');
    }

    /**
     * @return iterable<string, array{string, class-string<CloudException>, int, string, bool, bool, list<string>}>
     */
    public static function dispatchErrors(): iterable
    {
        foreach (self::DISPATCH_ERRORS as $file => $row) {
            yield $file => [$file, ...$row];
        }
    }

    /**
     * @param class-string<CloudException> $class
     * @param list<string> $parts
     */
    #[DataProvider('waitErrors')]
    public function testWaitError(string $file, string $class, int $exit, string $code, bool $hasRun, bool $hasTest, array $parts): void
    {
        $e = $this->failure(fn () => $this->cloudRun($this->engine(self::fixture($file), $exit))->wait());

        $this->assertCloudError($e, $class, $code, $hasRun, $hasTest, $parts);
    }

    /**
     * @return iterable<string, array{string, class-string<CloudException>, int, string, bool, bool, list<string>}>
     */
    public static function waitErrors(): iterable
    {
        foreach (self::WAIT_ERRORS as $file => $row) {
            yield $file => [$file, ...$row];
        }
    }

    public function testConfigErrorIsAConfigException(): void
    {
        $e = $this->failure(fn () => $this->test($this->engine(self::fixture('error-config.json'), 2))->cloud(self::KEY)->dispatch());

        $this->assertInstanceOf(ConfigException::class, $e);
        $this->assertStringContainsString('duration: must be a duration such as "30s"', $e->getMessage());
    }

    public function testStartInProgressIsACloudExceptionAndNotRetried(): void
    {
        $manager = $this->engine(self::errorLine([
            'type' => 'client_error', 'code' => 'START_IN_PROGRESS',
            'message' => 'cannot start the run: another run is starting; no run was started', 'test_id' => self::TEST_ID,
        ]), 2);
        $e = $this->failure(fn () => $this->test($manager)->cloud(self::KEY)->dispatch());

        $this->assertCloudError($e, CloudException::class, 'START_IN_PROGRESS', false, true, ['START_IN_PROGRESS', 'no run was started']);
        $this->assertCount(1, $manager->engineArguments(), 'The SDK retried');
    }

    public function testUnknownErrorTypeIsACloudException(): void
    {
        $line = self::errorLine(['type' => 'quota', 'code' => 'NEW_CODE', 'message' => 'something new']);
        $e = $this->failure(fn () => $this->test($this->engine($line, 2))->cloud(self::KEY)->dispatch());

        $this->assertCloudError($e, CloudException::class, 'NEW_CODE', false, false, ['something new']);
    }

    #[DataProvider('malformedErrors')]
    public function testMalformedErrorIsStillAnError(string $line): void
    {
        $e = $this->failure(fn () => $this->test($this->engine($line))->cloud(self::KEY)->dispatch());

        $this->assertCloudError($e, CloudException::class, '', false, false, ['gave no reason']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedErrors(): array
    {
        return [
            'a string' => ['{"error":"boom","run_id":"r","test_id":"t","dashboard_url":"u"}' . "\n"],
            'null' => ['{"error":null}' . "\n"],
            'wrong types' => ['{"error":{"type":true,"code":1,"message":[],"run_id":5}}' . "\n"],
        ];
    }

    public function testExceptionShowsNoSecretOfAnAddress(): void
    {
        $address = 'http://bob:PW9@host/p?token=TOK9';
        $request = 'run_once scenario "L" failed: step "S": GET ' . $address . ': http_500';
        $error = static fn (string $type): string => json_encode(['error' => ['type' => $type, 'message' => "Post \"{$address}\": refused. "]]) . "\n";
        // Not the SDK's frames, so their arguments are kept out of the printed trace.
        $dispatch = fn (#[\SensitiveParameter] string $stdout, #[\SensitiveParameter] string $stderr = '') => $this->test($this->engine($stdout, 2, $stderr))->cloud(self::KEY)->dispatch();
        $wait = fn (#[\SensitiveParameter] string $stdout, #[\SensitiveParameter] string $stderr = '') => $this->cloudRun($this->engine($stdout, 2, $stderr))->wait();
        $status = fn (#[\SensitiveParameter] string $stdout, #[\SensitiveParameter] string $stderr = '') => $this->cloudRun($this->engine($stdout, 2, $stderr))->status();

        foreach (['config', 'stopped', 'authentication', 'plan_limit', 'connection', 'timeout', 'conflict', 'client_error', 'other'] as $type) {
            $this->assertStringContainsString('Post "http://host/p?...": refused', $this->printed(static fn () => $dispatch($error($type))), $type);
        }
        $this->assertStringContainsString('": refused. Check the key', $this->printed(static fn () => $dispatch($error('authentication'))));
        foreach ([$dispatch, $wait, $status] as $call) {
            foreach ([$request, (string) json_encode(['event' => 'log', 'message' => $request])] as $stderr) {
                $this->assertStringContainsString('step "S": GET http://host/p?...: http_500', $this->printed(static fn () => $call('', $stderr . "\n")));
            }
            $document = (string) json_encode(['passed' => 'no', 'errors' => [['message' => $request, 'count' => 1]]]);
            foreach ([$error('config'), $error('other'), substr($error('config'), 0, -9), $request . "\n", $document . "\n"] as $stdout) {
                $this->printed(static fn () => $call($stdout));
            }
        }
    }

    public function testIdsComeFromTheFieldsNotTheMessage(): void
    {
        $other = '11111111-2222-3333-4444-555555555555';
        $line = self::errorLine([
            'type' => 'cloud_error', 'code' => '', 'message' => "run {$other} failed; see https://volt-test.com/runs/{$other}",
            'run_id' => self::RUN_ID, 'test_id' => self::TEST_ID, 'dashboard_url' => self::DASHBOARD_URL,
        ]);
        $e = $this->failure(fn () => $this->test($this->engine($line, 2))->cloud(self::KEY)->dispatch());
        $this->assertCloudError($e, CloudException::class, '', true, true, []);

        // No field: no id, whatever the message says.
        $line = self::errorLine(['type' => 'cloud_error', 'code' => '', 'message' => "run {$other} of test {$other} failed"]);
        $e = $this->failure(fn () => $this->test($this->engine($line, 2))->cloud(self::KEY)->dispatch());
        $this->assertCloudError($e, CloudException::class, '', false, false, []);
    }

    public function testConnectionErrorNamesTheCallToRepeat(): void
    {
        $line = self::errorLine(['type' => 'connection', 'code' => '', 'message' => 'EOF', 'run_id' => self::RUN_ID, 'dashboard_url' => self::DASHBOARD_URL]);

        $wait = $this->failure(fn () => $this->cloudRun($this->engine($line, 2))->wait());
        $this->assertStringContainsString('Call wait() again: the run was not stopped', $wait->getMessage());

        $status = $this->failure(fn () => $this->cloudRun($this->engine($line, 2))->status());
        $this->assertStringContainsString('Call status() again', $status->getMessage());

        // The test is stored, so the run start may have got through: never "submit again".
        $line = self::errorLine(['type' => 'connection', 'code' => '', 'message' => 'EOF', 'test_id' => self::TEST_ID]);
        $dispatch = $this->failure(fn () => $this->test($this->engine($line, 2))->cloud(self::KEY)->dispatch());
        $this->assertStringContainsString('A run may have been started: check the dashboard', $dispatch->getMessage());
        $this->assertStringNotContainsString('no run was started', $dispatch->getMessage());
    }

    public function testSlowStatusRequestDoesNotClaimTheWaitTimedOut(): void
    {
        $line = self::errorLine(['type' => 'timeout', 'code' => '', 'message' => "cannot read the run's status: request timed out", 'run_id' => self::RUN_ID]);
        $e = $this->failure(fn () => $this->cloudRun($this->engine($line, 2))->status());

        $this->assertInstanceOf(CloudTimeoutException::class, $e);
        $this->assertStringContainsString('Call status() again', $e->getMessage());
        $this->assertStringNotContainsString('wait()', $e->getMessage());
    }

    // --- stopped ---

    public function testStopBeforeTheRunStarted(): void
    {
        $e = $this->failure(fn () => $this->test($this->engine(self::fixture('error-stopped-before-start.json'), 130))->cloud(self::KEY)->dispatch());

        $this->assertStopped($e, 130, null, ['no run was started']);
    }

    public function testStopAfterTheRunStarted(): void
    {
        $e = $this->failure(fn () => $this->test($this->engine(self::fixture('error-stopped.json'), 130))->cloud(self::KEY)->dispatch());

        $this->assertStopped($e, 130, self::RUN_ID, ['was stopped']);
    }

    public function testStopNotConfirmed(): void
    {
        $dispatch = $this->failure(fn () => $this->test($this->engine(self::fixture('error-stop-not-confirmed.json'), 2))->cloud(self::KEY)->dispatch());
        $this->assertStopped($dispatch, 2, self::RUN_ID, ['may still be going', self::DASHBOARD_URL]);

        $wait = $this->failure(fn () => $this->cloudRun($this->engine(self::fixture('error-wait-stop-not-confirmed.json'), 2))->wait());
        $this->assertStopped($wait, 2, self::RUN_ID, ['may still be going', self::DASHBOARD_URL]);
    }

    public function testWaitStoppedBeforeTheDefinitionWasReadLeavesTheRunGoing(): void
    {
        $line = self::errorLine(['type' => 'stopped', 'code' => '', 'message' => 'stopped by a signal before the definition was read']);
        $e = $this->failure(fn () => $this->cloudRun($this->engine($line, 130))->wait());

        $this->assertStopped($e, 130, self::RUN_ID, ['the run keeps going', self::DASHBOARD_URL]);
        $this->assertStringNotContainsString('stopped', $e->getMessage());
    }

    public function testRunStoppedElsewhereBeforeItHadResults(): void
    {
        $line = self::errorLine([
            'type' => 'stopped', 'code' => '', 'message' => 'the run was aborted before the cloud recorded a start or results',
            'run_id' => self::RUN_ID, 'dashboard_url' => self::DASHBOARD_URL,
        ]);
        $e = $this->failure(fn () => $this->cloudRun($this->engine($line, 2))->wait());

        $this->assertStopped($e, 2, self::RUN_ID, ['no result to read', 'was aborted before']);
    }

    public function testStoppedStatusReadDoesNotClaimTheRunWasStopped(): void
    {
        // --cloud-status names the run it reads even when a signal ended the read.
        $line = self::errorLine([
            'type' => 'stopped', 'code' => '', 'message' => "stopped by a signal before the run's status was read",
            'run_id' => self::RUN_ID, 'dashboard_url' => self::DASHBOARD_URL,
        ]);
        $e = $this->failure(fn () => $this->cloudRun($this->engine($line, 130))->status());

        $this->assertStopped($e, 130, self::RUN_ID, ['keeps going']);
        $this->assertStringNotContainsString('stopped', $e->getMessage());
    }

    // --- receipt, status and documents ---

    public function testReceiptGivesTheRun(): void
    {
        $run = $this->test($this->engine(self::fixture('receipt.json')))->cloud(self::KEY)->dispatch();

        $this->assertSame(self::RUN_ID, $run->id);
        $this->assertSame(self::TEST_ID, $run->testId);
        $this->assertSame(self::DASHBOARD_URL, $run->dashboardUrl());
    }

    #[DataProvider('statuses')]
    public function testStatusIsTheEnginesWord(string $file, string $status): void
    {
        $this->assertSame($status, $this->cloudRun($this->engine(self::fixture($file)))->status());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function statuses(): iterable
    {
        foreach (self::STATUSES as $file => $status) {
            yield $file => [$file, $status];
        }
    }

    #[DataProvider('results')]
    public function testEndedRunGivesItsResult(string $file, int $exit, string $status, bool $passed): void
    {
        $run = $this->cloudRun($this->engine(self::fixture($file), $exit));

        $this->assertSame($run, $run->wait());
        $this->assertSame($status, $run->result()->status);
        $this->assertSame($passed, $run->result()->passed());
        $this->assertSame($status === 'aborted' ? 'threshold' : null, $run->result()->abortReason);
        $this->assertSame(rtrim(self::fixture($file), "\n"), $run->result()->toJson());
    }

    /**
     * @return iterable<string, array{string, int, string, bool}>
     */
    public static function results(): iterable
    {
        foreach (self::RESULTS as $file => $row) {
            yield $file => [$file, ...$row];
        }
    }

    public function testFailedRunThrowsWithItsResult(): void
    {
        $run = $this->cloudRun($this->engine(self::fixture('document-failed-no-verdict.json'), 2, "node lost\n"));
        $e = $this->failure(fn () => $run->wait());

        $this->assertCloudError($e, RunFailedException::class, '', true, true, [self::RUN_ID, 'node lost']);
        $this->assertInstanceOf(RunFailedException::class, $e);
        $this->assertSame('failed', $e->result()?->status);
        $this->assertNoResultYet(fn () => $run->result());
    }

    public function testRunStoppedByASignalThrowsWithItsResult(): void
    {
        $e = $this->failure(fn () => $this->cloudRun($this->engine(self::fixture('document-stopped-by-signal.json'), 130))->wait());

        $this->assertStopped($e, 130, self::RUN_ID, ['was stopped by a signal'], 'stopped');
    }

    public function testUnexpectedExitCodeAfterAResultThrowsWithThatResult(): void
    {
        // A last line without a newline still counts.
        $e = $this->failure(fn () => $this->cloudRun($this->engine(self::fixture('document-completed-passed.json'), 3, 'disk full'))->wait());

        $this->assertInstanceOf(EngineException::class, $e);
        $this->assertSame('The engine exited with code 3 after it wrote the result of cloud run ' . self::RUN_ID . ' (disk full)', $e->getMessage());
        $this->assertSame(3, $e->exitCode());
        $this->assertSame('completed', $e->result()?->status);
    }

    // --- no complete output ---

    #[DataProvider('calls')]
    public function testExitTwoWithoutOutputCarriesTheEnginesText(string $call): void
    {
        $e = $this->failure($this->call($call, '', 2, '{"event":"log","message":"flag provided but not defined: -cloud"}' . "\n"));

        $this->assertInstanceOf(EngineException::class, $e);
        $this->assertSame(2, $e->exitCode());
        $this->assertSame("The engine could not complete {$call}(): flag provided but not defined: -cloud", $e->getMessage());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function calls(): array
    {
        return ['dispatch' => ['dispatch'], 'status' => ['status'], 'wait' => ['wait']];
    }

    #[DataProvider('incompleteOutputs')]
    public function testIncompleteOutputIsNeverARun(string $stdout): void
    {
        $e = $this->failure($this->call('dispatch', $stdout, 0));
        $this->assertInstanceOf(EngineException::class, $e);
        $this->assertStringContainsString('A run may have been started: check the dashboard', $e->getMessage());

        $e = $this->failure($this->call('wait', $stdout, 0));
        $this->assertInstanceOf(EngineException::class, $e);
        $this->assertStringContainsString(self::RUN_ID . ' may still be going', $e->getMessage());

        $this->assertInstanceOf(EngineException::class, $this->failure($this->call('status', $stdout, 0)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function incompleteOutputs(): array
    {
        return [
            'empty' => [''],
            'cut short' => [substr(self::fixture('receipt.json'), 0, 60)],
            'not an object' => ["[1]\n"],
            'empty ids' => ['{"run_id":"","test_id":"","status":"","dashboard_url":""}' . "\n"],
            'no dashboard URL' => ['{"run_id":"r","test_id":"t"}' . "\n"],
            'wrong types' => ['{"run_id":1,"test_id":2,"status":3,"dashboard_url":4}' . "\n"],
        ];
    }

    public function testExit130WithoutOutput(): void
    {
        $this->assertStopped($this->failure($this->call('dispatch', '', 130)), 130, null, ['may have been started']);
        $this->assertStopped($this->failure($this->call('wait', '', 130)), 130, self::RUN_ID, ['may still be going']);
    }

    // --- helpers ---

    private function call(string $call, string $stdout, int $exit, string $stderr = ''): \Closure
    {
        $manager = $this->engine($stdout, $exit, $stderr);

        return match ($call) {
            'dispatch' => fn () => $this->test($manager)->cloud(self::KEY)->dispatch(),
            'status' => fn () => $this->cloudRun($manager)->status(),
            default => fn () => $this->cloudRun($manager)->wait(),
        };
    }

    /**
     * @param array<string, string> $error
     */
    private static function errorLine(array $error): string
    {
        return json_encode(['error' => $error], JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * What PHP prints for the exception of $call, with the whole arguments. getTrace(), which an
     * error tracker sends, has the objects too.
     *
     * @param \Closure(): mixed $call
     */
    private function printed(\Closure $call): string
    {
        $length = ini_set('zend.exception_string_param_max_len', '1000000');

        try {
            $printed = (string) $this->assertThrowsWithoutShowing('PW9', $call);
        } finally {
            ini_set('zend.exception_string_param_max_len', (string) $length);
        }
        $this->assertDoesNotMatchRegularExpression('/bob|PW9|TOK9/', $printed);

        return $printed;
    }

    private function failure(\Closure $call): VoltTestException
    {
        try {
            $call();
        } catch (VoltTestException $e) {
            return $e;
        }
        $this->fail('Nothing was thrown');
    }

    private function assertNoResultYet(\Closure $read): void
    {
        $this->assertStringContainsString('call wait() first', $this->failure($read)->getMessage());
    }

    /**
     * @param class-string<CloudException> $class
     * @param list<string> $parts
     */
    private function assertCloudError(VoltTestException $e, string $class, string $code, bool $hasRun, bool $hasTest, array $parts): void
    {
        $this->assertSame($class, $e::class, $e->getMessage());
        $this->assertInstanceOf(CloudException::class, $e);
        $this->assertSame($code, $e->errorCode());
        $this->assertSame($hasRun ? self::RUN_ID : null, $e->runId());
        $this->assertSame($hasRun ? self::DASHBOARD_URL : null, $e->dashboardUrl());
        $this->assertSame($hasTest ? self::TEST_ID : null, $e->testId());
        foreach ($parts as $part) {
            $this->assertStringContainsString($part, $e->getMessage());
        }
    }

    /**
     * @param list<string> $parts
     */
    private function assertStopped(VoltTestException $e, int $exit, ?string $runId, array $parts, ?string $status = null): void
    {
        $this->assertInstanceOf(RunStoppedException::class, $e, $e->getMessage());
        $this->assertSame($exit, $e->exitCode());
        $this->assertSame($runId, $e->runId());
        $this->assertSame($runId === null ? null : self::DASHBOARD_URL, $e->dashboardUrl());
        $this->assertSame($status, $e->result()?->status);
        foreach ($parts as $part) {
            $this->assertStringContainsString($part, $e->getMessage());
        }
    }
}
