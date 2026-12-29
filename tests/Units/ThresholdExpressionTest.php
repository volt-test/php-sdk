<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\ThresholdExpression;
use VoltTest\VoltTest;

/**
 * The PHP threshold check against the contract parser's own tests
 * (contract/thresholds/parser_test.go, see files/contract/SOURCE.md): PHP never refuses what Parse
 * accepts, and refuses with Parse's message.
 */
class ThresholdExpressionTest extends TestCase
{
    // TestMetrics in parser_test.go, literally.
    private const CONTRACT_METRICS = [
        'avg', 'bytes_received', 'bytes_sent', 'check_rate', 'dropped_iterations', 'error_rate', 'failed',
        'interrupted_iterations', 'iteration_duration', 'iteration_duration_avg', 'iteration_duration_max', 'iteration_duration_min',
        'iteration_duration_p50', 'iteration_duration_p75', 'iteration_duration_p90', 'iteration_duration_p95',
        'iteration_duration_p99', 'iteration_duration_p99.9',
        'iterations', 'max', 'min',
        'p50', 'p75', 'p90', 'p95', 'p99', 'p99.9',
        'requests', 'rps',
        'ttfb', 'ttfb_avg', 'ttfb_max', 'ttfb_min', 'ttfb_p50', 'ttfb_p75', 'ttfb_p90', 'ttfb_p95', 'ttfb_p99', 'ttfb_p99.9',
    ];

    // TestParseErrors rows Parse refuses and PHP leaves to the engine: unknown metric names, values
    // that round to zero or overflow a float, and the x1024 size units' whole-byte check.
    private const LEFT_TO_ENGINE = [
        'p98 < 5ms',
        'p99.99 < 5ms',
        'ttfb_p42 < 5ms',
        'iteration_duration_p1 < 5ms',
        'P95 < 5ms',
        'latency < 5ms',
        'interrupted < 5',
        'bytes_sent < 0.1kib',
        'bytes_sent < 1.0000000000000000001gib',
        'bytes_sent < 4096.000000000000000001kib',
        'too small: duration',
        'too small: rate',
        'too large: rps',
        'too large: gib',
        'too large: minutes',
    ];

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    /**
     * Every expression the contract's parser tests accept.
     *
     * @return array<string, array{string}>
     */
    public static function valid(): array
    {
        $exprs = [];

        // TestParseEveryMetric, TestValidFor and TestThresholdValid: every metric with a value of its kind.
        $every = ['duration' => '250ms', 'rate' => '2.5%', 'count' => '10', 'size' => '50kb', 'throughput' => '120.5'];
        $sample = ['duration' => '1s', 'rate' => '1%', 'count' => '1', 'size' => '1kb', 'throughput' => '1'];
        $atLeast = ['duration' => '1s', 'rate' => '100%', 'count' => '0', 'size' => '1kib', 'throughput' => '0.5'];
        foreach (self::CONTRACT_METRICS as $name) {
            $kind = self::kindOf($name);
            $exprs[] = $name . ' < ' . $every[$kind];
            $exprs[] = $name . '>' . $sample[$kind];
            $exprs[] = $name . ' >= ' . $atLeast[$kind];
        }
        $exprs[] = 'dropped_iterations == 0';
        $exprs[] = 'interrupted_iterations == 0';

        // TestParseOperators.
        foreach (['<', '<=', '>', '>=', '=='] as $op) {
            $exprs[] = 'p99' . $op . '1s';
            $exprs[] = 'p99 ' . $op . ' 1s';
            $exprs[] = "  p99\t" . $op . "\n1s\r\n";
            $exprs[] = 'p99' . $op . ' 1s';
            $exprs[] = 'p99 ' . $op . '1s';
        }

        // TestParseValues.
        array_push(
            $exprs,
            'p95 < 1us',
            "p95 < 1\u{00b5}s",
            "p95 < 1\u{03bc}s",
            "p95 < 1\u{00b5}S",
            'p95 < 1US',
            'p95 < 2.5us',
            'p95 < 500ms',
            'p95 < 500MS',
            'p95 < 0.5ms',
            'p95 < 2s',
            'p95 < 2S',
            'p95 < 1.5s',
            'p95 < 1m',
            'p95 < 1M',
            'p95 < 1.5m',
            'p95 < 0s',
            'ttfb_p99.9 <= 007ms',
            'error_rate < 1%',
            'error_rate < 0.5%',
            'error_rate <= 100%',
            'error_rate == 0%',
            'check_rate > 99.9%',
            'check_rate > 0.07%',
            'requests > 1000',
            'failed == 0',
            'iterations >= 10.0',
            'dropped_iterations == 0',
            'interrupted_iterations == 3',
            'rps > 100',
            'rps > 0.25',
            'bytes_sent < 100',
            'bytes_sent < 100b',
            'bytes_sent < 100B',
            'bytes_sent < 50kb',
            'bytes_sent < 50KB',
            'bytes_sent < 1.5mb',
            'bytes_sent < 2gb',
            'bytes_received < 1kib',
            'bytes_received < 1KiB',
            'bytes_received < 0.5mib',
            'bytes_sent < 1.001kb',
            'bytes_sent < 0.25kib',
            'bytes_sent < 0.0009765625kib',
            'bytes_sent < 1.5mib',
            'bytes_sent < 1000000000000.000000000kb',
            'bytes_sent < 1.0b',
            'p95 < 0.000001us',
            'rps > 0.0001',
            'bytes_received < 2gib',
            'bytes_received < 2GIB',
        );

        // TestString.
        array_push(
            $exprs,
            'p95<0.5s',
            'p95 < 500000us',
            'p95<=1.5m',
            'p95 < 999us',
            'p95 < 0.001ms',
            'p95 < 0.0001ms',
            'ttfb_p99.9 >= 1000ms',
            'ttfb<1s',
            'error_rate<0.07%',
            'error_rate < 100%',
            'check_rate>=99.990%',
            'requests==010',
            'interrupted_iterations==00',
            'rps>0.10',
            'bytes_sent < 1kib',
            'bytes_sent < 1500000',
            'bytes_received<2gib',
            'bytes_received < 12b',
            'iteration_duration_max < 2m',
        );

        // TestStringExact.
        array_push(
            $exprs,
            'error_rate < 0.07%',
            'error_rate < 33.333333333333333333%',
            'check_rate > 0.000000000000000000001%',
            'p95 < 0.1ms',
            'p95 < 0.3us',
            'p95 < 123456789.987654321s',
            'p95 < 0.7m',
            'p95 < 1.1m',
            'rps > 0.1',
            'rps > 1797693134862315700000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000000',
            'bytes_sent < 0.3kb',
            'bytes_sent < 1.000000000000000000gb',
            'p95 < 0.' . str_repeat('0', 300) . '1us',
            'p95 < 0.000000000000000000000000000001us',
        );

        $cases = [];
        foreach ($exprs as $expr) {
            $cases[self::label($expr)] = [$expr];
        }

        return $cases;
    }

