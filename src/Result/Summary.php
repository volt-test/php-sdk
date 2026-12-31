<?php

namespace VoltTest\Result;

use VoltTest\Duration;

/**
 * The requests and iterations of the whole test, every scenario and step together. With no requests,
 * `avg` and `min` are `0s`, so check `requests` first.
 *
 * Example: printf("%d requests, p95 %s, %.2f%% errors\n", $result->summary->requests, $result->summary->p95, $result->summary->errorRate);
 */
final readonly class Summary
{
    /**
     * @param int $requests Requests that got an answer or failed. One that was still waiting when the
     *                      test ended isn't counted.
     * @param int $successfulRequests Requests that didn't fail.
     * @param int $failedRequests Requests that failed.
     * @param float $rps All requests divided by the whole time the test ran. A limit on `rps` counts in
     *                   another way, see `Threshold::rps()`.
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
     * @param int $iterations Finished iterations of all scenarios, runOnce() and teardown() included.
     * @param int $droppedIterations Iterations that should have started but were dropped, because no
     *                               virtual user was free. Only `Load::rate()` and
     *                               `Load::rampingRate()` drop iterations.
     * @param int $interruptedIterations Iterations that were cut off, because the time of `stopGrace` or
     *                                   `rampDownGrace` was over. They don't count as failed requests.
     */
    private function __construct(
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
        public int $iterations,
        public int $droppedIterations,
        public int $interruptedIterations,
    ) {
    }

    /**
     * @param array<array-key, mixed> $summary The "summary" object of the result document, decoded.
     *
     * @internal
     */
    public static function fromArray(array $summary): self
    {
        $percentiles = Fields::responseTimes($summary);
        $durations = Fields::percentiles($percentiles);
        $timings = Fields::object($summary, 'timings');

        return new self(
            requests: Fields::int($summary, 'total_requests'),
            successfulRequests: Fields::int($summary, 'successful_requests'),
            failedRequests: Fields::int($summary, 'failed_requests'),
            rps: Fields::float($summary, 'requests_per_second'),
            errorRate: Fields::float($summary, 'error_rate'),
            avg: Fields::duration($summary, 'avg_latency_ms'),
            min: Fields::duration($summary, 'min_latency_ms'),
            max: Fields::duration($percentiles ?? [], 'max'),
            p50: $durations['p50'] ?? null,
            p75: $durations['p75'] ?? null,
            p90: $durations['p90'] ?? null,
            p95: $durations['p95'] ?? null,
            p99: $durations['p99'] ?? null,
            p999: $durations['p99.9'] ?? null,
            percentiles: $durations,
            timing: $timings === null ? null : Timing::fromArray($timings),
            iterations: Fields::int($summary, 'iterations'),
            droppedIterations: Fields::int($summary, 'dropped_iterations'),
            interruptedIterations: Fields::int($summary, 'interrupted_iterations'),
        );
    }
}
