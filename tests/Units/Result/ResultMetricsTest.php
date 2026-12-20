<?php

namespace Tests\Units\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Result\Result;
use VoltTest\Result\ScenarioResult;
use VoltTest\Result\StepResult;
use VoltTest\Result\Summary;

/**
 * The typed summary, scenarios and steps of a result, read from the contract's sample runs and
 * from hand-built documents. Every test runs with warnings turned into exceptions.
 */
class ResultMetricsTest extends TestCase
{
    // samples/ from volt-test/contract v0.10.0, unchanged; see SOURCE.md there.
    private const SAMPLES = __DIR__ . '/../files/contract-v0.10.0/samples';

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

    public function testEverySampleIsRead(): void
    {
        $names = array_map(static fn (string $f): string => basename(dirname($f)), glob(self::SAMPLES . '/*/result.json') ?: []);
        sort($names);

        $this->assertSame(['aborted', 'passed', 'stopped', 'threshold-failed'], $names);
        $this->assertSame(array_keys(self::samples()), ['passed', 'threshold-failed', 'aborted', 'stopped']);
        $this->assertFileExists(self::SAMPLES . '/SOURCE.md');
    }

    public function testThresholdFailedSummary(): void
    {
        $summary = self::sample('threshold-failed')->summary;

        $this->assertSame(236, $summary->requests);
        $this->assertSame(194, $summary->successfulRequests);
        $this->assertSame(42, $summary->failedRequests);
        $this->assertSame(47.044597580811306, $summary->rps);
        $this->assertSame(17.796610169491526, $summary->errorRate);
        $this->assertSame(42_000_000, $summary->avg?->toNanoseconds());
        $this->assertSame(0, $summary->min?->toNanoseconds());
        $this->assertSame(52_672_000, $summary->max?->toNanoseconds());
        $this->assertSame(51_679_000, $summary->p95?->toNanoseconds());
        $this->assertSame('51.679ms', (string) $summary->p95);
        $this->assertSame(
            ['51.327ms', '51.519ms', '51.615ms', '51.679ms', '51.743ms', '52.703ms'],
            [(string) $summary->p50, (string) $summary->p75, (string) $summary->p90, (string) $summary->p95, (string) $summary->p99, (string) $summary->p999]
        );
        $this->assertSame(['p50', 'p75', 'p90', 'p95', 'p99', 'p99.9'], array_keys($summary->percentiles));
        $this->assertSame('52.703ms', (string) $summary->percentiles['p99.9']);
        $this->assertSame(236, $summary->iterations);
        $this->assertSame(0, $summary->droppedIterations);
        $this->assertSame(0, $summary->interruptedIterations);
    }

    public function testThresholdFailedTiming(): void
    {
        $timing = self::sample('threshold-failed')->summary->timing;

        $this->assertNotNull($timing);
        $this->assertSame(236, $timing->count);
        $this->assertSame('42.168ms', (string) $timing->waiting?->avg);
        $this->assertSame('0.062ms', (string) $timing->waiting?->min);
        $this->assertSame('51.634ms', (string) $timing->waiting?->max);
        $waiting = $timing->waiting;
        $this->assertNotNull($waiting);
        $this->assertSame('51.551ms', (string) $waiting->percentiles['p95']);
        $this->assertSame(['p50', 'p75', 'p90', 'p95', 'p99', 'p99.9'], array_keys($waiting->percentiles));
        $this->assertSame(['0.001ms', '0s', '0.116ms'], [(string) $timing->connecting?->avg, (string) $timing->connecting?->min, (string) $timing->connecting?->max]);
        $this->assertSame([], $timing->connecting?->percentiles);
        $this->assertSame('0s', (string) $timing->tlsHandshaking?->max);
        $this->assertSame('0.054ms', (string) $timing->sending?->max);
        $this->assertSame('0.165ms', (string) $timing->receiving?->max);
    }

