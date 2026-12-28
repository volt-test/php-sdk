<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\Threshold;
use VoltTest\ThresholdExpression;
use VoltTest\VoltTest;

class ThresholdTest extends TestCase
{
    // Written out here so the test doesn't read the code it checks.
    private const OPERATORS = ['below' => '<', 'atMost' => '<=', 'above' => '>', 'atLeast' => '>=', 'exactly' => '=='];

    // A typed value for each kind and the text its string is written with.
    private const VALUES = [
        'duration' => ['250ms', '250ms'],
        'rate' => ['1.5%', '1.5%'],
        'count' => [5, '5'],
        'throughput' => [12.5, '12.5'],
    ];

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function measuredMetrics(): array
    {
        $cases = [];
        foreach (ThresholdContractTest::contractMetrics() as $metric => $kind) {
            if (! in_array($metric, ThresholdExpression::NOT_MEASURED, true)) {
                $cases[$metric] = [$metric, $kind];
            }
        }

        return $cases;
    }

    public function testThereAre37MeasuredMetrics(): void
    {
        $this->assertCount(37, self::measuredMetrics());
    }

    #[DataProvider('measuredMetrics')]
    public function testATypedRuleWritesTheSameJsonAsItsString(string $metric, string $kind): void
    {
        [$value, $text] = self::VALUES[$kind];
        $typed = [];
        $strings = [];
        foreach (self::OPERATORS as $word => $op) {
            $typed[] = self::factory($metric, [$word => $value]);
            $strings[] = "{$metric} {$op} {$text}";
        }

        $this->assertSame($strings, array_map(static fn (Threshold $t): string => $t->expression(), $typed));
        // The test level adds "failed < 1" unless the rules limit errors themselves.
        $written = in_array($metric, ['error_rate', 'failed'], true) ? $strings : [...$strings, 'failed < 1'];
        $this->assertSame($written, VoltTest::create('T')->thresholds($typed)->toArray()['thresholds']);
        $this->assertSame(
            VoltTest::create('T')->thresholds($strings)->toArray()['thresholds'],
            VoltTest::create('T')->thresholds($typed)->toArray()['thresholds']
        );
        $this->assertSame(
            (new ScenarioBuilder('S'))->thresholds($strings)->toArray()['thresholds'],
            (new ScenarioBuilder('S'))->thresholds($typed)->toArray()['thresholds']
        );
        if (! in_array($metric, ThresholdContractTest::contractNotOnAStep(), true)) {
            $this->assertSame(
                self::step()->thresholds($strings)->toArray()['thresholds'],
                self::step()->thresholds($typed)->toArray()['thresholds']
            );
        }
    }

    /**
     * Other value forms each kind takes, and the text they write.
     *
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function valueForms(): array
    {
        return [
            'Duration' => ['p95', ['below' => Duration::milliseconds(500)], 'p95 < 500ms'],
            'Duration seconds' => ['p95', ['below' => Duration::seconds(2)], 'p95 < 2000ms'],
            'Duration zero, not below' => ['p95', ['atLeast' => Duration::milliseconds(0)], 'p95 >= 0ms'],
            'seconds with a fraction' => ['p99', ['below' => '1.5s'], 'p99 < 1.5s'],
            'microseconds' => ['ttfbP50', ['below' => '800us'], 'ttfb_p50 < 800us'],
            'micro sign' => ['ttfbP50', ['below' => "800\u{00b5}s"], "ttfb_p50 < 800\u{00b5}s"],
            'minutes' => ['iterationDurationMax', ['atMost' => '2m'], 'iteration_duration_max <= 2m'],
            'unit case kept' => ['p95', ['below' => '500MS'], 'p95 < 500MS'],
            'whole rate' => ['errorRate', ['below' => '1%'], 'error_rate < 1%'],
            'rate 100%' => ['checkRate', ['exactly' => '100%'], 'check_rate == 100%'],
            'rate 0%, not below' => ['errorRate', ['exactly' => '0%'], 'error_rate == 0%'],
            'rate 100.0%' => ['checkRate', ['atMost' => '100.0%'], 'check_rate <= 100.0%'],
            'rate 100%, at least' => ['checkRate', ['atLeast' => '100%'], 'check_rate >= 100%'],
            'rate just under 100%, above' => ['checkRate', ['above' => '99.99%'], 'check_rate > 99.99%'],
            'count 0, not below' => ['droppedIterations', ['exactly' => 0], 'dropped_iterations == 0'],
            'rps int' => ['rps', ['atLeast' => 50], 'rps >= 50'],
            'rps 50.0' => ['rps', ['atLeast' => 50.0], 'rps >= 50'],
            'rps 0.5' => ['rps', ['atLeast' => 0.5], 'rps >= 0.5'],
            'rps 1e-5' => ['rps', ['atLeast' => 1e-5], 'rps >= 0.00001'],
            'rps 1e20' => ['rps', ['atLeast' => 1e20], 'rps >= 100000000000000000000'],
            'rps -0.0' => ['rps', ['atLeast' => -0.0], 'rps >= 0'],
            'rps 0.1 + 0.2' => ['rps', ['atLeast' => 0.1 + 0.2], 'rps >= 0.30000000000000004'],
        ];
    }

    /**
     * @param array<string, mixed> $words
     */
    #[DataProvider('valueForms')]
    public function testValueForms(string $method, array $words, string $expression): void
    {
        $threshold = self::call($method, $words);

        $this->assertSame($expression, $threshold->expression());
        $written = $method === 'errorRate' ? [$expression] : [$expression, 'failed < 1'];
        $this->assertSame($written, VoltTest::create('T')->thresholds([$threshold])->toArray()['thresholds']);
    }