    #[DataProvider('valid')]
    public function testPhpAcceptsTheSyntaxParseAccepts(string $expr): void
    {
        $this->assertNull(ThresholdExpression::syntaxProblem($expr));
    }

    #[DataProvider('valid')]
    public function testAValidExpressionGetsOnlyAScopeOrNotMeasuredProblem(string $expr): void
    {
        $metric = self::metricOf($expr);
        $notMeasured = "{$metric} is not measured by the 2.0 engine yet, so a threshold on it can't pass; remove it";
        $notOnAStep = "{$metric} is not available on a step; use it on the test or a scenario";
        $measured = ! in_array($metric, ['bytes_sent', 'bytes_received'], true);
        $onAStep = ! in_array($metric, ThresholdExpression::NOT_ON_A_STEP, true);

        $this->assertSame($measured ? null : $notMeasured, ThresholdExpression::problem($expr));
        $this->assertSame($onAStep ? ($measured ? null : $notMeasured) : $notOnAStep, ThresholdExpression::problem($expr, true));
    }

    public function testTheValidCorpusIsComplete(): void
    {
        // 39 metrics x 3 values, 2 named rows, 25 operator forms, 50 TestParseValues, 19 TestString and
        // 14 TestStringExact rows (227), less 4 repeats.
        $this->assertCount(223, self::valid());
    }