    public function testThresholdFailedScenariosAndSteps(): void
    {
        $result = self::sample('threshold-failed');

        $this->assertSame(['Browse', 'Checkout'], array_map(static fn (ScenarioResult $s): string => $s->name, $result->scenarios));
        $this->assertSame(194, $result->scenario('Browse')->iterations);
        $this->assertSame(42, $result->scenario('Checkout')->iterations);

        $slow = $result->scenario('Browse')->step('Slow page');
        $this->assertSame(51_743_000, $slow->p99?->toNanoseconds());
        $this->assertSame(51_000_000, $slow->avg?->toNanoseconds());
        $this->assertSame(50_000_000, $slow->min?->toNanoseconds());
        $this->assertSame(0.0, $slow->errorRate);
        $this->assertSame('51.261ms', (string) $slow->timing?->waiting?->avg);

        $broken = $result->scenario('Checkout')->step('Broken page');
        $this->assertSame('0.416ms', (string) $broken->p99);
        $this->assertSame(416_000, $broken->p99?->toNanoseconds());
        $this->assertSame([42, 0, 42], [$broken->requests, $broken->successfulRequests, $broken->failedRequests]);
        $this->assertSame(100.0, $broken->errorRate);
        $this->assertSame(9.028786189441727, $broken->rps);
        $this->assertSame(0, $broken->http2Requests);
        $this->assertSame(0.0, $broken->http2Rate);
        $this->assertNull($broken->histogram());
    }

    public function testPassedSampleKeepsP999AboveMax(): void
    {
        $summary = self::sample('passed')->summary;

        $this->assertSame(54_879_000, $summary->p999?->toNanoseconds());
        $this->assertSame(54_866_000, $summary->max?->toNanoseconds());
        $this->assertSame('54.879ms', (string) $summary->percentiles['p99.9']);
        $step = self::sample('passed')->scenario('Browse')->step('Slow page');
        $this->assertSame(54_879_000, $step->p999?->toNanoseconds());
        $this->assertSame(54_866_000, $step->max?->toNanoseconds());
    }

    /**
     * @param array{0: int, 1: int, 2: int} $iterations Summary iterations, dropped, interrupted.
     * @param array<string, array<string, int>> $stepRequests Requests by scenario, then step.
     */
    #[DataProvider('samples')]
    public function testSampleStatusCountsAndTimes(
        string $name,
        string $status,
        bool $passed,
        ?string $abortReason,
        array $iterations,
        array $stepRequests,
        string $duration,
    ): void {
        $result = self::sample($name);

        $this->assertSame($status, $result->status);
        $this->assertSame($passed, $result->passed());
        $this->assertSame($abortReason, $result->abortReason);
        $this->assertSame($iterations, [$result->summary->iterations, $result->summary->droppedIterations, $result->summary->interruptedIterations]);
        $this->assertSame($duration, (string) $result->duration);

        $read = [];
        foreach ($result->scenarios as $scenario) {
            $this->assertSame([0, 0], [$scenario->droppedIterations, $scenario->interruptedIterations]);
            foreach ($scenario->steps as $step) {
                $read[$scenario->name][$step->name] = $step->requests;
                $this->assertSame([0, 0, 0, 0.0], [$step->skipped, $step->redirects, $step->http2Requests, $step->http2Rate]);
                $this->assertNull($step->histogram());
            }
        }
        $this->assertSame($stepRequests, $read);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool, 3: ?string, 4: array{0: int, 1: int, 2: int}, 5: array<string, array<string, int>>, 6: string}>
     */
    public static function samples(): array
    {
        return [
            'passed' => ['passed', 'completed', true, null, [196, 0, 0], ['Browse' => ['Slow page' => 196]], '5s45.902ms'],
            'threshold-failed' => ['threshold-failed', 'completed', false, null, [236, 0, 0], ['Browse' => ['Slow page' => 194], 'Checkout' => ['Broken page' => 42]], '5s9.347ms'],
            'aborted' => ['aborted', 'aborted', false, 'threshold', [38, 0, 0], ['Browse' => ['Slow page' => 38]], '1s5.008ms'],
            'stopped' => ['stopped', 'stopped', false, null, [116, 0, 0], ['Browse' => ['Slow page' => 116]], '2s989.781ms'],
        ];
    }