    public function testTheByteMetricsGiveTheSameProblemAsTheirStrings(): void
    {
        foreach (['bytes_sent' => 'bytesSent', 'bytes_received' => 'bytesReceived'] as $metric => $method) {
            $problem = "{$metric} is not measured by the 2.0 engine yet, so a threshold on it can't pass; remove it";
            $this->assertSame(ThresholdExpression::problem("{$metric} < 1kb"), $problem);
            foreach (['below' => '1kb', 'atMost' => 1000, 'above' => '1MiB', 'atLeast' => 0, 'exactly' => '2gb'] as $word => $value) {
                $this->assertThrows("Threshold::{$method}(): {$problem}", static fn () => self::call($method, [$word => $value]));
            }
            $this->assertThrows("Threshold::make(): {$problem}", static fn () => Threshold::make("{$metric} < 1kb"));
            $this->assertThrows("thresholds[0]: {$problem}", static fn () => VoltTest::create('T')->thresholds(["{$metric} < 1kb"]));
        }
    }

    /**
     * The value checks come before the not-measured refusal.
     *
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function byteArgumentErrors(): array
    {
        return [
            'no word' => ['bytesSent', [], 'Threshold::bytesSent() needs one of below:, atMost:, above:, atLeast: or exactly:'],
            'two words' => ['bytesReceived', ['below' => '1kb', 'above' => 0], 'Threshold::bytesReceived() takes only one of below:, atMost:, above:, atLeast: or exactly:, got below: and above:'],
            'bad unit' => ['bytesSent', ['below' => '1%'], 'Threshold::bytesSent() below: must be a whole number of bytes, or a number and a unit (b, kb, mb, gb, kib, mib or gib) such as "50kb", got "1%"'],
            'part of a byte' => ['bytesReceived', ['below' => '1.5b'], 'Threshold::bytesReceived() below: must be a whole number of bytes, got "1.5b"'],
            'never passes' => ['bytesSent', ['below' => 0], 'Threshold::bytesSent() below: 0 can never pass; use a value above zero'],
            'negative' => ['bytesSent', ['above' => -1], 'Threshold::bytesSent() above: must be 0 or more bytes, got -1'],
        ];
    }

    /**
     * @param array<string, mixed> $words
     */
    #[DataProvider('byteArgumentErrors')]
    public function testByteArgumentErrorsComeFirst(string $method, array $words, string $message): void
    {
        $this->assertThrows($message, static fn () => self::call($method, $words));
    }