    /**
     * TestParseErrors, every row in order, with the text Go's test looks for.
     *
     * @return array<string, array{string, string}>
     */
    public static function errors(): array
    {
        $rows = [
            ['', 'the expression is empty'],
            ['   ', 'the expression is empty'],
            ['< 5ms', 'missing metric'],
            ['p98 < 5ms', 'unknown metric "p98"; the percentiles are p50, p75, p90, p95, p99 and p99.9'],
            ['p99.99 < 5ms', 'unknown metric "p99.99"; the percentiles are'],
            ['ttfb_p42 < 5ms', 'unknown metric "ttfb_p42"; ttfb takes avg, min, max, p50, p75, p90, p95, p99 or p99.9'],
            ['iteration_duration_p1 < 5ms', 'iteration_duration takes avg'],
            ['P95 < 5ms', 'metric names are lowercase: "p95"'],
            ['latency < 5ms', 'unknown metric "latency"; the metrics are avg'],
            ['interrupted < 5', 'iterations, dropped_iterations and interrupted_iterations'],
            ['interrupted_iterations > 1ms', 'interrupted_iterations is a count'],
            ['p95', 'missing operator after p95'],
            ['p95 5ms', 'expected an operator (<, <=, >, >= or ==) after p95, got "5"'],
            ['p95 = 5ms', 'use "==" to compare for equality, not "="'],
            ['p95=5ms', 'use "==" to compare for equality'],
            ['p95 != 5ms', '"!=" is not supported'],
            ['p95 =< 5ms', 'did you mean "<="?'],
            ['p95 => 5ms', 'did you mean ">="?'],
            ['p95 <> 5ms', 'expected a number after "<", got ">"'],
            ['p95 === 5ms', 'expected a number after "==", got "="'],
            ['p95 <', 'missing value after "<"'],
            ['p95 < ', 'missing value after "<"'],
            ['p95 < -5ms', 'must not be negative'],
            ['failed > -1', 'must not be negative'],
            ['p95 < +5ms', 'remove the "+" sign'],
            ['p95 < .5s', 'write a digit before the decimal point'],
            ['p95 < 5.s', 'a decimal point must be followed by digits'],
            ['p95 < 5.', 'a decimal point must be followed by digits'],
            ['p95 < 1.2.3s', 'at most one decimal point'],
            ['p95 < 1e3ms', 'exponents are not supported'],
            ['p95 < 1E+3ms', 'exponents are not supported'],
            ['rps > 1e-3', 'exponents are not supported'],
            ['p95 < 500ms garbage', 'unexpected "g" after the value'],
            ['p95 < 500ms;', 'unexpected ";" after the value'],
            ['p95 < 500ms < 1s', 'unexpected "<" after the value'],
            ['p95 < 500 ms', 'remove the space between the number and its unit'],
            ['p95 < 5ms5', 'unexpected "5" after the value'],
            ['p95 < x', 'expected a number after "<", got "x"'],
            ['p95 < 500', 'p95 is a duration and needs a unit (us, ms, s or m); did you mean "500ms"?'],
            ['ttfb < 1', 'ttfb is a duration and needs a unit'],
            ['p95 < 5ns', '"ns" is not supported'],
            ['p95 < 5%', 'p95 is a duration; use us, ms, s or m, not "%"'],
            ['p95 < 5kb', 'p95 is a duration; use us, ms, s or m, not "kb"'],
            ['p95 < 5h', 'not "h"'],
            ['error_rate < 5', 'error_rate is a rate and needs "%"; did you mean "5%"?'],
            ['error_rate < 0.05', 'did you mean "0.05%" (or "5%" if 0.05 is a fraction)?'],
            ['check_rate > 1', 'did you mean "1%" (or "100%" if 1 is a fraction)?'],
            ['error_rate < 5ms', 'error_rate is a rate; write a percentage such as 5%, not "ms"'],
            ['error_rate < 101%', 'a rate cannot exceed 100%'],
            ['requests > 10ms', 'requests is a count; write a plain number such as 100, without "ms"'],
            ['failed < 1%', 'failed is a count; write a plain number'],
            ['iterations > 1.5', 'iterations is a count; use a whole number'],
            ['rps > 10%', 'rps is requests per second; write a plain number such as 100, without "%"'],
            ['rps > 10s', 'without "s"'],
            ['bytes_sent < 5ms', 'bytes_sent is a size; use b, kb, mb, gb, kib, mib or gib (or a plain number of bytes), not "ms"'],
            ['bytes_sent < 5%', 'bytes_sent is a size'],
            ['bytes_sent < 0.5', 'bytes_sent is a size; use a whole number of bytes'],
            ['bytes_sent < 1.5b', 'bytes_sent is a size; use a whole number of bytes'],
            ['bytes_sent < 1000000000.000000001', 'bytes_sent is a size; use a whole number of bytes'],
            ['bytes_sent < 0.1kib', 'use a whole number of bytes ("0.1kib" is "102.4" bytes)'],
            ['bytes_sent < 1.0001KB', '("1.0001KB" is "1000.1" bytes)'],
            ['bytes_sent < 1.000000000000000001gb', '("1.000000000000000001gb" is "1000000000.000000001" bytes)'],
            ['bytes_sent < 1000000000000.000000001kb', '("1000000000000.000000001kb" is "1000000000000000.000001" bytes)'],
            ['bytes_sent < 1.0000000000000000001gib', '("1.0000000000000000001gib" is "1073741824.0000000001073741824" bytes)'],
            ['bytes_sent < 4096.000000000000000001kib', 'use a whole number of bytes'],
            ['bytes_sent < 0.0000000001' . str_repeat('0', 300) . '1kb', 'use a whole number of bytes ("0.0000000001000'],
            ["p95 < 1\u{039c}s", "\"\u{039c}s\" starts with the Greek capital letter Mu, not an ASCII M; write \"us\" (or \"\u{00b5}s\") for microseconds, or \"ms\" for milliseconds"],
            ["p95 < 500\u{039c}S", 'Greek capital letter Mu'],
            ["bytes_sent < 5\u{039c}B", "\"\u{039c}B\" starts with the Greek capital letter Mu, not an ASCII M; write \"mb\" for megabytes (or \"mib\" for mebibytes)"],
            ["bytes_sent < 5\u{039c}ib", 'write "mb" for megabytes'],
            ["requests > 5\u{039c}", 'requests is a count'],
            ["bytes_sent < 5\u{212a}b", "bytes_sent is a size; use b, kb, mb, gb, kib, mib or gib (or a plain number of bytes), not \"\u{212a}b\""],
            ["bytes_sent < 5\u{212a}ib", 'is a size'],
            ["p95 < 5m\u{0455}", 'p95 is a duration'],
            ["p95 < 5\u{00b5}\u{00b5}s", 'p95 is a duration'],
            ["p95 < 5u\u{00b5}s", 'p95 is a duration'],
            ['p95 < 0.' . str_repeat('0', 330) . '1us', 'the value is too small'],
            ['error_rate < 0.' . str_repeat('0', 330) . '1%', 'the value is too small'],
            ['rps > 1' . str_repeat('0', 400), 'the value is too large'],
            ['bytes_sent < 1' . str_repeat('0', 300) . 'gib', 'the value is too large'],
            ['p95 < 1' . str_repeat('0', 302) . 'm', 'the value is too large'],
        ];

        $named = [
            'p95 < 0.' . str_repeat('0', 330) . '1us' => 'too small: duration',
            'error_rate < 0.' . str_repeat('0', 330) . '1%' => 'too small: rate',
            'rps > 1' . str_repeat('0', 400) => 'too large: rps',
            'bytes_sent < 1' . str_repeat('0', 300) . 'gib' => 'too large: gib',
            'p95 < 1' . str_repeat('0', 302) . 'm' => 'too large: minutes',
        ];
        $cases = [];
        foreach ($rows as [$expr, $want]) {
            $cases[$named[$expr] ?? self::label($expr)] = [$expr, $want];
        }

        return $cases;
    }