    public function testSampleTimes(): void
    {
        $result = self::sample('threshold-failed');

        $this->assertSame('2026-12-16T14:47:20.075682+00:00', $result->startedAt?->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('2026-12-16T14:47:25.085029+00:00', $result->endedAt?->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame(5_009_347_000, $result->duration?->toNanoseconds());
    }

    // --- hand-built documents ---

    public function testStepWithoutRequestsHasNullPercentilesAndTiming(): void
    {
        $step = self::fromDocument(self::document(steps: [[
            'step_name' => 'Never ran',
            'total_requests' => 0,
            'successful_requests' => 0,
            'failed_requests' => 0,
            'avg_latency_ms' => 0,
            'min_latency_ms' => 0,
            'max_latency_ms' => 0,
            'requests_per_second' => 0,
            'error_rate' => 0,
        ]]))->scenario('S')->step('Never ran');

        $this->assertSame(
            [null, null, null, null, null, null, null],
            [$step->p50, $step->p75, $step->p90, $step->p95, $step->p99, $step->p999, $step->max]
        );
        $this->assertSame([], $step->percentiles);
        $this->assertNull($step->timing);
        $this->assertNull($step->http2Requests);
        $this->assertNull($step->http2Rate);
        $this->assertSame('0s', (string) $step->avg);
    }

    public function testSkippedRedirectsHttp2AndHistogram(): void
    {
        $histogram = 'SElTVEZBAAAAJXicJYm7EQAACAA6ThcrB2DkqOBNEYQGPH1PAEcAiGCXx8ARRgAACw==';
        $step = self::fromDocument(self::document(steps: [[
            'step_name' => 'Login',
            'total_requests' => 8,
            'skipped' => 3,
            'redirects' => 2,
            'http2_requests' => 5,
            'http2_rate' => 62.5,
            'hdr_data' => $histogram,
        ]]))->scenario('S')->step('Login');

        $this->assertSame(3, $step->skipped);
        $this->assertSame(2, $step->redirects);
        $this->assertSame(5, $step->http2Requests);
        $this->assertSame(62.5, $step->http2Rate);
        $this->assertSame($histogram, $step->histogram());
    }

    public function testDroppedAndInterruptedIterations(): void
    {
        $result = self::fromDocument(self::document(
            summary: ['iterations' => 20, 'dropped_iterations' => 5, 'interrupted_iterations' => 4],
            scenario: ['iterations' => 20, 'dropped_iterations' => 5, 'interrupted_iterations' => 4],
        ));

        $this->assertSame([20, 5, 4], [$result->summary->iterations, $result->summary->droppedIterations, $result->summary->interruptedIterations]);
        $scenario = $result->scenario('S');
        $this->assertSame([20, 5, 4], [$scenario->iterations, $scenario->droppedIterations, $scenario->interruptedIterations]);
    }

    public function testUnknownKeysAtEveryLevelChangeNothing(): void
    {
        $document = self::sampleDocument('threshold-failed');
        $withUnknown = self::addUnknownKeys($document);
        $this->assertIsArray($withUnknown);
        // Every object: top, summary, percentiles, timings, phases, scenarios, steps and the rest.
        $this->assertSame(41, substr_count((string) json_encode($withUnknown), '"future_null":null'));

        $plain = self::fromDocument($document);
        $extended = self::fromDocument($withUnknown);

        // Everything but the percentile maps is unchanged.
        $plainMaps = [];
        $extendedMaps = [];
        $this->assertSame(
            self::withoutPercentileMaps([$plain->summary, $plain->scenarios], $plainMaps),
            self::withoutPercentileMaps([$extended->summary, $extended->scenarios], $extendedMaps)
        );
        $this->assertEquals($plain->duration, $extended->duration);
        $this->assertEquals($plain->thresholds, $extended->thresholds);
        $this->assertEquals($plain->checks, $extended->checks);
        $this->assertEquals($plain->errors, $extended->errors);

        // Each map read from a "percentiles" object gains the unknown numbers, in JSON order.
        $unknown = ['p99.99' => 7_000_000, 'future_number' => 1_500_000, 'iterations_due' => 9_000_000];
        $this->assertCount(count($plainMaps), $extendedMaps);
        $changed = 0;
        foreach ($plainMaps as $i => $map) {
            if ($extendedMaps[$i] !== $map) {
                $this->assertSame($map + $unknown, $extendedMaps[$i]);
                $changed++;
            }
        }
        // The summary, both steps and the waiting phase of each: iteration_duration is not typed.
        $this->assertSame(6, $changed);
        $this->assertSame(
            ['p50', 'p75', 'p90', 'p95', 'p99', 'p99.9', 'p99.99', 'future_number', 'iterations_due'],
            array_keys($extended->summary->percentiles)
        );
    }

    public function testUnknownKeysInAbortReasonChangeNothing(): void
    {
        $document = self::sampleDocument('aborted');
        $withUnknown = self::addUnknownKeys($document);
        $this->assertIsArray($withUnknown);

        $plain = self::fromDocument($document);
        $extended = self::fromDocument($withUnknown);

        $this->assertCount(1, $extended->abortThresholds);
        $this->assertEquals($plain->abortThresholds, $extended->abortThresholds);
        $this->assertSame($plain->abortReason, $extended->abortReason);
    }

    /**
     * @param array<string, mixed> $percentiles
     * @param list<string> $keys
     */
    #[DataProvider('percentileObjects')]
    public function testPercentileMapKeepsEveryDurationInJsonOrder(array $percentiles, array $keys, ?int $p95): void
    {
        $result = self::fromDocument(self::document(
            summary: ['percentiles' => $percentiles, 'timings' => ['waiting' => ['percentiles' => $percentiles]]],
            steps: [['step_name' => 'P', 'percentiles' => $percentiles]],
        ));
        $step = $result->scenario('S')->step('P');
        $waiting = $result->summary->timing?->waiting;
        $this->assertNotNull($waiting);

        foreach (['summary' => $result->summary->percentiles, 'step' => $step->percentiles, 'waiting' => $waiting->percentiles] as $level => $map) {
            $this->assertSame($keys, array_keys($map), $level);
        }
        $this->assertSame($p95, $result->summary->p95?->toNanoseconds());
        $this->assertSame($p95, $step->p95?->toNanoseconds());
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>, int|null}>
     */
    public static function percentileObjects(): array
    {
        return [
            'p99.99 is kept' => [['p50' => 1, 'p95' => 2, 'p99.99' => 7.5], ['p50', 'p95', 'p99.99'], 2_000_000],
            'in JSON order' => [['p99.99' => 7, 'p50' => 1], ['p99.99', 'p50'], null],
            'max is not a percentile' => [['p50' => 1, 'max' => 9, 'p99' => 3], ['p50', 'p99'], null],
            'a non-number is dropped' => [['p50' => 1, 'p99.99' => '7', 'p42' => true, 'p43' => null, 'p44' => [1], 'p45' => ['a' => 1]], ['p50'], null],
            'a negative or too long value is dropped' => [['p50' => -1, 'p99.99' => 1e300, 'p95' => 2], ['p95'], 2_000_000],
        ];
    }

    public function testAllDigitPercentileKeyIsDropped(): void
    {
        // json_decode() turns the key "95" into the integer 95; the maps are keyed by strings.
        $summary = self::fromJson('{"passed":true,"status":"completed","summary":{"percentiles":{"95":2,"p50":1}}}')->summary;

        $this->assertSame(['p50'], array_keys($summary->percentiles));
        $this->assertNull($summary->p95);
    }

    /**
     * @param list<int|string> $path Keys into the threshold-failed document.
     * @param \Closure(Result): mixed $read
     */
    #[DataProvider('wrongTypes')]
    public function testWrongTypeGivesTheDefault(array $path, mixed $value, \Closure $read, mixed $default): void
    {
        $document = self::sampleDocument('threshold-failed');
        $this->assertNotSame($default, $read(self::fromDocument($document)), 'The sample already holds the default');

        self::set($document, $path, $value);

        $this->assertSame($default, $read(self::fromDocument($document)));
    }

    /**
     * @return iterable<string, array{0: list<int|string>, 1: mixed, 2: \Closure(Result): mixed, 3: mixed}>
     */
    public static function wrongTypes(): iterable
    {
        $scalars = ['string' => 'x', 'numeric string' => '7', 'bool' => true, 'list' => [1, 2], 'object' => ['a' => 1], 'null' => null];
        $containers = ['string' => 'x', 'number' => 7, 'bool' => true, 'list' => [1, 2], 'null' => null];
        $names = ['number' => 7, 'bool' => true, 'list' => [1, 2], 'object' => ['a' => 1], 'null' => null];
        $s = ['summary'];
        $step = ['scenario_stats', 1, 'steps', 0];
        $ns = static fn (?\VoltTest\Duration $d): ?int => $d?->toNanoseconds();

        $fields = [
            'summary.total_requests' => [[...$s, 'total_requests'], fn (Result $r) => $r->summary->requests, 0, $scalars + ['beyond 64 bits' => 1e20]],
            'summary.successful_requests' => [[...$s, 'successful_requests'], fn (Result $r) => $r->summary->successfulRequests, 0, $scalars],
            'summary.failed_requests' => [[...$s, 'failed_requests'], fn (Result $r) => $r->summary->failedRequests, 0, $scalars],
            'summary.requests_per_second' => [[...$s, 'requests_per_second'], fn (Result $r) => $r->summary->rps, 0.0, $scalars],
            'summary.error_rate' => [[...$s, 'error_rate'], fn (Result $r) => $r->summary->errorRate, 0.0, $scalars],
            'summary.avg_latency_ms' => [[...$s, 'avg_latency_ms'], fn (Result $r) => $ns($r->summary->avg), null, $scalars + ['negative' => -1]],
            'summary.min_latency_ms' => [[...$s, 'min_latency_ms'], fn (Result $r) => $ns($r->summary->min), null, $scalars],
            'summary.percentiles.max' => [[...$s, 'percentiles', 'max'], fn (Result $r) => $ns($r->summary->max), null, $scalars + ['too long' => 1e300]],
            'summary.percentiles.p95' => [[...$s, 'percentiles', 'p95'], fn (Result $r) => [$ns($r->summary->p95), isset($r->summary->percentiles['p95'])], [null, false], $scalars],
            'summary.percentiles.p99.9' => [[...$s, 'percentiles', 'p99.9'], fn (Result $r) => $ns($r->summary->p999), null, $scalars],
            'summary.percentiles' => [[...$s, 'percentiles'], fn (Result $r) => [$ns($r->summary->p50), $r->summary->percentiles, $r->summary->max], [null, [], null], $containers],
            'summary.timings' => [[...$s, 'timings'], fn (Result $r) => $r->summary->timing, null, $containers],
            'summary.timings.count' => [[...$s, 'timings', 'count'], fn (Result $r) => $r->summary->timing?->count, 0, $scalars],
            'summary.timings.waiting' => [[...$s, 'timings', 'waiting'], fn (Result $r) => $r->summary->timing?->waiting, null, $containers],
            'summary.timings.waiting.avg' => [[...$s, 'timings', 'waiting', 'avg'], fn (Result $r) => $ns($r->summary->timing?->waiting?->avg), null, $scalars],
            'summary.timings.waiting.percentiles' => [[...$s, 'timings', 'waiting', 'percentiles'], fn (Result $r) => $r->summary->timing?->waiting?->percentiles, [], $containers],
            'summary.timings.tls_handshaking' => [[...$s, 'timings', 'tls_handshaking'], fn (Result $r) => $r->summary->timing?->tlsHandshaking, null, $containers],
            'summary.iterations' => [[...$s, 'iterations'], fn (Result $r) => $r->summary->iterations, 0, $scalars],
            'summary' => [$s, fn (Result $r) => [$r->summary->requests, $ns($r->summary->p95), $r->summary->timing], [0, null, null], $containers],
            'scenario_stats' => [['scenario_stats'], fn (Result $r) => $r->scenarios, [], $containers + ['object' => ['a' => 1], 'object of objects' => ['x' => ['scenario_name' => 'S']]]],
            'scenario_stats[0]' => [['scenario_stats', 0], fn (Result $r) => array_map(fn (ScenarioResult $s) => $s->name, $r->scenarios), ['Checkout'], $containers],
            'scenario_name' => [['scenario_stats', 1, 'scenario_name'], fn (Result $r) => $r->scenarios[1]->name, '', $names],
            'scenario.iterations' => [['scenario_stats', 1, 'iterations'], fn (Result $r) => $r->scenarios[1]->iterations, 0, $scalars],
            'steps' => [['scenario_stats', 1, 'steps'], fn (Result $r) => $r->scenarios[1]->steps, [], $containers + ['object of objects' => ['y' => ['step_name' => 'T']]]],
            'steps[0]' => [$step, fn (Result $r) => $r->scenarios[1]->steps, [], $containers],
            'step_name' => [[...$step, 'step_name'], fn (Result $r) => $r->scenarios[1]->steps[0]->name, '', $names],
            'step.total_requests' => [[...$step, 'total_requests'], fn (Result $r) => $r->scenarios[1]->steps[0]->requests, 0, $scalars],
            'step.error_rate' => [[...$step, 'error_rate'], fn (Result $r) => $r->scenarios[1]->steps[0]->errorRate, 0.0, $scalars],
            'step.percentiles.p99' => [[...$step, 'percentiles', 'p99'], fn (Result $r) => $ns($r->scenarios[1]->steps[0]->p99), null, $scalars],
            'step.timings' => [[...$step, 'timings'], fn (Result $r) => $r->scenarios[1]->steps[0]->timing, null, $containers],
            'step.http2_requests' => [[...$step, 'http2_requests'], fn (Result $r) => $r->scenarios[1]->steps[0]->http2Requests, null, $scalars + ['float' => 1.5]],
            'step.http2_rate' => [[...$step, 'http2_rate'], fn (Result $r) => $r->scenarios[1]->steps[0]->http2Rate, null, $scalars],
            'started_at' => [['started_at'], fn (Result $r) => [$r->startedAt, $r->duration], [null, null], $scalars + ['number' => 1734618559]],
            'ended_at' => [['ended_at'], fn (Result $r) => [$r->endedAt, $r->duration], [null, null], $scalars],
        ];

        foreach ($fields as $field => [$path, $read, $default, $values]) {
            foreach ($values as $kind => $value) {
                yield $field . ' as ' . $kind => [$path, $value, $read, $default];
            }
        }
    }

    /**
     * Fields that are 0 in the sample, so the wrong-type matrix can't show their default: set
     * a real value first, then a wrong one.
     *
     * @param \Closure(StepResult): mixed $read
     */
    #[DataProvider('omittedStepFields')]
    public function testWrongTypeOfAnOmittedStepFieldGivesTheDefault(string $key, mixed $good, \Closure $read, mixed $default): void
    {
        $wrongs = $key === 'hdr_data' ? [3, true, [1], ['a' => 1], null, 2.5] : ['x', '3', true, [1], ['a' => 1], null, 2.5];
        foreach ($wrongs as $wrong) {
            $step = StepResult::fromArray(['step_name' => 'S', $key => $good]);
            $this->assertSame($good, $read($step));
            $step = StepResult::fromArray(['step_name' => 'S', $key => $wrong]);
            $this->assertSame($default, $read($step), json_encode($wrong) ?: '');
        }
    }

    /**
     * @return array<string, array{0: string, 1: mixed, 2: \Closure(StepResult): mixed, 3: mixed}>
     */
    public static function omittedStepFields(): array
    {
        return [
            'skipped' => ['skipped', 3, fn (StepResult $s) => $s->skipped, 0],
            'redirects' => ['redirects', 2, fn (StepResult $s) => $s->redirects, 0],
            'hdr_data' => ['hdr_data', 'SElTVEZB', fn (StepResult $s) => $s->histogram(), null],
        ];
    }

    /**
     * @param \Closure(Result): mixed $read
     */
    #[DataProvider('infiniteNumbers')]
    public function testInfiniteNumberGivesTheDefault(string $json, \Closure $read, mixed $default): void
    {
        // 1e999 is a valid JSON number that json_decode() makes INF.
        $this->assertSame($default, $read(self::fromJson($json)));
    }

    /**
     * @return array<string, array{0: string, 1: \Closure(Result): mixed, 2: mixed}>
     */
    public static function infiniteNumbers(): array
    {
        $step = static fn (string $field): string => '{"passed":true,"status":"completed","scenario_stats":[{"scenario_name":"S","steps":[{"step_name":"T",' . $field . '}]}]}';

        return [
            'summary.requests_per_second 1e999' => ['{"passed":true,"status":"completed","summary":{"requests_per_second":1e999}}', fn (Result $r) => $r->summary->rps, 0.0],
            'summary.requests_per_second -1e999' => ['{"passed":true,"status":"completed","summary":{"requests_per_second":-1e999}}', fn (Result $r) => $r->summary->rps, 0.0],
            'summary.error_rate 1e999' => ['{"passed":true,"status":"completed","summary":{"error_rate":1e999}}', fn (Result $r) => $r->summary->errorRate, 0.0],
            'step.requests_per_second 1e999' => [$step('"requests_per_second":1e999'), fn (Result $r) => $r->scenarios[0]->steps[0]->rps, 0.0],
            'step.http2_rate 1e999' => [$step('"http2_rate":1e999'), fn (Result $r) => $r->scenarios[0]->steps[0]->http2Rate, null],
        ];
    }

    public function testMissingSummaryScenariosAndSteps(): void
    {
        $result = self::fromJson('{"passed":true,"status":"completed"}');

        $this->assertSame(0, $result->summary->requests);
        $this->assertSame(0.0, $result->summary->errorRate);
        $this->assertNull($result->summary->avg);
        $this->assertNull($result->summary->p95);
        $this->assertSame([], $result->summary->percentiles);
        $this->assertNull($result->summary->timing);
        $this->assertSame([], $result->scenarios);
        $this->assertNull($result->startedAt);
        $this->assertNull($result->duration);

        $scenario = self::fromJson('{"passed":true,"status":"completed","scenario_stats":[{"scenario_name":"S"}]}')->scenario('S');
        $this->assertSame([], $scenario->steps);
        $this->assertSame(0, $scenario->iterations);
    }

    public function testDuplicatePassedKeepsTheLastValue(): void
    {
        $result = self::fromJson('{"passed":true,"status":"completed","summary":{"total_requests":1},"passed":false}');

        $this->assertFalse($result->passed());
        $this->assertSame(1, $result->summary->requests);
    }

    public function testCaseVariantsAreNotRead(): void
    {
        $result = self::fromJson('{"passed":true,"status":"completed","Summary":{"total_requests":5},"summary":{"percentiles":{"P95":53,"p50":51}},"Scenario_Stats":[{"scenario_name":"S"}]}');

        $this->assertSame(0, $result->summary->requests);
        $this->assertNull($result->summary->p95);
        // Passed through as written; only the typed p95 is read by name.
        $this->assertSame(['P95', 'p50'], array_keys($result->summary->percentiles));
        $this->assertSame([], $result->scenarios);
    }

    public function testGateRefusesADocumentWithOnlyCaseVariants(): void
    {
        $this->assertNull(Result::fromEngineOutput('{"Passed":true,"STATUS":"completed"}' . "\n"));
    }

    public function testTextBeforeTheJsonIsRefused(): void
    {
        $json = (string) file_get_contents(self::SAMPLES . '/passed/result.json');

        $this->assertNotNull(Result::fromEngineOutput($json));
        $this->assertNull(Result::fromEngineOutput("engine starting\n" . $json));
    }

    public function testBuildersTakeTheDecodedArray(): void
    {
        $document = self::sampleDocument('threshold-failed');
        $summary = $document['summary'];
        $stats = $document['scenario_stats'];
        $this->assertIsArray($summary);
        $this->assertIsArray($stats);
        $this->assertIsArray($stats[0]);

        $this->assertEquals(self::sample('threshold-failed')->summary, Summary::fromArray($summary));
        $this->assertEquals(self::sample('threshold-failed')->scenarios[0], ScenarioResult::fromArray($stats[0]));
    }

    // --- timestamps ---

    #[DataProvider('unreadableTimes')]
    public function testUnreadableTimeIsNull(string $time): void
    {
        $result = self::fromDocument(['passed' => true, 'status' => 'completed', 'started_at' => $time, 'ended_at' => '2026-12-20T08:00:02Z']);

        $this->assertNull($result->startedAt);
        $this->assertNotNull($result->endedAt);
        $this->assertNull($result->duration);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unreadableTimes(): array
    {
        return [
            'now' => ['now'],
            'tomorrow' => ['tomorrow'],
            'garbage' => ['garbage'],
            'empty' => [''],
            'space for T' => ['2026-12-20 08:00:00Z'],
            'no zone' => ['2026-12-20T08:00:00'],
            'month 13 and hour 99' => ['2026-13-45T99:99:99Z'],
            'relative suffix' => ['2026-12-20T08:00:00Z +1 day'],
        ];
    }

    public function testNineDigitFractionParses(): void
    {
        $result = self::times('2026-12-20T08:00:00.123456789Z', '2026-12-20T08:00:01Z');

        $this->assertSame('2026-12-20T08:00:00.123456', $result->startedAt?->format('Y-m-d\TH:i:s.u'));
        $this->assertSame('876.544ms', (string) $result->duration);
    }

    public function testDurationInWholeMicroseconds(): void
    {
        $this->assertSame('1s500ms', (string) self::times('2026-12-20T08:00:00.5Z', '2026-12-20T08:00:02Z')->duration);
        $this->assertSame('1s', (string) self::times('2026-12-20T08:00:00Z', '2026-12-20T10:00:01+02:00')->duration);
        $this->assertSame('0s', (string) self::times('2026-12-20T08:00:00Z', '2026-12-20T08:00:00Z')->duration);
    }

    public function testEndBeforeStartHasNoDuration(): void
    {
        $result = self::times('2026-12-20T08:00:02Z', '2026-12-20T08:00:01.999999Z');

        $this->assertNotNull($result->startedAt);
        $this->assertNotNull($result->endedAt);
        $this->assertNull($result->duration);
        $this->assertNull(self::times('9999-12-31T23:59:59Z', '0001-01-01T00:00:00Z')->duration);
    }

    public function testDurationLongerThanNanosecondsHoldIsNull(): void
    {
        $this->assertSame(
            9_223_372_036_854_775_000,
            self::times('1970-01-01T00:00:00Z', '2262-04-11T23:47:16.854775Z')->duration?->toNanoseconds()
        );
        $this->assertNull(self::times('1970-01-01T00:00:00Z', '2262-04-11T23:47:16.854776Z')->duration);
        $this->assertNull(self::times('0001-01-01T00:00:00Z', '9999-12-31T23:59:59Z')->duration);
    }

    // --- names ---

    public function testUnknownScenarioListsTheKnownOnes(): void
    {
        $result = self::sample('threshold-failed');

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("The result has no scenario named 'Nope'. Its scenarios are: 'Browse', 'Checkout'.");

        $result->scenario('Nope');
    }

    public function testUnknownStepListsTheKnownOnes(): void
    {
        $scenario = self::sample('threshold-failed')->scenario('Browse');

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Scenario 'Browse' has no step named 'slow page'. Its steps are: 'Slow page'.");

        $scenario->step('slow page');
    }

    public function testUnknownScenarioInAResultWithoutScenarios(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("The result has no scenario named 'S'. There are none in the result.");

        self::fromJson('{"passed":true,"status":"completed"}')->scenario('S');
    }

    // --- helpers ---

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

    private static function times(string $started, string $ended): Result
    {
        return self::fromDocument(['passed' => true, 'status' => 'completed', 'started_at' => $started, 'ended_at' => $ended]);
    }

    /**
     * A passing document with one scenario "S".
     *
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $scenario
     * @param list<array<string, mixed>> $steps
     *
     * @return array<string, mixed>
     */
    private static function document(array $summary = [], array $scenario = [], array $steps = []): array
    {
        return [
            'passed' => true,
            'status' => 'completed',
            'summary' => $summary + ['total_requests' => 0],
            'scenario_stats' => [['scenario_name' => 'S', 'steps' => $steps] + $scenario],
        ];
    }

    /**
     * $value with an unknown key of each JSON type added to every object in it.
     */
    private static function addUnknownKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::addUnknownKeys(...), $value);
        if (array_is_list($value)) {
            return $value;
        }

        return $value + [
            'p99.99' => 7,
            'future_number' => 1.5,
            'future_string' => 'x',
            'future_object' => ['avg' => 1],
            'future_list' => [1, 2],
            'future_null' => null,
            'iterations_due' => 9,
        ];
    }

    /**
     * $value as arrays and nanoseconds, with each "percentiles" map moved to $maps in traversal
     * order and replaced by a marker, so the rest can be compared.
     *
     * @param list<array<array-key, int|null>> $maps
     */
    private static function withoutPercentileMaps(mixed $value, array &$maps): mixed
    {
        if ($value instanceof \VoltTest\Duration) {
            return $value->toNanoseconds();
        }
        if (is_object($value)) {
            $value = (array) $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        $plain = [];
        foreach ($value as $key => $item) {
            if ($key === 'percentiles' && is_array($item)) {
                $maps[] = array_map(static fn (mixed $d): ?int => $d instanceof \VoltTest\Duration ? $d->toNanoseconds() : null, $item);
                $plain[$key] = 'map';

                continue;
            }
            $plain[$key] = self::withoutPercentileMaps($item, $maps);
        }

        return $plain;
    }

    /**
     * Sets $document at $path, creating nothing: the path must exist.
     *
     * @param array<array-key, mixed> $document
     * @param list<int|string> $path
     */
    private static function set(array &$document, array $path, mixed $value): void
    {
        $target = &$document;
        foreach ($path as $key) {
            self::assertIsArray($target);
            self::assertArrayHasKey($key, $target);
            $target = &$target[$key];
        }
        $target = $value;
    }
}