    public function testMixedListsAtEveryScope(): void
    {
        $test = VoltTest::create('T')->target('https://example.com')->thresholds([
            'p95 < 500ms',
            Threshold::errorRate(below: '1%')->abortOnFail(),
            Threshold::iterations(above: 10),
            Threshold::p99(below: '2s')->abortOnFail(delay: '30s'),
        ]);
        $scenario = $test->scenario('S')->thresholds([
            Threshold::iterationDuration(below: '10s')->abortOnFail(),
            'rps >= 5',
            Threshold::make('check_rate > 99.5%')->abortOnFail(delay: Duration::seconds(5)),
        ]);
        $scenario->step('Home')->get('/')->thresholds([
            Threshold::ttfbP95(below: Duration::milliseconds(300))->abortOnFail(),
            'failed == 0',
            Threshold::make('rps>=50'),
            Threshold::errorRate(atMost: '5%')->abortOnFail('10s'),
        ]);

        $testLevel = [
            'p95 < 500ms',
            ['expr' => 'error_rate < 1%', 'abort_on_fail' => true],
            'iterations > 10',
            ['expr' => 'p99 < 2s', 'abort_on_fail' => true, 'delay_abort' => '30s'],
        ];
        $scenarioLevel = [
            ['expr' => 'iteration_duration < 10s', 'abort_on_fail' => true],
            'rps >= 5',
            ['expr' => 'check_rate > 99.5%', 'abort_on_fail' => true, 'delay_abort' => '5s'],
        ];
        $stepLevel = [
            ['expr' => 'ttfb_p95 < 300ms', 'abort_on_fail' => true],
            'failed == 0',
            'rps>=50',
            ['expr' => 'error_rate <= 5%', 'abort_on_fail' => true, 'delay_abort' => '10s'],
        ];
        $array = $test->toArray();
        $this->assertIsArray($array['scenarios']);
        $this->assertIsArray($array['scenarios'][0]);
        $this->assertIsArray($array['scenarios'][0]['steps']);
        $this->assertIsArray($array['scenarios'][0]['steps'][0]);

        $this->assertSame($testLevel, $array['thresholds']);
        $this->assertSame($scenarioLevel, $array['scenarios'][0]['thresholds']);
        $this->assertSame($stepLevel, $array['scenarios'][0]['steps'][0]['thresholds']);
        $this->assertSame($scenarioLevel, $scenario->toArray()['thresholds']);

        $this->assertSame(<<<'JSON'
            {
                "schema_version": "2.0",
                "name": "T",
                "virtual_users": 1,
                "target": {
                    "url": "https://example.com",
                    "base_url": "https://example.com"
                },
                "thresholds": [
                    "p95 < 500ms",
                    {
                        "expr": "error_rate < 1%",
                        "abort_on_fail": true
                    },
                    "iterations > 10",
                    {
                        "expr": "p99 < 2s",
                        "abort_on_fail": true,
                        "delay_abort": "30s"
                    }
                ],
                "scenarios": [
                    {
                        "name": "S",
                        "description": "",
                        "steps": [
                            {
                                "name": "Home",
                                "request": {
                                    "method": "GET",
                                    "url": "/"
                                },
                                "thresholds": [
                                    {
                                        "expr": "ttfb_p95 < 300ms",
                                        "abort_on_fail": true
                                    },
                                    "failed == 0",
                                    "rps>=50",
                                    {
                                        "expr": "error_rate <= 5%",
                                        "abort_on_fail": true,
                                        "delay_abort": "10s"
                                    }
                                ]
                            }
                        ],
                        "thresholds": [
                            {
                                "expr": "iteration_duration < 10s",
                                "abort_on_fail": true
                            },
                            "rps >= 5",
                            {
                                "expr": "check_rate > 99.5%",
                                "abort_on_fail": true,
                                "delay_abort": "5s"
                            }
                        ]
                    }
                ]
            }
            JSON, $test->toJson());
    }