    #[DataProvider('errors')]
    public function testPhpRefusesWithParsesMessageOrLeavesItToTheEngine(string $expr, string $want): void
    {
        $problem = ThresholdExpression::syntaxProblem($expr);

        if (in_array($this->dataName(), self::LEFT_TO_ENGINE, true)) {
            $this->assertNull($problem);

            return;
        }
        $this->assertNotNull($problem);
        $this->assertStringStartsWith('invalid threshold ' . self::quote($expr) . ': ', $problem);
        $this->assertStringContainsString($want, $problem);
        // Syntax comes first at every scope.
        $this->assertSame($problem, ThresholdExpression::problem($expr));
        $this->assertSame($problem, ThresholdExpression::problem($expr, true));
    }

    public function testTheErrorCorpusAndWhatIsLeftToTheEngineAreComplete(): void
    {
        $this->assertCount(81, self::errors());
        $this->assertCount(15, self::LEFT_TO_ENGINE);
        foreach (self::LEFT_TO_ENGINE as $key) {
            $this->assertArrayHasKey($key, self::errors());
        }
    }

    public function testFullMessages(): void
    {
        $this->assertSame(
            'invalid threshold "p95 < 500": p95 is a duration and needs a unit (us, ms, s or m); did you mean "500ms"?',
            ThresholdExpression::problem('p95 < 500')
        );
        $this->assertSame(
            'invalid threshold "error_rate < 0.01": error_rate is a rate and needs "%"; did you mean "0.01%" (or "1%" if 0.01 is a fraction)?',
            ThresholdExpression::problem('error_rate < 0.01')
        );
        $this->assertSame(
            'invalid threshold "error_rate < 1": error_rate is a rate and needs "%"; did you mean "1%" (or "100%" if 1 is a fraction)?',
            ThresholdExpression::problem('error_rate < 1')
        );
        $this->assertSame(
            'invalid threshold "error_rate < 5": error_rate is a rate and needs "%"; did you mean "5%"?',
            ThresholdExpression::problem('error_rate < 5')
        );
        $this->assertSame(
            'invalid threshold "": the expression is empty; write <metric> <operator> <value>, e.g. "p95 < 500ms"',
            ThresholdExpression::problem('')
        );
        $this->assertSame(
            'invalid threshold "p95": missing operator after p95; use <, <=, >, >= or ==',
            ThresholdExpression::problem('p95')
        );
        $this->assertSame(
            'invalid threshold "bytes_sent < 1.0001KB": bytes_sent is a size; use a whole number of bytes ("1.0001KB" is "1000.1" bytes)',
            ThresholdExpression::syntaxProblem('bytes_sent < 1.0001KB')
        );
    }

