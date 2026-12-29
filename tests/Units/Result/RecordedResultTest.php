<?php

namespace Tests\Units\Result;

use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Result\Failure;
use VoltTest\Result\Result;
use VoltTest\Result\StepResult;

/**
 * The summary, one step, the checks, thresholds and errors of a result recorded from the real 2.0
 * engine, and the abort of a second one (see files/result/SOURCE.md). The contract samples come
 * from an older engine: their skipped, redirect, HTTP/2, TLS and interrupted numbers are all
 * missing or 0. The literals are copied from the JSON.
 */
class RecordedResultTest extends TestCase
{
    private const FILES = __DIR__ . '/../files/result/';

    public function testSummaryAndScenario(): void
    {
        $result = self::recorded('completed.json');

        $this->assertSame([
            'requests' => 202,
            'successfulRequests' => 161,
            'failedRequests' => 41,
            'rps' => 67.27486866934015,
            'errorRate' => 20.2970297029703,
            'avg' => '33ms',
            'min' => '3ms',
            'max' => '103.246ms',
            'p50' => '32.271ms',
            'p75' => '47.359ms',
            'p90' => '55.903ms',
            'p95' => '59.487ms',
            'p99' => '73.151ms',
            'p999' => '103.295ms',
            'percentiles' => [
                'p50' => '32.271ms', 'p75' => '47.359ms', 'p90' => '55.903ms', 'p95' => '59.487ms', 'p99' => '73.151ms', 'p99.9' => '103.295ms',
            ],
            'timing' => [
                'count' => 187,
                'connecting' => ['avg' => '0.001ms', 'min' => '0s', 'max' => '0.196ms', 'percentiles' => []],
                'tlsHandshaking' => ['avg' => '0.006ms', 'min' => '0s', 'max' => '1.192ms', 'percentiles' => []],
                'sending' => ['avg' => '0.019ms', 'min' => '0.007ms', 'max' => '0.071ms', 'percentiles' => []],
                'waiting' => ['avg' => '32.983ms', 'min' => '3.49ms', 'max' => '102.88ms', 'percentiles' => [
                    'p50' => '32.207ms', 'p75' => '47.231ms', 'p90' => '55.551ms', 'p95' => '59.231ms', 'p99' => '72.575ms', 'p99.9' => '102.911ms',
                ]],
                'receiving' => ['avg' => '0.018ms', 'min' => '0.004ms', 'max' => '0.083ms', 'percentiles' => []],
            ],
            'iterations' => 109,
            'droppedIterations' => 9,
            'interruptedIterations' => 2,
        ], self::plain($result->summary));

        $scenario = $result->scenario('Buyer');
        $this->assertSame(
            ['name' => 'Buyer', 'steps' => ['Open the cart', 'Pay'], 'iterations' => 109, 'droppedIterations' => 9, 'interruptedIterations' => 2],
            array_merge(get_object_vars($scenario), ['steps' => array_map(static fn (StepResult $s): string => $s->name, $scenario->steps)])
        );
    }

    public function testStep(): void
    {
        $result = self::recorded('completed.json');

        $this->assertSame([
            'name' => 'Pay',
            'requests' => 93,
            'successfulRequests' => 67,
            'failedRequests' => 26,
            'rps' => 31.609252086817843,
            'errorRate' => 27.956989247311824,
            'avg' => '30ms',
            'min' => '4ms',
            'max' => '97.025ms',
            'p50' => '28.351ms',
            'p75' => '46.559ms',
            'p90' => '55.455ms',
            'p95' => '59.391ms',
            'p99' => '60.863ms',
            'p999' => '97.087ms',
            'percentiles' => [
                'p50' => '28.351ms', 'p75' => '46.559ms', 'p90' => '55.455ms', 'p95' => '59.391ms', 'p99' => '60.863ms', 'p99.9' => '97.087ms',
            ],
            'timing' => [
                'count' => 78,
                'connecting' => ['avg' => '0s', 'min' => '0s', 'max' => '0s', 'percentiles' => []],
                'tlsHandshaking' => ['avg' => '0s', 'min' => '0s', 'max' => '0s', 'percentiles' => []],
                'sending' => ['avg' => '0.015ms', 'min' => '0.008ms', 'max' => '0.044ms', 'percentiles' => []],
                'waiting' => ['avg' => '30.816ms', 'min' => '4.593ms', 'max' => '96.957ms', 'percentiles' => [
                    'p50' => '28.207ms', 'p75' => '46.463ms', 'p90' => '55.295ms', 'p95' => '59.231ms', 'p99' => '60.735ms', 'p99.9' => '96.959ms',
                ]],
                'receiving' => ['avg' => '0.018ms', 'min' => '0.004ms', 'max' => '0.058ms', 'percentiles' => []],
            ],
            'skipped' => 16,
            'redirects' => 49,
            'http2Requests' => 78,
            'http2Rate' => 83.87096774193549,
        ], self::plain($result->scenario('Buyer')->step('Pay')));

        // One histogram for the summary, then one for each step.
        $this->assertSame(3, preg_match_all('/"hdr_data":"([^"]+)"/', $result->toJson(), $histograms));
        $this->assertSame(
            array_slice($histograms[1], 1),
            array_map(static fn (StepResult $s): ?string => $s->histogram(), $result->scenario('Buyer')->steps)
        );
    }

