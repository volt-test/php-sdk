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

class StepThresholdsTest extends TestCase
{
    // Contract v0.10.0 metrics a step takes, each with a value of the right kind.
    public const ALLOWED = [
        'avg' => 'avg < 300ms',
        'min' => 'min < 300ms',
        'max' => 'max < 300ms',
        'p50' => 'p50 < 300ms',
        'p75' => 'p75 < 300ms',
        'p90' => 'p90 < 300ms',
        'p95' => 'p95 < 300ms',
        'p99' => 'p99 < 300ms',
        'p99.9' => 'p99.9 < 300ms',
        'ttfb' => 'ttfb < 300ms',
        'ttfb_avg' => 'ttfb_avg < 300ms',
        'ttfb_min' => 'ttfb_min < 300ms',
        'ttfb_max' => 'ttfb_max < 300ms',
        'ttfb_p50' => 'ttfb_p50 < 300ms',
        'ttfb_p75' => 'ttfb_p75 < 300ms',
        'ttfb_p90' => 'ttfb_p90 < 300ms',
        'ttfb_p95' => 'ttfb_p95 < 300ms',
        'ttfb_p99' => 'ttfb_p99 < 300ms',
        'ttfb_p99.9' => 'ttfb_p99.9 < 300ms',
        'error_rate' => 'error_rate < 1%',
        'check_rate' => 'check_rate > 99.5%',
        'requests' => 'requests > 10',
        'failed' => 'failed == 0',
        'rps' => 'rps >= 50',
        'bytes_sent' => 'bytes_sent < 1MiB',
        'bytes_received' => 'bytes_received < 2MiB',
    ];