    public function testInvalidUtf8IsRefused(): void
    {
        $this->assertSame(
            "invalid threshold \"p95 < 5ms\u{fffd}\": the expression is not valid UTF-8",
            ThresholdExpression::problem("p95 < 5ms\xff")
        );
        // Before the unknown-metric pass-through.
        $this->assertSame(
            "invalid threshold \"foo\u{fffd} < 1\": the expression is not valid UTF-8",
            ThresholdExpression::problem("foo\xff < 1")
        );
    }

    public function testCountTakesAWholeNumberWithZeroFraction(): void
    {
        $this->assertSame(['requests > 10.0', 'failed < 1'], VoltTest::create('T')->thresholds(['requests > 10.0'])->toArray()['thresholds']);
    }

    public function testLongValuesAreCutInHints(): void
    {
        foreach ([
            'p90 > ' . str_repeat('1', 5000),
            'error_rate < ' . str_repeat('1', 5000),
            'error_rate < 0.' . str_repeat('1', 5000),
        ] as $expr) {
            $problem = ThresholdExpression::problem($expr);
            $this->assertNotNull($problem);
            $this->assertLessThanOrEqual(1024, strlen($problem));
        }

        $this->assertSame(
            'invalid threshold "error_rate < 0.' . str_repeat('1', 113) . '...": error_rate is a rate and needs "%"; did you mean "0.'
            . str_repeat('1', 126) . '..." (or "11.' . str_repeat('1', 125) . '..." if 0.' . str_repeat('1', 126) . '... is a fraction)?',
            ThresholdExpression::problem('error_rate < 0.' . str_repeat('1', 5000))
        );

        // A long expression is cut on a UTF-8 boundary.
        $problem = ThresholdExpression::problem('p95 < 5ms ' . str_repeat("\u{e9}", 200));
        $this->assertNotNull($problem);
        $this->assertLessThanOrEqual(300, strlen($problem));
        $this->assertStringContainsString("\u{e9}...\"", $problem);
        $this->assertSame(1, preg_match('//u', $problem));
    }