    public function testVerdictChecksThresholdsAndErrors(): void
    {
        $result = self::recorded('completed.json');

        $this->assertSame(
            ['completed', false, null, [], '2026-12-29T08:24:25.338288+00:00', '2026-12-29T08:24:28.339249+00:00', '3s0.961ms'],
            [
                $result->status, $result->passed(), $result->abortReason, $result->abortThresholds,
                $result->startedAt?->format('Y-m-d\TH:i:s.uP'), $result->endedAt?->format('Y-m-d\TH:i:s.uP'), (string) $result->duration,
            ]
        );
        $this->assertSame([
            ['name' => 'cart opens', 'scenario' => 'Buyer', 'step' => 'Open the cart', 'type' => 'status', 'onFail' => 'fail', 'passes' => 94, 'fails' => 15, 'rate' => 86.23853211009175],
            ['name' => 'has two items', 'scenario' => 'Buyer', 'step' => 'Open the cart', 'type' => 'json', 'onFail' => 'record', 'passes' => 78, 'fails' => 31, 'rate' => 71.55963302752293],
            ['name' => 'paid', 'scenario' => 'Buyer', 'step' => 'Pay', 'type' => 'status', 'onFail' => 'fail', 'passes' => 67, 'fails' => 11, 'rate' => 85.8974358974359],
        ], self::plain($result->checks));
        $this->assertSame([
            ['scope' => 'test', 'scenario' => null, 'step' => null, 'expr' => 'p95 < 2s', 'actual' => 59.487, 'unit' => 'ms', 'status' => 'passed', 'passed' => true],
            ['scope' => 'test', 'scenario' => null, 'step' => null, 'expr' => 'error_rate < 1%', 'actual' => 20.297029702970296, 'unit' => '%', 'status' => 'failed', 'passed' => false],
            ['scope' => 'scenario', 'scenario' => 'Buyer', 'step' => null, 'expr' => 'iterations > 1000', 'actual' => 109.0, 'unit' => '', 'status' => 'failed', 'passed' => false],
            ['scope' => 'step', 'scenario' => 'Buyer', 'step' => 'Pay', 'expr' => 'p95 < 1s', 'actual' => 59.391, 'unit' => 'ms', 'status' => 'passed', 'passed' => true],
        ], self::plain($result->thresholds));

        $errors = [
            '[Open the cart] GET https://localhost:18443/basket: http_500: check failed: cart opens' => 15,
            '[Pay] failed to prepare request: GET https://localhost:18443/basket: expression_error in only_if: invalid operation (mismatched types)' => 15,
            '[Pay] GET https://localhost:18443/basket: http_500: check failed: paid' => 11,
        ];
        $this->assertSame(
            array_map(static fn (string $text, int $count): array => ['type' => $text, 'message' => $text, 'count' => $count], array_keys($errors), $errors),
            self::plain($result->errors)
        );

        // The failed "has two items" is a record check, so it is not here.
        $this->assertSame([
            'error_rate < 1% (actual 20.3%)',
            'Buyer: iterations > 1000 (actual 109)',
            'Buyer/Open the cart: check "cart opens" failed 15 of 109 (86.23% passed)',
            'Buyer/Pay: check "paid" failed 11 of 78 (85.89% passed)',
        ], array_map(static fn (Failure $f): string => $f->describe(), $result->failures()));
    }

    public function testAbortThresholdsHoldTheValuesAtTheAbort(): void
    {
        $result = self::recorded('aborted.json');

        $this->assertSame(['aborted', false, 'threshold'], [$result->status, $result->passed(), $result->abortReason]);
        $this->assertSame([
            ['scope' => 'test', 'scenario' => null, 'step' => null, 'expr' => 'error_rate < 1%', 'actual' => 18.46153846153846, 'unit' => '%', 'status' => 'failed', 'passed' => false],
        ], self::plain($result->abortThresholds));
        // The same threshold over the whole run, requests that ended after the abort included.
        $this->assertCount(4, $result->thresholds);
        $this->assertSame(['error_rate < 1%', 18.181818181818183], [$result->thresholds[0]->expr, $result->thresholds[0]->actual]);
    }

    private static function recorded(string $file): Result
    {
        $result = Result::fromEngineOutput((string) file_get_contents(self::FILES . $file));
        self::assertNotNull($result);

        return $result;
    }

    /**
     * $value with each object as an array of all its public properties and each Duration as text,
     * so a new property fails the test until its value is written here.
     */
    private static function plain(mixed $value): mixed
    {
        if ($value instanceof Duration) {
            return (string) $value;
        }
        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }
}
