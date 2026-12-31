<?php

namespace VoltTest\Result;

use VoltTest\Duration;

/**
 * The requests of one step in the whole test. A step that never sent a request has null percentiles and
 * timing. `avg` and `min` are then `0s`, so check `requests` first.
 *
 * Example: $step = $result->scenario('Checkout')->step('Pay'); printf("%s: p99 %s\n", $step->name, $step->p99);
 */
final readonly class StepResult
{
    /**
     * @param string $name The step's name.
     * @param int $requests Requests that got an answer or failed. One that was still waiting when the
     *                      test ended isn't counted.
     * @param int $successfulRequests Requests that didn't fail.
     * @param int $failedRequests Requests that failed.
     * @param float $rps The step's requests per second. A limit on `rps` counts in another way, see
     *                   `Threshold::rps()`.
     * @param float $errorRate Failed requests in percent (0 to 100).
     * @param Duration|null $avg Average request time. Parts of a millisecond can be missing, so `0s` can
     *                           also mean less than 1 ms.
     * @param Duration|null $min Fastest request. Parts of a millisecond can be missing, so `0s` can also
     *                           mean less than 1 ms.
     * @param Duration|null $max Slowest request. A percentile can be slightly higher, because percentiles
     *                           are rounded.
     * @param Duration|null $p50 The request time that 50 of 100 requests don't go over; null when no
     *                           request finished.
     * @param Duration|null $p75 The request time that 75 of 100 requests don't go over; null when no
     *                           request finished.
     * @param Duration|null $p90 The request time that 90 of 100 requests don't go over; null when no
     *                           request finished.
     * @param Duration|null $p95 The request time that 95 of 100 requests don't go over; null when no
     *                           request finished.
     * @param Duration|null $p99 The request time that 99 of 100 requests don't go over; null when no
     *                           request finished.
     * @param Duration|null $p999 The request time that 999 of 1,000 requests don't go over; null when no
     *                            request finished.
     * @param array<string, Duration> $percentiles All percentiles of the request time, by the name in the
     *                                             JSON, "p50" to "p99.9". A cloud run on several load
     *                                             nodes can have only p50, p90, p95 and p99.
     * @param Timing|null $timing Where the time of the requests went; null when no request got an answer.
     * @param int $skipped Times skipIf() or onlyIf() skipped the step. A skipped step sends nothing.
     * @param int $redirects Redirects followed, summed over the step's requests.
     * @param int|null $http2Requests Requests whose final response was HTTP/2; null when it isn't known,
     *                                e.g. for a step with no requests.
     * @param float|null $http2Rate http2Requests in percent of all requests (0 to 100); null when it
     *                              isn't known.
     */
    private function __construct(
        public string $name,
        public int $requests,
        public int $successfulRequests,
        public int $failedRequests,
        public float $rps,
        public float $errorRate,
        public ?Duration $avg,
        public ?Duration $min,
        public ?Duration $max,
        public ?Duration $p50,
        public ?Duration $p75,
        public ?Duration $p90,
        public ?Duration $p95,
        public ?Duration $p99,
        public ?Duration $p999,
        public array $percentiles,
        public ?Timing $timing,
        public int $skipped,
        public int $redirects,
        public ?int $http2Requests,
        public ?float $http2Rate,
        private ?string $histogram,
    ) {
    }

    /**
     * @param array<array-key, mixed> $step A step object of the result document, decoded.
     *
     * @internal
     */
    public static function fromArray(array $step): self
    {
        $percentiles = Fields::responseTimes($step);
        $durations = Fields::percentiles($percentiles);
        $timings = Fields::object($step, 'timings');

        return new self(
            name: Fields::string($step, 'step_name') ?? '',
            requests: Fields::int($step, 'total_requests'),
            successfulRequests: Fields::int($step, 'successful_requests'),
            failedRequests: Fields::int($step, 'failed_requests'),
            rps: Fields::float($step, 'requests_per_second'),
            errorRate: Fields::float($step, 'error_rate'),
            avg: Fields::duration($step, 'avg_latency_ms'),
            min: Fields::duration($step, 'min_latency_ms'),
            max: Fields::duration($percentiles ?? [], 'max'),
            p50: $durations['p50'] ?? null,
            p75: $durations['p75'] ?? null,
            p90: $durations['p90'] ?? null,
            p95: $durations['p95'] ?? null,
            p99: $durations['p99'] ?? null,
            p999: $durations['p99.9'] ?? null,
            percentiles: $durations,
            timing: $timings === null ? null : Timing::fromArray($timings),
            skipped: Fields::int($step, 'skipped'),
            redirects: Fields::int($step, 'redirects'),
            http2Requests: Fields::optionalInt($step, 'http2_requests'),
            http2Rate: Fields::optionalFloat($step, 'http2_rate'),
            histogram: Fields::string($step, 'hdr_data'),
        );
    }

    /**
     * The histogram of the step's request times. Call `base64_decode()` on it once to get the text that
     * HdrHistogram libraries read; it starts with `HISTF`. Null without `VoltTest::histograms()`, and for
     * a step that sent no request.
     *
     * Example: $result = $test->histograms()->run(); echo $result->scenario('Shop')->step('Home')->histogram();
     */
    public function histogram(): ?string
    {
        return $this->histogram;
    }
}
