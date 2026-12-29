<?php

namespace Tests\Units\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Result\CheckResult;
use VoltTest\Result\ErrorDetail;
use VoltTest\Result\Failure;
use VoltTest\Result\Result;
use VoltTest\Result\ThresholdResult;

/**
 * The thresholds, checks and errors of a result, failures() and the describe() lines, read from
 * the contract's sample runs and from hand-built documents. Every test runs with warnings
 * turned into exceptions.
 */
class ResultVerdictsTest extends TestCase
{
    // samples/ from the contract, unchanged; see files/contract/SOURCE.md.
    private const SAMPLES = __DIR__ . '/../files/contract/samples';

    // A control character or a Unicode line break: what describe() must never print.
    private const CONTROL = '/[\x00-\x1F\x7F-\x{9F}\x{2028}\x{2029}]/u';

    protected function setUp(): void
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();
    }

    // --- the contract samples ---

    public function testThresholdFailedGivesTwoCiLines(): void
    {
        $failures = self::sample('threshold-failed')->failures();

        $this->assertSame([
            'p95 < 5ms (actual 51.679ms)',
            'error_rate < 1% (actual 17.8%)',
        ], array_map(static fn (Failure $f): string => $f->describe(), $failures));
        $this->assertSame([ThresholdResult::class, ThresholdResult::class], array_map(get_class(...), $failures));
    }

    public function testThresholdFailedEntries(): void
    {
        $result = self::sample('threshold-failed');

        $this->assertCount(2, $result->thresholds);
        $threshold = $result->thresholds[1];
        $this->assertSame('test', $threshold->scope);
        $this->assertNull($threshold->scenario);
        $this->assertNull($threshold->step);
        $this->assertSame('error_rate < 1%', $threshold->expr);
        $this->assertSame(17.796610169491526, $threshold->actual);
        $this->assertSame('%', $threshold->unit);
        $this->assertSame('failed', $threshold->status);
        $this->assertFalse($threshold->passed);
        $this->assertFalse($threshold->noData());

        $this->assertCount(1, $result->checks);
        $check = $result->checks[0];
        $this->assertSame('status in [200]', $check->name);
        $this->assertSame('Browse', $check->scenario);
        $this->assertSame('Slow page', $check->step);
        $this->assertSame('status', $check->type);
        $this->assertSame('fail', $check->onFail);
        $this->assertSame([194, 0, 100.0], [$check->passes, $check->fails, $check->rate]);
        $this->assertFalse($check->failed());
        $this->assertSame('Browse/Slow page: check "status in [200]" passed 194 of 194', $check->describe());

        $this->assertCount(1, $result->errors);
        $error = $result->errors[0];
        $this->assertSame('[Broken page] GET http://localhost:18080/fail: http_500', $error->type);
        $this->assertSame('[Broken page] GET http://localhost:18080/fail: http_500', $error->message);
        $this->assertSame(42, $error->count);

        $this->assertSame([], $result->abortThresholds);
    }

    public function testPassedSample(): void
    {
        $result = self::sample('passed');

        $this->assertSame(0.0, $result->thresholds[1]->actual);
        $this->assertSame(100.0, $result->checks[0]->rate);
        $this->assertSame('p95 < 2s (actual 51.679ms), passed', $result->thresholds[0]->describe());
        $this->assertSame('error_rate < 1% (actual 0%), passed', $result->thresholds[1]->describe());
        $this->assertTrue($result->thresholds[0]->passed);
        $this->assertSame([], $result->failures());
        $this->assertSame([], $result->errors);
    }

    public function testAbortedSample(): void
    {
        $result = self::sample('aborted');

        $this->assertSame('threshold', $result->abortReason);
        $this->assertCount(1, $result->abortThresholds);
        $this->assertSame('p95 < 5ms', $result->abortThresholds[0]->expr);
        $this->assertSame(52.383, $result->abortThresholds[0]->actual);
        $this->assertFalse($result->abortThresholds[0]->passed);
        $this->assertSame(['p95 < 5ms (actual 52.383ms)'], self::lines($result));
    }

    public function testStoppedSampleIsNotPassedAndHasNoFailures(): void
    {
        $result = self::sample('stopped');

        $this->assertFalse($result->passed());
        $this->assertSame('stopped', $result->status);
        $this->assertSame([], $result->failures());
    }

    public function testStoppedRunListsTheThresholdThatFailed(): void
    {
        $result = self::fromDocument([
            'passed' => false,
            'status' => 'stopped',
            'thresholds' => [['scope' => 'test', 'expr' => 'failed < 1', 'actual' => 20, 'unit' => '', 'status' => 'failed', 'passed' => false]],
        ]);

        $this->assertFalse($result->passed());
        $this->assertSame(['failed < 1 (actual 20 failed requests)'], self::lines($result));
    }

    /**
     * @param array<string, mixed> $abortReason
     */
    #[DataProvider('abortReasonsWithoutThresholds')]
    public function testAbortThresholdsAreEmptyWithoutAList(array $abortReason): void
    {
        $result = self::fromDocument(['passed' => false, 'status' => 'aborted', 'abort_reason' => $abortReason]);

        $this->assertSame([], $result->abortThresholds);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function abortReasonsWithoutThresholds(): array
    {
        $entry = ['scope' => 'test', 'expr' => 'p95 < 5ms', 'actual' => 52.383, 'unit' => 'ms', 'status' => 'failed', 'passed' => false];

        return [
            'absent' => [['reason' => 'threshold']],
            'null' => [['reason' => 'threshold', 'thresholds' => null]],
            'string' => [['reason' => 'threshold', 'thresholds' => 'p95 < 5ms']],
            'object of entries' => [['reason' => 'threshold', 'thresholds' => ['a' => $entry]]],
        ];
    }

    public function testAbortReasonThatIsNotAnObjectGivesNoThresholds(): void
    {
        $result = self::fromJson('{"passed":false,"status":"aborted","abort_reason":[{"expr":"p95 < 5ms","passed":false}]}');

        $this->assertNull($result->abortReason);
        $this->assertSame([], $result->abortThresholds);
    }

    // --- describe() of a threshold ---

    public function testNoDataStepThresholdIsAFailureAndSaysSo(): void
    {
        $result = self::withThresholds([
            ['scope' => 'step', 'scenario' => 'Buyer', 'step' => 'Pay', 'expr' => 'p95 < 500ms', 'actual' => null, 'unit' => 'ms', 'status' => 'no_data', 'passed' => false],
        ]);

        $threshold = $result->thresholds[0];
        $this->assertTrue($threshold->noData());
        $this->assertNull($threshold->actual);
        $this->assertSame(['Buyer/Pay: p95 < 500ms (no data: nothing was measured)'], self::lines($result));
    }

    public function testScenarioScopeHasTheScenarioPrefix(): void
    {
        $result = self::withThresholds([
            ['scope' => 'scenario', 'scenario' => 'Checkout', 'expr' => 'error_rate < 1%', 'actual' => 17.796610169491526, 'unit' => '%', 'status' => 'failed', 'passed' => false],
        ]);

        $this->assertSame(['Checkout: error_rate < 1% (actual 17.8%)'], self::lines($result));
    }

    /**
     * @param array<string, mixed> $entry
     */
    #[DataProvider('describedThresholds')]
    public function testThresholdLine(array $entry, string $line): void
    {
        $threshold = self::withThresholds([$entry])->thresholds[0];

        $this->assertSame($line, $threshold->describe());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function describedThresholds(): iterable
    {
        $failed = static fn (string $expr, int|float|null $actual, string $unit): array => ['scope' => 'test', 'expr' => $expr, 'actual' => $actual, 'unit' => $unit, 'status' => 'failed', 'passed' => false];
        $passed = static fn (string $expr, int|float|null $actual, string $unit): array => ['scope' => 'test', 'expr' => $expr, 'actual' => $actual, 'unit' => $unit, 'status' => 'passed', 'passed' => true];

        // Rounded away from passing: up on a failed < or <=, down on a failed > or >=, the
        // other way on a passed one.
        yield 'failed < rounds up' => [$failed('error_rate < 0.01%', 0.012, '%'), 'error_rate < 0.01% (actual 0.02%)'];
        yield 'failed <= rounds up' => [$failed('error_rate <= 0.01%', 0.012, '%'), 'error_rate <= 0.01% (actual 0.02%)'];
        yield 'failed > rounds down' => [$failed('rps > 100', 99.996, 'req/s'), 'rps > 100 (actual 99.99 req/s)'];
        yield 'failed >= rounds down' => [$failed('check_rate >= 99.99%', 99.98999, '%'), 'check_rate >= 99.99% (actual 99.98%)'];
        yield 'passed < rounds down' => [$passed('error_rate < 1%', 0.996, '%'), 'error_rate < 1% (actual 0.99%), passed'];
        yield 'passed > rounds up' => [$passed('rps > 100', 100.001, 'req/s'), 'rps > 100 (actual 100.01 req/s), passed'];
        yield 'trailing zeros trimmed' => [$failed('error_rate < 1%', 17.796610169491526, '%'), 'error_rate < 1% (actual 17.8%)'];
        yield 'whole number' => [$failed('error_rate < 1%', 25, '%'), 'error_rate < 1% (actual 25%)'];
        yield 'zero' => [$passed('error_rate < 1%', 0, '%'), 'error_rate < 1% (actual 0%), passed'];

        // Two-decimal values whose float times 100 is not whole print unchanged either way.
        foreach ([[1.1, '1.1'], [0.07, '0.07'], [0.29, '0.29']] as [$value, $text]) {
            yield "$text on a failed <" => [$failed('error_rate < 0.01%', $value, '%'), "error_rate < 0.01% (actual $text%)"];
            yield "$text on a failed >" => [$failed('check_rate > 99%', $value, '%'), "check_rate > 99% (actual $text%)"];
            yield "$text on a passed <" => [$passed('error_rate < 5%', $value, '%'), "error_rate < 5% (actual $text%), passed"];
        }

        // No direction to round in: the shortest digits that read back as the same number.
        yield '== prints exact digits' => [$failed('error_rate == 1%', 17.796610169491526, '%'), 'error_rate == 1% (actual 17.796610169491526%)'];
        yield 'no spaces around the operator' => [$failed('error_rate<1%', 17.796610169491526, '%'), 'error_rate<1% (actual 17.796610169491526%)'];
        yield 'tabs around the operator read as spaces' => [$failed("error_rate\t<\t1%", 0.012, '%'), 'error_rate < 1% (actual 0.02%)'];

        yield 'ms under a second as a Duration' => [$failed('p95 < 500ms', 999.9995, 'ms'), 'p95 < 500ms (actual 999.9995ms)'];
        yield 'a failed < in seconds rounds up' => [$failed('p95 < 1s', 1612.3, 'ms'), 'p95 < 1s (actual 1.62s)'];
        yield 'a failed < just above its limit' => [$failed('p95 < 1s', 1000.4, 'ms'), 'p95 < 1s (actual 1.01s)'];
        yield 'a failed > in seconds rounds down' => [$failed('p95 > 2s', 1999.9, 'ms'), 'p95 > 2s (actual 1.99s)'];
        yield 'a passed < in seconds rounds down' => [$passed('p95 < 2s', 1999.9, 'ms'), 'p95 < 2s (actual 1.99s), passed'];
        yield 'exactly one second' => [$failed('p95 < 1s', 1000, 'ms'), 'p95 < 1s (actual 1s)'];
        yield 'minutes stay seconds' => [$failed('p95 < 1m', 90120, 'ms'), 'p95 < 1m (actual 90.12s)'];
        yield 'seconds without a direction to round in' => [$failed('p95 == 1s', 1612.345, 'ms'), 'p95 == 1s (actual 1.612345s)'];
        yield 'ms too long for a Duration' => [$failed('p95 < 1s', 1e20, 'ms'), 'p95 < 1s (actual 100000000000000000s)'];
        yield 'negative ms' => [$failed('p95 < 1s', -1.5, 'ms'), 'p95 < 1s (actual -1.5ms)'];
        yield 'failed requests' => [$failed('failed < 1', 3, ''), 'failed < 1 (actual 3 failed requests)'];
        yield 'one failed request' => [$failed('failed < 1', 1, ''), 'failed < 1 (actual 1 failed request)'];
        yield 'no failed requests' => [$passed('failed < 1', 0, ''), 'failed < 1 (actual 0 failed requests), passed'];
        yield 'failed requests, no spaces' => [$failed('failed<1', 3, ''), 'failed<1 (actual 3 failed requests)'];
        yield 'failed requests of a scenario' => [['scope' => 'scenario', 'scenario' => 'Checkout'] + $failed('failed < 1', 2, ''), 'Checkout: failed < 1 (actual 2 failed requests)'];
        yield 'another count' => [$failed('interrupted_iterations < 1', 2, ''), 'interrupted_iterations < 1 (actual 2)'];
        yield 'huge count' => [$failed('requests > 1', 1e20, ''), 'requests > 1 (actual 100000000000000000000)'];
        yield 'bytes round up on a failed <' => [$failed('bytes_received < 1kb', 1000.2, 'bytes'), 'bytes_received < 1kb (actual 1001 bytes)'];
        yield 'large bytes round down on a failed >' => [$failed('bytes_sent > 1gb', 4503599627370495.5, 'bytes'), 'bytes_sent > 1gb (actual 4503599627370495 bytes)'];
        yield 'other unit' => [$failed('gadgets > 9', 5, 'widgets'), 'gadgets > 9 (actual 5 widgets)'];
        yield 'other unit keeps its digits' => [$failed('gadgets < 9', 9.125, 'widgets'), 'gadgets < 9 (actual 9.125 widgets)'];

        yield 'actual unknown' => [['expr' => 'p95 < 1ms', 'passed' => false], 'p95 < 1ms (actual unknown)'];
        yield 'nothing but passed' => [['passed' => false], '(actual unknown)'];
        yield 'step scope without names' => [['scope' => 'step', 'expr' => 'p95 < 1ms', 'passed' => false], 'p95 < 1ms (actual unknown)'];
        yield 'step scope without a scenario' => [['scope' => 'step', 'step' => 'Pay', 'expr' => 'p95 < 1ms', 'passed' => false], 'Pay: p95 < 1ms (actual unknown)'];
        yield 'unknown scope has no prefix' => [['scope' => 'region', 'scenario' => 'S', 'step' => 'P', 'expr' => 'p95 < 1ms', 'passed' => false], 'p95 < 1ms (actual unknown)'];
    }

    public function testThresholdLineWithOnlyPassedHasNoWarnings(): void
    {
        $result = self::fromJson('{"passed":false,"status":"completed","thresholds":[{"passed":false}]}');

        $threshold = $result->thresholds[0];
        $this->assertSame(['', null, null, '', null, '', null, false], [
            $threshold->scope, $threshold->scenario, $threshold->step, $threshold->expr,
            $threshold->actual, $threshold->unit, $threshold->status, $threshold->passed,
        ]);
        $this->assertSame(['(actual unknown)'], self::lines($result));
    }

    // --- checks ---

    public function testFailedCheckIsAFailure(): void
    {
        $result = self::withChecks([self::check(['passes' => 194, 'fails' => 3, 'rate' => 98.47715736040608])]);

        $check = $result->checks[0];
        $this->assertTrue($check->failed());
        $this->assertSame([$check], $result->failures());
        $this->assertSame(['Browse/Slow page: check "status in [200]" failed 3 of 197 (98.47% passed)'], self::lines($result));
    }

    public function testFailedRecordCheckIsNotAFailure(): void
    {
        $result = self::withChecks([self::check(['on_fail' => 'record', 'passes' => 1, 'fails' => 9, 'rate' => 10])]);

        $this->assertCount(1, $result->checks);
        $this->assertFalse($result->checks[0]->failed());
        $this->assertSame([], $result->failures());
        $this->assertSame('Browse/Slow page: check "status in [200]" failed 9 of 10 (10% passed)', $result->checks[0]->describe());
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('describedChecks')]
    public function testCheckLine(array $fields, bool $failed, string $line): void
    {
        $check = self::withChecks([self::check($fields)])->checks[0];

        $this->assertSame($failed, $check->failed());
        $this->assertSame($line, $check->describe());
    }

    /**
     * @return array<string, array{array<string, mixed>, bool, string}>
     */
    public static function describedChecks(): array
    {
        return [
            'never prints 100% when one failed' => [['passes' => 99_998, 'fails' => 1, 'rate' => 99.999], true, 'Browse/Slow page: check "status in [200]" failed 1 of 99999 (99.99% passed)'],
            'two-decimal rate unchanged' => [['passes' => 29, 'fails' => 71, 'rate' => 0.29], true, 'Browse/Slow page: check "status in [200]" failed 71 of 100 (0.29% passed)'],
            'abort is a failure' => [['on_fail' => 'abort', 'passes' => 1, 'fails' => 1, 'rate' => 50], true, 'Browse/Slow page: check "status in [200]" failed 1 of 2 (50% passed)'],
            'v1 validator without on_fail' => [['on_fail' => null, 'passes' => 0, 'fails' => 2, 'rate' => 0], true, 'Browse/Slow page: check "status in [200]" failed 2 of 2 (0% passed)'],
            'passed' => [['passes' => 196, 'fails' => 0, 'rate' => 100], false, 'Browse/Slow page: check "status in [200]" passed 196 of 196'],
            'never evaluated' => [['passes' => 0, 'fails' => 0, 'rate' => 0], false, 'Browse/Slow page: check "status in [200]" passed 0 of 0'],
            'no scope' => [['scope' => null, 'passes' => 1, 'fails' => 1, 'rate' => 50], true, 'check "status in [200]" failed 1 of 2 (50% passed)'],
        ];
    }

    public function testCheckFieldsOfTheWrongTypeGiveDefaults(): void
    {
        $result = self::withChecks([['name' => 7, 'scope' => ['scenario' => true, 'step' => ['x']], 'type' => 1, 'on_fail' => false, 'passes' => '3', 'fails' => 2.0, 'rate' => '50']]);

        $check = $result->checks[0];
        $this->assertSame(['', '', '', null, null, 0, 0, 0.0], [
            $check->name, $check->scenario, $check->step, $check->type, $check->onFail,
            $check->passes, $check->fails, $check->rate,
        ]);
        $this->assertFalse($check->failed());
    }

    public function testInfiniteCheckRateReadsAsZero(): void
    {
        // 1e999 is a valid JSON number that json_decode() makes INF.
        $result = self::fromJson('{"passed":false,"status":"completed","checks":[{"name":"status in [200]","scope":{"scenario":"Browse","step":"Slow page"},"on_fail":"fail","passes":1,"fails":1,"rate":1e999}]}');

        $check = $result->checks[0];
        $this->assertSame(0.0, $check->rate);
        $this->assertSame('Browse/Slow page: check "status in [200]" failed 1 of 2 (0% passed)', $check->describe());
    }

    #[DataProvider('duplicateCheckKeys')]
    public function testCheckKeysAreReadAsJsonDecodeGivesThem(string $entry, string $onFail, int $fails, bool $failed): void
    {
        $result = self::fromJson('{"passed":false,"status":"completed","checks":[' . $entry . ']}');

        $check = $result->checks[0];
        $this->assertSame([$onFail, $fails, $failed], [$check->onFail, $check->fails, $check->failed()]);
        $this->assertSame($failed ? [$check] : [], $result->failures());
    }

    /**
     * @return array<string, array{string, string, int, bool}>
     */
    public static function duplicateCheckKeys(): array
    {
        return [
            'duplicate on_fail, last record' => ['{"name":"c","on_fail":"fail","on_fail":"record","passes":1,"fails":2}', 'record', 2, false],
            'duplicate on_fail, last fail' => ['{"name":"c","on_fail":"record","on_fail":"fail","passes":1,"fails":2}', 'fail', 2, true],
            'case variant On_Fail before is not read' => ['{"name":"c","On_Fail":"record","on_fail":"fail","passes":1,"fails":2}', 'fail', 2, true],
            'case variant On_Fail after is not read' => ['{"name":"c","on_fail":"fail","On_Fail":"record","passes":1,"fails":2}', 'fail', 2, true],
            'duplicate fails, last 3' => ['{"name":"c","on_fail":"fail","passes":1,"fails":0,"fails":3}', 'fail', 3, true],
            'duplicate fails, last 0' => ['{"name":"c","on_fail":"fail","passes":1,"fails":3,"fails":0}', 'fail', 0, false],
        ];
    }

    public function testFailuresAreThresholdsThenChecksInDocumentOrder(): void
    {
        $result = self::fromDocument([
            'passed' => false,
            'status' => 'completed',
            'checks' => [
                self::check(['name' => 'first', 'fails' => 1, 'passes' => 0, 'rate' => 0]),
                self::check(['name' => 'kept quiet', 'on_fail' => 'record', 'fails' => 1, 'passes' => 0, 'rate' => 0]),
                self::check(['name' => 'second', 'fails' => 1, 'passes' => 0, 'rate' => 0]),
            ],
            'thresholds' => [
                ['scope' => 'test', 'expr' => 'p95 < 1ms', 'actual' => 2, 'unit' => 'ms', 'status' => 'failed', 'passed' => false],
                ['scope' => 'test', 'expr' => 'p95 < 1s', 'actual' => 2, 'unit' => 'ms', 'status' => 'passed', 'passed' => true],
                ['scope' => 'step', 'scenario' => 'S', 'step' => 'P', 'expr' => 'p99 < 1ms', 'actual' => null, 'unit' => 'ms', 'status' => 'no_data', 'passed' => false],
            ],
        ]);

        $this->assertSame([
            'p95 < 1ms (actual 2ms)',
            'S/P: p99 < 1ms (no data: nothing was measured)',
            'Browse/Slow page: check "first" failed 1 of 1 (0% passed)',
            'Browse/Slow page: check "second" failed 1 of 1 (0% passed)',
        ], self::lines($result));
        $this->assertSame(
            [ThresholdResult::class, ThresholdResult::class, CheckResult::class, CheckResult::class],
            array_map(get_class(...), $result->failures())
        );
    }

    // --- cleaning ---

    /**
     * @param \Closure(): Failure $build
     */
    #[DataProvider('dirtyNames')]
    public function testDescribePrintsNoControlCharacters(\Closure $build, string $line): void
    {
        $text = $build()->describe();

        $this->assertDoesNotMatchRegularExpression(self::CONTROL, $text);
        $this->assertSame($line, $text);
    }

    /**
     * @return array<string, array{\Closure(): Failure, string}>
     */
    public static function dirtyNames(): array
    {
        return [
            'GitHub command in a step' => [static fn (): Failure => self::dirtyThreshold(['step' => "Pay\n::error::x"]), 'Buyer/Pay ::error::x: p95 < 5ms (actual 6ms)'],
            'carriage return in a scenario' => [static fn (): Failure => self::dirtyThreshold(['scenario' => "Buy\rer"]), 'Buy er/Pay: p95 < 5ms (actual 6ms)'],
            'NEL in an expr' => [static fn (): Failure => self::dirtyThreshold(['expr' => "p95 < 5ms\u{85}::warning::x"]), 'Buyer/Pay: p95 < 5ms ::warning::x (actual 6ms)'],
            // The terminal codes of one character, such as U+009B for "ESC [". The space U+00A0 behind them stays.
            'U+0080 to U+009F in a step' => [static fn (): Failure => self::dirtyThreshold(['step' => "a\u{80}b\u{9B}2Jc\u{9F}d\u{A0}é"]), "Buyer/a b 2Jc d\u{A0}é: p95 < 5ms (actual 6ms)"],
            'DEL and NUL in a unit' => [static fn (): Failure => self::dirtyThreshold(['unit' => "wid\x7Fgets\x00", 'actual' => 6.5]), 'Buyer/Pay: p95 < 5ms (actual 6.5 wid gets )'],
            'line separator in a check name' => [static fn (): Failure => self::dirtyCheck(['name' => "status\u{2028}::error::x"]), 'Browse/Slow page: check "status ::error::x" failed 1 of 1 (0% passed)'],
            'paragraph separator in a check step' => [static fn (): Failure => self::dirtyCheck(['scope' => ['scenario' => 'Browse', 'step' => "Slow\u{2029}page"]]), 'Browse/Slow page: check "status in [200]" failed 1 of 1 (0% passed)'],
        ];
    }

    /**
     * A failed step threshold on Buyer/Pay, with $fields replacing its own.
     *
     * @param array<string, mixed> $fields
     */
    private static function dirtyThreshold(array $fields): ThresholdResult
    {
        return self::withThresholds([$fields + ['scope' => 'step', 'scenario' => 'Buyer', 'step' => 'Pay', 'expr' => 'p95 < 5ms', 'actual' => 6, 'unit' => 'ms', 'status' => 'failed', 'passed' => false]])->thresholds[0];
    }

    /**
     * @param array<string, mixed> $fields
     */
    private static function dirtyCheck(array $fields): CheckResult
    {
        return self::withChecks([self::check($fields + ['passes' => 0, 'fails' => 1, 'rate' => 0])])->checks[0];
    }

    public function testInvalidUtf8IsStillCleaned(): void
    {
        // json_decode() never gives invalid UTF-8; a builder can be called with any array.
        $threshold = ThresholdResult::fromArray(['scope' => 'step', 'scenario' => "Buy\xFFer", 'step' => "Pay\n::error::x", 'expr' => 'p95 < 5ms', 'actual' => 6, 'unit' => 'ms', 'passed' => false]);

        $text = $threshold->describe();
        $this->assertSame("Buy\u{FFFD}er/Pay ::error::x: p95 < 5ms (actual 6ms)", $text);
        $this->assertDoesNotMatchRegularExpression(self::CONTROL, $text);
    }

    // --- the verdict ---

    public function testPassedIsTheDocumentsEvenWithAFailedThreshold(): void
    {
        $result = self::fromDocument([
            'passed' => true,
            'status' => 'completed',
            'thresholds' => [['scope' => 'test', 'expr' => 'p95 < 5ms', 'actual' => 51.679, 'unit' => 'ms', 'status' => 'failed', 'passed' => false]],
        ]);

        $this->assertTrue($result->passed());
        $this->assertSame(['p95 < 5ms (actual 51.679ms)'], self::lines($result));
    }

    public function testFailedStatusDocument(): void
    {
        $result = self::fromJson('{"passed":false,"status":"failed","thresholds":[],"checks":[],"errors":[{"type":"engine","message":"dial tcp: refused","count":1}]}');

        $this->assertFalse($result->passed());
        $this->assertSame('failed', $result->status);
        $this->assertSame([], $result->failures());
        $this->assertSame('dial tcp: refused', $result->errors[0]->message);
    }

    /**
     * @param array<string, mixed>|string $entry
     */
    #[DataProvider('passedEntries')]
    public function testThresholdPassedIsTheEntrysOwn(array|string $entry, bool $passed): void
    {
        $json = is_string($entry) ? $entry : (string) json_encode($entry);
        $result = self::fromJson('{"passed":false,"status":"completed","thresholds":[' . $json . ']}');

        $this->assertSame($passed, $result->thresholds[0]->passed);
        $this->assertSame($passed ? [] : [$result->thresholds[0]], $result->failures());
    }

    /**
     * @return array<string, array{array<string, mixed>|string, bool}>
     */
    public static function passedEntries(): array
    {
        $entry = ['scope' => 'test', 'expr' => 'p95 < 5ms', 'actual' => 6, 'unit' => 'ms'];

        return [
            'status passed, passed false' => [$entry + ['status' => 'passed', 'passed' => false], false],
            'status failed, passed true' => [$entry + ['status' => 'failed', 'passed' => true], true],
            'duplicate passed, last true' => ['{"expr":"p95 < 5ms","status":"failed","passed":false,"passed":true}', true],
            'duplicate passed, last false' => ['{"expr":"p95 < 5ms","status":"passed","passed":true,"passed":false}', false],
            'case variant Passed is not read' => ['{"expr":"p95 < 5ms","status":"passed","Passed":true}', false],
            'missing' => [$entry + ['status' => 'passed'], false],
            'string "true"' => [$entry + ['status' => 'passed', 'passed' => 'true'], false],
            'number 1' => [$entry + ['status' => 'passed', 'passed' => 1], false],
        ];
    }

    public function testThresholdFieldsOfTheWrongTypeGiveDefaults(): void
    {
        $result = self::withThresholds([['scope' => 1, 'scenario' => [], 'step' => false, 'expr' => null, 'actual' => '51', 'unit' => ['ms'], 'status' => 3, 'passed' => false]]);

        $threshold = $result->thresholds[0];
        $this->assertSame(['', null, null, '', null, '', null], [
            $threshold->scope, $threshold->scenario, $threshold->step, $threshold->expr,
            $threshold->actual, $threshold->unit, $threshold->status,
        ]);
        $this->assertSame('(actual unknown)', $threshold->describe());
    }

    #[DataProvider('infiniteActuals')]
    public function testInfiniteActualIsUnknown(string $entry, string $line): void
    {
        // 1e999 is a valid JSON number that json_decode() makes INF.
        $threshold = self::fromJson('{"passed":false,"status":"completed","thresholds":[' . $entry . ']}')->thresholds[0];

        $this->assertNull($threshold->actual);
        $this->assertSame($line, $threshold->describe());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function infiniteActuals(): array
    {
        return [
            'rate' => ['{"scope":"test","expr":"error_rate < 1%","actual":1e999,"unit":"%","status":"failed","passed":false}', 'error_rate < 1% (actual unknown)'],
            'duration' => ['{"scope":"test","expr":"p95 < 5ms","actual":1e999,"unit":"ms","status":"failed","passed":false}', 'p95 < 5ms (actual unknown)'],
            'negative rps' => ['{"scope":"test","expr":"rps > 10","actual":-1e999,"unit":"req/s","status":"failed","passed":false}', 'rps > 10 (actual unknown)'],
        ];
    }

    public function testErrorFieldsOfTheWrongTypeGiveDefaults(): void
    {
        $result = self::fromJson('{"passed":false,"status":"completed","errors":[{"type":1,"message":null,"count":"42"}]}');

        $this->assertSame(['', '', 0], [$result->errors[0]->type, $result->errors[0]->message, $result->errors[0]->count]);
    }

    public function testNonArrayEntriesAreSkipped(): void
    {
        $junk = '1,"x",null,true,[1,2],';
        $result = self::fromJson('{"passed":false,"status":"aborted",'
            . '"thresholds":[' . $junk . '{"expr":"a","passed":false}],'
            . '"checks":[' . $junk . '{"name":"b"}],'
            . '"errors":[' . $junk . '{"type":"c"}],'
            . '"abort_reason":{"reason":"threshold","thresholds":[' . $junk . '{"expr":"d","passed":false}]}}');

        $this->assertSame(['a'], array_map(static fn (ThresholdResult $t): string => $t->expr, $result->thresholds));
        $this->assertSame(['b'], array_map(static fn (CheckResult $c): string => $c->name, $result->checks));
        $this->assertSame(['c'], array_map(static fn (ErrorDetail $e): string => $e->type, $result->errors));
        $this->assertSame(['d'], array_map(static fn (ThresholdResult $t): string => $t->expr, $result->abortThresholds));
    }

    public function testListsThatAreNotJsonArraysGiveNone(): void
    {
        $result = self::fromJson('{"passed":false,"status":"completed","thresholds":{"0":{"expr":"a","passed":false},"x":{}},"checks":"x","errors":7}');

        $this->assertSame([], $result->thresholds);
        $this->assertSame([], $result->checks);
        $this->assertSame([], $result->errors);
        $this->assertSame([], $result->failures());
    }

    public function testBuildersTakeTheDecodedArray(): void
    {
        $document = self::sampleDocument('threshold-failed');
        $result = self::sample('threshold-failed');
        $this->assertIsArray($document['thresholds']);
        $this->assertIsArray($document['thresholds'][0]);
        $this->assertIsArray($document['checks']);
        $this->assertIsArray($document['checks'][0]);
        $this->assertIsArray($document['errors']);
        $this->assertIsArray($document['errors'][0]);

        $this->assertEquals($result->thresholds[0], ThresholdResult::fromArray($document['thresholds'][0]));
        $this->assertEquals($result->checks[0], CheckResult::fromArray($document['checks'][0]));
        $this->assertEquals($result->errors[0], ErrorDetail::fromArray($document['errors'][0]));
    }

    // --- helpers ---

    /**
     * @return list<string>
     */
    private static function lines(Result $result): array
    {
        return array_map(static fn (Failure $f): string => $f->describe(), $result->failures());
    }

    /**
     * A failed check "status in [200]" on Browse/Slow page, with $fields replacing its own.
     *
     * @param array<string, mixed> $fields
     *
     * @return array<string, mixed>
     */
    private static function check(array $fields): array
    {
        return $fields + [
            'name' => 'status in [200]',
            'scope' => ['scenario' => 'Browse', 'step' => 'Slow page'],
            'type' => 'status',
            'on_fail' => 'fail',
            'passes' => 194,
            'fails' => 3,
            'rate' => 98.47715736040608,
        ];
    }

    /**
     * @param list<array<string, mixed>> $thresholds
     */
    private static function withThresholds(array $thresholds): Result
    {
        return self::fromDocument(['passed' => false, 'status' => 'completed', 'thresholds' => $thresholds]);
    }

    /**
     * @param list<array<string, mixed>> $checks
     */
    private static function withChecks(array $checks): Result
    {
        return self::fromDocument(['passed' => false, 'status' => 'completed', 'checks' => $checks]);
    }

    private static function sample(string $name): Result
    {
        $result = Result::fromEngineOutput((string) file_get_contents(self::SAMPLES . '/' . $name . '/result.json'));
        self::assertNotNull($result);

        return $result;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function sampleDocument(string $name): array
    {
        $document = json_decode((string) file_get_contents(self::SAMPLES . '/' . $name . '/result.json'), true);
        self::assertIsArray($document);

        return $document;
    }

    /**
     * @param array<array-key, mixed> $document
     */
    private static function fromDocument(array $document): Result
    {
        return self::fromJson((string) json_encode($document, JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function fromJson(string $json): Result
    {
        $result = Result::fromEngineOutput($json . "\n");
        self::assertNotNull($result);

        return $result;
    }
}