    public function testAStepAloneWritesItsMixedList(): void
    {
        $step = self::step()->thresholds(['p95 < 1s', Threshold::errorRate(below: '2%')->abortOnFail(delay: '0s')]);

        $this->assertSame(['p95 < 1s', ['expr' => 'error_rate < 2%', 'abort_on_fail' => true, 'delay_abort' => '0s']], $step->toArray()['thresholds']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function iterationMetrics(): array
    {
        $cases = [];
        foreach (ThresholdContractTest::contractNotOnAStep() as $metric) {
            $cases[$metric] = [$metric, ThresholdContractTest::contractMetrics()[$metric]];
        }

        return $cases;
    }

    public function testThereAre13IterationMetrics(): void
    {
        $this->assertCount(13, self::iterationMetrics());
    }

    #[DataProvider('iterationMetrics')]
    public function testAnIterationRuleOnAStepGivesItsStringsMessage(string $metric, string $kind): void
    {
        [$value, $text] = self::VALUES[$kind];
        $typed = self::factory($metric, ['above' => $value]);
        $string = "{$metric} > {$text}";
        $want = "step 'Products': thresholds[1]: {$metric} is not available on a step; use it on the test or a scenario";

        $this->assertThrows($want, static fn () => self::step()->thresholds(['p95 < 1s', $string]));
        $this->assertThrows($want, static fn () => self::step()->thresholds(['p95 < 1s', $typed]));
        $this->assertThrows($want, static fn () => self::step()->thresholds(['p95 < 1s', $typed->abortOnFail()]));
        // The test and a scenario still take it.
        $this->assertSame([$string, 'failed < 1'], VoltTest::create('T')->thresholds([$typed])->toArray()['thresholds']);
        $this->assertSame([$string], (new ScenarioBuilder('S'))->thresholds([$typed])->toArray()['thresholds']);
    }

    /**
     * @return array<string, array{string, array<string, mixed>, string}>
     */
    public static function badArguments(): array
    {
        return [
            'no word' => ['p95', [], 'Threshold::p95() needs one of below:, atMost:, above:, atLeast: or exactly:'],
            'two words' => ['p95', ['below' => '500ms', 'above' => '1ms'], 'Threshold::p95() takes only one of below:, atMost:, above:, atLeast: or exactly:, got below: and above:'],
            'three words' => ['rps', ['below' => 5, 'atLeast' => 1, 'exactly' => 2], 'Threshold::rps() takes only one of below:, atMost:, above:, atLeast: or exactly:, got below:, atLeast: and exactly:'],
            'duration with a rate unit' => ['p95', ['below' => '1%'], 'Threshold::p95() below: must be a number and a unit (us, ms, s or m) such as "500ms" or "1.5s", got "1%"'],
            'duration with no unit' => ['p95', ['below' => '500'], 'Threshold::p95() below: must be a number and a unit (us, ms, s or m) such as "500ms" or "1.5s", got "500"; did you mean "500ms"?'],
            'duration in ns' => ['ttfb', ['below' => '500ns'], 'Threshold::ttfb() below: must be a number and a unit (us, ms, s or m) such as "500ms" or "1.5s", got "500ns"'],
            'duration with an operator' => ['p99', ['below' => '< 2s'], 'Threshold::p99() below: takes the value without an operator, such as "2s"; the word sets the operator, got "< 2s"'],
            'duration never passes' => ['p95', ['below' => '0ms'], 'Threshold::p95() below: "0ms" can never pass; use a value above zero'],
            'Duration never passes' => ['p95', ['below' => Duration::milliseconds(0)], 'Threshold::p95() below: "0ms" can never pass; use a value above zero'],
            'rate with a duration unit' => ['errorRate', ['below' => '5ms'], 'Threshold::errorRate() below: must be a percentage with "%" such as "1%", got "5ms"'],
            'rate as a plain 1' => ['errorRate', ['below' => '1'], 'Threshold::errorRate() below: must be a percentage with "%" such as "1%", got "1"; did you mean "1%" (or "100%" if 1 is a fraction)?'],
            'rate as a fraction' => ['errorRate', ['below' => '0.05'], 'Threshold::errorRate() below: must be a percentage with "%" such as "1%", got "0.05"; did you mean "0.05%" (or "5%" if 0.05 is a fraction)?'],
            'rate as a plain 5' => ['checkRate', ['above' => '5'], 'Threshold::checkRate() above: must be a percentage with "%" such as "1%", got "5"; did you mean "5%"?'],
            'rate as a plain 0, at most' => ['errorRate', ['atMost' => '0'], 'Threshold::errorRate() atMost: must be a percentage with "%" such as "1%", got "0"; did you mean "0%"?'],
            // "100%" never passes above:, so it is not offered.
            'rate as a plain 1, above' => ['checkRate', ['above' => '1'], 'Threshold::checkRate() above: must be a percentage with "%" such as "1%", got "1"; did you mean "1%"?'],
            'rate as a plain 100, above' => ['checkRate', ['above' => '100'], 'Threshold::checkRate() above: must be a percentage with "%" such as "1%", got "100"'],
            // No hint: "0%" never passes below:, and "150%" is over 100%.
            'rate as a plain 0, below' => ['errorRate', ['below' => '0'], 'Threshold::errorRate() below: must be a percentage with "%" such as "1%", got "0"'],
            'rate as a plain 150' => ['checkRate', ['atLeast' => '150'], 'Threshold::checkRate() atLeast: must be a percentage with "%" such as "1%", got "150"'],
            'rate with a space' => ['errorRate', ['below' => '1 %'], 'Threshold::errorRate() below: must be a percentage with "%" such as "1%", got "1 %"'],
            'rate negative' => ['errorRate', ['above' => '-1%'], 'Threshold::errorRate() above: must be a percentage with "%" such as "1%", got "-1%"'],
            'rate over 100%' => ['errorRate', ['below' => '150%'], 'Threshold::errorRate() below: a rate cannot exceed 100%, got "150%"'],
            'rate just over 100%' => ['checkRate', ['atLeast' => '100.001%'], 'Threshold::checkRate() atLeast: a rate cannot exceed 100%, got "100.001%"'],
            'rate with an operator' => ['errorRate', ['below' => '<1%'], 'Threshold::errorRate() below: takes the value without an operator, such as "1%"; the word sets the operator, got "<1%"'],
            'rate never passes' => ['errorRate', ['below' => '0%'], 'Threshold::errorRate() below: "0%" can never pass; use a value above zero'],
            'rate above 100% never passes' => ['checkRate', ['above' => '100%'], 'Threshold::checkRate() above: "100%" can never pass; use atLeast: or a value below 100%'],
            'rate above 100.0% never passes' => ['errorRate', ['above' => '100.0%'], 'Threshold::errorRate() above: "100.0%" can never pass; use atLeast: or a value below 100%'],
            'rate 0.0% never passes' => ['checkRate', ['below' => '0.0%'], 'Threshold::checkRate() below: "0.0%" can never pass; use a value above zero'],
            'rate not UTF-8' => ['errorRate', ['below' => "\xff"], 'Threshold::errorRate() below: must be valid UTF-8'],
            'count negative' => ['requests', ['above' => -1], 'Threshold::requests() above: must be 0 or more, got -1'],
            'count never passes' => ['requests', ['below' => 0], 'Threshold::requests() below: 0 can never pass; use a value above zero'],
            'rps negative' => ['rps', ['above' => -1], 'Threshold::rps() above: must be 0 or more, got -1'],
            'rps negative float' => ['rps', ['above' => -0.5], 'Threshold::rps() above: must be 0 or more, got -0.5'],
            'rps INF' => ['rps', ['below' => INF], 'Threshold::rps() below: must be a finite number, got INF'],
            'rps -INF' => ['rps', ['above' => -INF], 'Threshold::rps() above: must be a finite number, got INF'],
            'rps NAN' => ['rps', ['atLeast' => NAN], 'Threshold::rps() atLeast: must be a finite number, got NAN'],
            'rps never passes' => ['rps', ['below' => 0], 'Threshold::rps() below: 0 can never pass; use a value above zero'],
            'rps 0.0 never passes' => ['rps', ['below' => 0.0], 'Threshold::rps() below: 0 can never pass; use a value above zero'],
        ];
    }

    /**
     * @param array<string, mixed> $words
     */
    #[DataProvider('badArguments')]
    public function testBadArguments(string $method, array $words, string $message): void
    {
        $this->assertThrows($message, static fn () => self::call($method, $words));
    }

    public function testAnIntRateIsReadAsItsTextInANonStrictFile(): void
    {
        $this->assertThrows(
            'Threshold::errorRate() below: must be a percentage with "%" such as "1%", got "1"; did you mean "1%" (or "100%" if 1 is a fraction)?',
            // @phpstan-ignore argument.type
            static fn () => Threshold::errorRate(below: 1)
        );
    }

    public function testMakeKeepsTheStringAsWritten(): void
    {
        $this->assertSame('rps>=50', Threshold::make('rps>=50')->expression());
        $this->assertSame(' p95 <  1s ', Threshold::make(' p95 <  1s ')->expression());
        $this->assertSame('iterations > 0', Threshold::make('iterations > 0')->expression());
    }

    public function testMakeTakesWhatAStringTakesEvenIfItCanNeverPass(): void
    {
        // Only the typed factories refuse a value that can never pass.
        $this->assertSame('p95 < 0s', Threshold::make('p95 < 0s')->expression());
        $this->assertSame('error_rate < 0%', Threshold::make('error_rate < 0%')->expression());
        $this->assertSame('check_rate > 100%', Threshold::make('check_rate > 100%')->expression());
    }

    public function testMakePassesAnUnknownMetricToTheEngine(): void
    {
        $this->assertSame(['foo_metric < 1', 'failed < 1'], VoltTest::create('T')->thresholds([Threshold::make('foo_metric < 1')])->toArray()['thresholds']);
    }

    /**
     * Each expression, make()'s message, and the message the same string gets in a list.
     *
     * @return array<string, array{string, string, string}>
     */
    public static function badExpressions(): array
    {
        $empty = 'the expression is empty; write <metric> <operator> <value>, e.g. "p95 < 500ms"';

        return [
            // A list refuses a blank string before parsing it.
            'empty' => ['', 'Threshold::make(): invalid threshold "": ' . $empty, "thresholds[0] must be a non-blank string such as 'p95 < 500ms' or a Threshold, got ''"],
            'blank' => ['   ', 'Threshold::make(): invalid threshold "   ": ' . $empty, "thresholds[0] must be a non-blank string such as 'p95 < 500ms' or a Threshold, got '   '"],
            'no unit' => [
                'p95 < 500',
                'Threshold::make(): invalid threshold "p95 < 500": p95 is a duration and needs a unit (us, ms, s or m); did you mean "500ms"?',
                'thresholds[0]: invalid threshold "p95 < 500": p95 is a duration and needs a unit (us, ms, s or m); did you mean "500ms"?',
            ],
            'not equal' => [
                'p95 != 1s',
                'Threshold::make(): invalid threshold "p95 != 1s": "!=" is not supported; use <, <=, >, >= or ==',
                'thresholds[0]: invalid threshold "p95 != 1s": "!=" is not supported; use <, <=, >, >= or ==',
            ],
        ];
    }

    #[DataProvider('badExpressions')]
    public function testMakeRefusesWhatAStringIsRefusedFor(string $expression, string $message, string $inAList): void
    {
        $this->assertThrows($message, static fn () => Threshold::make($expression));
        $this->assertThrows($inAList, static fn () => VoltTest::create('T')->thresholds([$expression]));
    }

    public function testMakeChecksTheTestScopeAndTheStepChecksItsOwn(): void
    {
        $iterations = Threshold::make('iterations > 0');

        $this->assertThrows(
            "step 'Products': thresholds[0]: iterations is not available on a step; use it on the test or a scenario",
            static fn () => self::step()->thresholds([$iterations])
        );
    }

    public function testAbortOnFailWritesTheObjectForm(): void
    {
        $rule = Threshold::p99(below: '2s');

        $this->assertSame('p99 < 2s', $rule->toDefinition());
        $this->assertSame(['expr' => 'p99 < 2s', 'abort_on_fail' => true], $rule->abortOnFail()->toDefinition());
        $this->assertSame(['expr' => 'p99 < 2s', 'abort_on_fail' => true, 'delay_abort' => '30s'], $rule->abortOnFail(delay: '30s')->toDefinition());
        $this->assertSame(['expr' => 'p99 < 2s', 'abort_on_fail' => true, 'delay_abort' => '1m30s'], $rule->abortOnFail(Duration::seconds(90))->toDefinition());
        $this->assertSame(['expr' => 'p99 < 2s', 'abort_on_fail' => true, 'delay_abort' => '0s'], $rule->abortOnFail('0s')->toDefinition());
    }

    public function testGetters(): void
    {
        $rule = Threshold::p99(below: '2s');
        $aborting = $rule->abortOnFail('30s');

        $this->assertSame('p99 < 2s', $rule->expression());
        $this->assertFalse($rule->abortsOnFail());
        $this->assertNull($rule->delayAbort());
        $this->assertSame('p99 < 2s', $aborting->expression());
        $this->assertTrue($aborting->abortsOnFail());
        $this->assertSame('30s', $aborting->delayAbort());
    }

    public function testAbortOnFailReturnsACopy(): void
    {
        $rule = Threshold::p99(below: '2s');
        $aborting = $rule->abortOnFail();
        $delayed = $aborting->abortOnFail('30s');

        $this->assertNotSame($rule, $aborting);
        $this->assertNotSame($aborting, $delayed);
        $this->assertSame('p99 < 2s', $rule->toDefinition());
        $this->assertSame(['expr' => 'p99 < 2s', 'abort_on_fail' => true], $aborting->toDefinition());
        $this->assertSame(['expr' => 'p99 < 2s', 'abort_on_fail' => true, 'delay_abort' => '30s'], $delayed->toDefinition());
    }

    public function testTheLastAbortOnFailCallWins(): void
    {
        $this->assertSame(
            ['expr' => 'p99 < 2s', 'abort_on_fail' => true],
            Threshold::p99(below: '2s')->abortOnFail('30s')->abortOnFail()->toDefinition()
        );
        $this->assertSame(
            ['expr' => 'p99 < 2s', 'abort_on_fail' => true, 'delay_abort' => '5s'],
            Threshold::p99(below: '2s')->abortOnFail('30s')->abortOnFail('5s')->toDefinition()
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badDelays(): array
    {
        return [
            'negative' => ['-1s'],
            'no unit' => ['30'],
            'empty' => [''],
            'words' => ['soon'],
        ];
    }

    #[DataProvider('badDelays')]
    public function testABadDelayIsRefused(string $delay): void
    {
        try {
            Threshold::p99(below: '2s')->abortOnFail($delay);
            $this->fail("{$delay} was accepted");
        } catch (VoltTestException $e) {
            $this->assertSame(VoltTestException::class, $e::class);
            $this->assertSame(
                "Threshold::abortOnFail() delay must be a duration like '0s', '30s' or '5m', got '{$delay}'",
                $e->getMessage()
            );
        }
    }

    public function testTheIssueExampleIsWrittenAsItsStrings(): void
    {
        $test = VoltTest::create('T');
        $test->thresholds([
            Threshold::p95(below: '500ms'),          // or Duration::milliseconds(500)
            Threshold::errorRate(below: '1%'),
            Threshold::droppedIterations(exactly: 0),
            Threshold::p99(below: '2s')->abortOnFail(delay: '30s'),
        ]);

        $json = $test->toJson();
        $start = strpos($json, '    "thresholds": [');
        $this->assertIsInt($start);
        $this->assertSame(<<<'JSON'
                "thresholds": [
                    "p95 < 500ms",
                    "error_rate < 1%",
                    "dropped_iterations == 0",
                    {
                        "expr": "p99 < 2s",
                        "abort_on_fail": true,
                        "delay_abort": "30s"
                    }
                ]
            JSON, substr($json, $start, strpos($json, "\n    ]", $start) + 6 - $start));
        $this->assertSame(
            Threshold::p95(below: '500ms')->toDefinition(),
            Threshold::p95(below: Duration::milliseconds(500))->toDefinition()
        );
    }

    public function testANonThresholdObjectIsRefused(): void
    {
        $this->assertThrows(
            "thresholds[1] must be a non-blank string such as 'p95 < 500ms' or a Threshold, got stdClass",
            static fn () => VoltTest::create('T')->thresholds(['p95 < 1s', new \stdClass()])
        );
    }

    /**
     * Calls a factory with named arguments.
     *
     * @param array<string, mixed> $words
     */
    private static function call(string $method, array $words): Threshold
    {
        $factory = [Threshold::class, $method];
        self::assertTrue(is_callable($factory), "Threshold::{$method}() exists");
        $threshold = $factory(...$words);
        self::assertInstanceOf(Threshold::class, $threshold);

        return $threshold;
    }

    /**
     * @param array<string, mixed> $words
     */
    private static function factory(string $metric, array $words): Threshold
    {
        return self::call(ThresholdContractTest::factory($metric), $words);
    }

    private static function step(): Step
    {
        return (new Step('Products'))->get('https://example.com/products');
    }

    private function assertThrows(string $message, callable $call): void
    {
        try {
            $call();
            $this->fail('nothing was thrown, wanted: ' . $message);
        } catch (ConfigException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }
}