    public function testShiftDecimal(): void
    {
        $this->assertSame('150', ThresholdExpression::shiftDecimal('1.5', 2));
        $this->assertSame('0.005', ThresholdExpression::shiftDecimal('5', -3));
        $this->assertSame('5', ThresholdExpression::shiftDecimal('0.05', 2));
        $this->assertSame('1', ThresholdExpression::shiftDecimal('0.01', 2));
        $this->assertSame('102.4', ThresholdExpression::shiftDecimal('0.1024', 3));
        $this->assertSame('0', ThresholdExpression::shiftDecimal('000', 2));
        $this->assertSame('7', ThresholdExpression::shiftDecimal('007', 0));
        $this->assertSame('1000000000.000000001', ThresholdExpression::shiftDecimal('1.000000000000000001', 9));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function messagesByLevel(): array
    {
        $p95 = 'thresholds[0]: invalid threshold "p95 < 500": p95 is a duration and needs a unit (us, ms, s or m); did you mean "500ms"?';
        $rate = 'thresholds[0]: invalid threshold "error_rate < 0.01": error_rate is a rate and needs "%"; did you mean "0.01%" (or "1%" if 0.01 is a fraction)?';
        $one = 'thresholds[1]: invalid threshold "error_rate < 1": error_rate is a rate and needs "%"; did you mean "1%" (or "100%" if 1 is a fraction)?';

        return [
            'test: p95' => ['test', 'p95 < 500', $p95],
            'test: error_rate' => ['test', 'error_rate < 0.01', $rate],
            'test: plain 1' => ['test', 'error_rate < 1', $one],
            'scenario: p95' => ['scenario', 'p95 < 500', "scenario 'S': " . $p95],
            'scenario: error_rate' => ['scenario', 'error_rate < 0.01', "scenario 'S': " . $rate],
            'scenario: plain 1' => ['scenario', 'error_rate < 1', "scenario 'S': " . $one],
            'step: p95' => ['step', 'p95 < 500', "step 'Products': " . $p95],
            'step: error_rate' => ['step', 'error_rate < 0.01', "step 'Products': " . $rate],
            'step: plain 1' => ['step', 'error_rate < 1', "step 'Products': " . $one],
        ];
    }

    #[DataProvider('messagesByLevel')]
    public function testEveryLevelGivesTheFullMessage(string $level, string $expr, string $message): void
    {
        // The plain-1 rows sit second, to show the index.
        $thresholds = $expr === 'error_rate < 1' ? ['p95 < 1s', $expr] : [$expr];

        $this->assertSame($message, $this->refusal($level, $thresholds));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function notMeasured(): array
    {
        $cases = [];
        foreach (['test', 'scenario', 'step'] as $level) {
            foreach (['bytes_sent < 1kb', 'bytes_received < 2MiB', ' bytes_sent<=100'] as $expr) {
                $cases["{$level}: {$expr}"] = [$level, $expr];
            }
        }

        return $cases;
    }

    #[DataProvider('notMeasured')]
    public function testByteMetricsAreRefusedAtEveryLevel(string $level, string $expr): void
    {
        $metric = self::metricOf($expr);
        $prefix = ['test' => '', 'scenario' => "scenario 'S': ", 'step' => "step 'Products': "][$level];

        $this->assertSame(
            $prefix . "thresholds[1]: {$metric} is not measured by the 2.0 engine yet, so a threshold on it can't pass; remove it",
            $this->refusal($level, ['p95 < 1s', $expr])
        );
    }

    public function testByteMetricSyntaxIsCheckedFirst(): void
    {
        $this->assertSame(
            'thresholds[0]: invalid threshold "bytes_sent < 1.5b": bytes_sent is a size; use a whole number of bytes',
            $this->refusal('test', ['bytes_sent < 1.5b'])
        );
    }

    /**
     * Names the engine reads and decides on; PHP checks nothing after the name.
     *
     * @return array<string, array{string}>
     */
    public static function unknownNames(): array
    {
        return [
            'unknown metric' => ['foo < 1'],
            'case variant' => ['Iterations > 0'],
            'unknown percentile' => ['p98 < 5'],
            'unknown with a bad operator' => ['latency != 5'],
            'unknown alone' => ['latency'],
        ];
    }

    #[DataProvider('unknownNames')]
    public function testUnknownNamesPassThroughOnTheTestAndAScenario(string $expr): void
    {
        $this->assertNull(ThresholdExpression::problem($expr));
        $this->assertSame([$expr, 'failed < 1'], VoltTest::create('T')->thresholds([$expr])->toArray()['thresholds']);
        $this->assertSame([$expr], (new ScenarioBuilder('S'))->thresholds([$expr])->toArray()['thresholds']);
    }

    public function testFromJsonChecksTopLevelStrings(): void
    {
        $definition = static fn (string $threshold): string => json_encode([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'duration' => '30s',
            'thresholds' => ['p95 < 1s', $threshold],
        ], JSON_THROW_ON_ERROR);

        foreach ([
            'p95 < 500' => 'fromJson(): thresholds[1]: invalid threshold "p95 < 500": p95 is a duration and needs a unit (us, ms, s or m); did you mean "500ms"?',
            'bytes_sent < 1kb' => "fromJson(): thresholds[1]: bytes_sent is not measured by the 2.0 engine yet, so a threshold on it can't pass; remove it",
        ] as $threshold => $message) {
            try {
                VoltTest::fromJson($definition($threshold));
                $this->fail("fromJson() took {$threshold}");
            } catch (ConfigException $e) {
                $this->assertSame($message, $e->getMessage());
            }
        }
    }

    public function testFromJsonKeepsImportedScenarioAndStepStringsUnchecked(): void
    {
        $json = json_encode([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'duration' => '30s',
            'scenarios' => [[
                'name' => 'S',
                'thresholds' => ['bytes_sent < 1kb', 'p95 < 500'],
                'steps' => [[
                    'name' => 'A',
                    'request' => ['method' => 'GET', 'url' => 'https://e.example/'],
                    'thresholds' => ['bytes_received < 2MiB', 'error_rate < 0.01'],
                ]],
            ]],
        ], JSON_THROW_ON_ERROR);

        $definition = json_decode(VoltTest::fromJson($json)->toJson(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($definition);
        $this->assertIsArray($definition['scenarios']);
        $scenario = $definition['scenarios'][0];
        $this->assertIsArray($scenario);
        $this->assertSame(['bytes_sent < 1kb', 'p95 < 500'], $scenario['thresholds']);
        $this->assertIsArray($scenario['steps']);
        $this->assertIsArray($scenario['steps'][0]);
        $this->assertSame(['bytes_received < 2MiB', 'error_rate < 0.01'], $scenario['steps'][0]['thresholds']);
    }

    public function testInvalidThresholdMessageEscapesInvisibleCharacters(): void
    {
        $this->assertSame(
            'invalid threshold "p95 < 500\\u00a0ms": unexpected "\\u00a0" after the value',
            ThresholdExpression::problem("p95 < 500\u{a0}ms")
        );
    }

    /**
     * @param list<string> $thresholds
     */
    private function refusal(string $level, array $thresholds): string
    {
        try {
            match ($level) {
                'test' => VoltTest::create('T')->thresholds($thresholds),
                'scenario' => (new ScenarioBuilder('S'))->thresholds($thresholds),
                default => (new Step('Products'))->get('https://example.com/products')->thresholds($thresholds),
            };
        } catch (ConfigException $e) {
            return $e->getMessage();
        }
        $this->fail('thresholds were accepted on the ' . $level);
    }

    private static function kindOf(string $name): string
    {
        return match ($name) {
            'error_rate', 'check_rate' => 'rate',
            'requests', 'failed', 'iterations', 'dropped_iterations', 'interrupted_iterations' => 'count',
            'bytes_sent', 'bytes_received' => 'size',
            'rps' => 'throughput',
            default => 'duration',
        };
    }

    private static function metricOf(string $expr): string
    {
        $rest = ltrim($expr, " \t\n\r");

        return substr($rest, 0, strcspn($rest, " \t\n\r<>=!"));
    }

    // Go's %q for the printable text these tests use.
    private static function quote(string $text): string
    {
        $short = strlen($text) <= 128 ? $text : substr($text, 0, 128) . '...';

        return '"' . str_replace(["\\", '"', "\t", "\n", "\r"], ['\\\\', '\\"', '\t', '\n', '\r'], $short) . '"';
    }

    private static function label(string $expr): string
    {
        $label = strlen($expr) > 60 ? substr($expr, 0, 40) . '...(' . strlen($expr) . ' bytes)' : $expr;

        return $label === '' ? '(empty)' : addcslashes($label, "\0..\37");
    }
}