    // Contract v0.10.0 metrics only the test and its scenarios take.
    public const REFUSED = [
        'iteration_duration' => 'iteration_duration < 10s',
        'iteration_duration_avg' => 'iteration_duration_avg < 10s',
        'iteration_duration_min' => 'iteration_duration_min < 10s',
        'iteration_duration_max' => 'iteration_duration_max < 10s',
        'iteration_duration_p50' => 'iteration_duration_p50 < 10s',
        'iteration_duration_p75' => 'iteration_duration_p75 < 10s',
        'iteration_duration_p90' => 'iteration_duration_p90 < 10s',
        'iteration_duration_p95' => 'iteration_duration_p95 < 10s',
        'iteration_duration_p99' => 'iteration_duration_p99 < 10s',
        'iteration_duration_p99.9' => 'iteration_duration_p99.9 < 10s',
        'iterations' => 'iterations > 100',
        'dropped_iterations' => 'dropped_iterations == 0',
        'interrupted_iterations' => 'interrupted_iterations == 0',
    ];

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testTheListsMatchTheContractCounts(): void
    {
        $this->assertCount(26, self::ALLOWED);
        $this->assertCount(13, self::REFUSED);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function allowedMetrics(): array
    {
        return array_map(static fn (string $expr): array => [$expr], self::measured());
    }

    #[DataProvider('allowedMetrics')]
    public function testStepAcceptsMetric(string $expr): void
    {
        $this->assertSame([$expr], $this->step()->thresholds([$expr])->toArray()['thresholds']);
    }

    public function testStepAcceptsEveryAllowedMetricAtOnce(): void
    {
        $all = array_values(self::measured());

        $this->assertSame($all, $this->step()->thresholds($all)->toArray()['thresholds']);
    }

    public function testStepRefusesTheByteMetricsTheEngineDoesNotMeasure(): void
    {
        $this->assertSame(['bytes_sent', 'bytes_received'], array_keys(array_diff_key(self::ALLOWED, self::measured())));
        foreach (['bytes_sent', 'bytes_received'] as $metric) {
            try {
                $this->step()->thresholds(['p95 < 300ms', self::ALLOWED[$metric]]);
                $this->fail("{$metric} was accepted on a step");
            } catch (ConfigException $e) {
                $this->assertSame(
                    "step 'Products': thresholds[1]: {$metric} is not measured by the 2.0 engine yet, so a threshold on it can't pass; remove it",
                    $e->getMessage()
                );
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedMetrics(): array
    {
        $cases = [];
        foreach (self::REFUSED as $metric => $expr) {
            $cases[$metric] = [$expr, $metric];
        }

        return $cases;
    }

    #[DataProvider('refusedMetrics')]
    public function testStepRefusesIterationMetric(string $expr, string $metric): void
    {
        $this->assertRefused(['p95 < 300ms', $expr], 1, $metric);
    }

    /**
     * Each white-space character the contract skips before the metric, and each character that
     * ends the metric name.
     *
     * @return array<string, array{string, string}>
     */
    public static function refusedSpellings(): array
    {
        return [
            'leading spaces' => ['  iterations > 0', 'iterations'],
            'leading tab' => ["\titerations > 0", 'iterations'],
            'leading newline' => ["\niterations > 0", 'iterations'],
            'leading carriage return' => ["\riterations > 0", 'iterations'],
            'leading mixed white space' => [" \t\r\n iterations > 0", 'iterations'],
            'no space before <' => ['iterations<5', 'iterations'],
            'no space before >' => ['iterations>0', 'iterations'],
            'no space before ==' => ['iterations==0', 'iterations'],
            'tab before operator' => ["iterations\t>0", 'iterations'],
            'newline before operator' => ["iterations\n>0", 'iterations'],
            'carriage return before operator' => ["iterations\r>0", 'iterations'],
            'percentile name with no space' => ['iteration_duration_p99.9<1s', 'iteration_duration_p99.9'],
        ];
    }

    #[DataProvider('refusedSpellings')]
    public function testStepRefusesIterationMetricHoweverItIsSpaced(string $expr, string $metric): void
    {
        $this->assertRefused([$expr], 0, $metric);
    }

    /**
     * A malformed iteration threshold gets the syntax error, not the scope error.
     *
     * @return array<string, array{string, string}>
     */
    public static function syntaxBeforeScope(): array
    {
        return [
            'no space before !=' => ['iterations!=0', '"!=" is not supported; use <, <=, >, >= or =='],
            'metric alone' => ['iterations', 'missing operator after iterations; use <, <=, >, >= or =='],
            'count with a unit' => ['iterations > 1ms', 'iterations is a count; write a plain number such as 100, without "ms"'],
            'duration without a unit' => ['iteration_duration < 10', 'iteration_duration is a duration and needs a unit (us, ms, s or m); did you mean "10ms"?'],
        ];
    }

    #[DataProvider('syntaxBeforeScope')]
    public function testSyntaxErrorComesBeforeTheScopeError(string $expr, string $problem): void
    {
        try {
            $this->step()->thresholds([$expr]);
            $this->fail("{$expr} was accepted on a step");
        } catch (ConfigException $e) {
            $this->assertSame(
                sprintf("step 'Products': thresholds[0]: invalid threshold \"%s\": %s", $expr, $problem),
                $e->getMessage()
            );
        }
    }

    /**
     * Names the step check does not refuse: the engine reads them and decides.
     *
     * @return array<string, array{string}>
     */
    public static function passedThrough(): array
    {
        return [
            'unknown metric' => ['foo < 1'],
            'case variant' => ['Iterations > 0'],
            'longer name' => ['iterationsx > 0'],
            'shorter name' => ['iteration > 0'],
            'unknown percentile' => ['iteration_duration_p99.99 < 1s'],
            'prefixed name' => ['xiterations > 0'],
            'other white space before the name' => ["\x0Biterations > 0"],
            'nul before the name' => ["\0iterations > 0"],
            'no operator' => ['iterations_total'],
        ];
    }

    #[DataProvider('passedThrough')]
    public function testStepPassesOtherNamesThrough(string $expr): void
    {
        $this->assertSame([$expr], $this->step()->thresholds([$expr])->toArray()['thresholds']);
    }

    public function testTheTestAndAScenarioStillTakeIterationMetrics(): void
    {
        $all = array_values(self::REFUSED);

        $this->assertSame([...$all, 'failed < 1'], VoltTest::create('T')->thresholds($all)->toArray()['thresholds']);
        $this->assertSame($all, (new ScenarioBuilder('S'))->thresholds($all)->toArray()['thresholds']);
    }

    /**
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function badValues(): array
    {
        return [
            'empty string' => [[''], "thresholds[0] must be a non-blank string such as 'p95 < 500ms' or a Threshold, got ''"],
            'blank' => [['p95 < 1s', ' '], "thresholds[1] must be a non-blank string such as 'p95 < 500ms' or a Threshold, got ' '"],
            'int' => [[5], "thresholds[0] must be a non-blank string such as 'p95 < 500ms' or a Threshold, got 5"],
            'not a list' => [[1 => 'p95 < 1s'], "thresholds must be a list of strings, such as ['p95 < 500ms']"],
        ];
    }

    /**
     * @param array<array-key, mixed> $thresholds
     */
    #[DataProvider('badValues')]
    public function testStepRefusesBadValuesWithTheStepName(array $thresholds, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Products': " . $message);

        $this->step()->thresholds($thresholds);
    }

    public function testRefusalKeepsTheEarlierList(): void
    {
        $step = $this->step()->thresholds(['p95 < 1s']);

        try {
            $step->thresholds(['iterations > 0']);
            $this->fail('iterations was accepted on a step');
        } catch (ConfigException) {
        }
        $this->assertSame(['p95 < 1s'], $step->toArray()['thresholds']);
    }

    public function testThresholdsReturnsTheStep(): void
    {
        $step = $this->step();

        $this->assertSame($step, $step->thresholds(['p95 < 1s']));
    }

    public function testNoThresholdsWritesNoKey(): void
    {
        $this->assertArrayNotHasKey('thresholds', $this->step()->toArray());
    }

    public function testEmptyListClears(): void
    {
        $this->assertArrayNotHasKey('thresholds', $this->step()->thresholds(['p95 < 1s'])->thresholds([])->toArray());
    }

    public function testLaterCallReplaces(): void
    {
        $this->assertSame(['p99 < 2s'], $this->step()->thresholds(['p95 < 1s', 'rps > 5'])->thresholds(['p99 < 2s'])->toArray()['thresholds']);
    }

    public function testThresholdsComeAfterThinkTime(): void
    {
        $array = $this->step()
            ->thresholds(['p95 < 300ms', 'check_rate > 99.5%'])
            ->thinkTime('1s')
            ->checkStatus(200)
            ->toArray();

        $this->assertSame(['name', 'request', 'checks', 'think_time', 'thresholds'], array_keys($array));
        $this->assertSame(['p95 < 300ms', 'check_rate > 99.5%'], $array['thresholds']);
    }

    public function testThresholdsAreWrittenIntoTheDefinition(): void
    {
        $test = VoltTest::create('T')->target('https://example.com');
        $test->scenario('S')->step('Products')->get('/products')->thresholds(['p95 < 300ms']);

        $json = json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($json);
        $this->assertIsArray($json['scenarios']);
        $this->assertIsArray($json['scenarios'][0]);
        $this->assertIsArray($json['scenarios'][0]['steps']);
        $this->assertIsArray($json['scenarios'][0]['steps'][0]);

        $this->assertSame(['p95 < 300ms'], $json['scenarios'][0]['steps'][0]['thresholds']);
    }

    /**
     * ALLOWED less the metrics the 2.0 engine does not measure yet.
     *
     * @return array<string, string>
     */
    private static function measured(): array
    {
        return array_diff_key(self::ALLOWED, array_flip(ThresholdExpression::NOT_MEASURED));
    }

    private function step(): Step
    {
        return (new Step('Products'))->get('https://example.com/products');
    }

    /**
     * @param list<string> $thresholds
     */
    private function assertRefused(array $thresholds, int $index, string $metric): void
    {
        $step = $this->step();

        try {
            $step->thresholds($thresholds);
            $this->fail("{$metric} was accepted on a step");
        } catch (ConfigException $e) {
            $this->assertSame(
                "step 'Products': thresholds[{$index}]: {$metric} is not available on a step; use it on the test or a scenario",
                $e->getMessage()
            );
        }
        $this->assertArrayNotHasKey('thresholds', $step->toArray());
    }
}
