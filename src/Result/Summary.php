<?php

namespace VoltTest\Result;

use VoltTest\Duration;

/**
 * The whole run's requests and iterations, every scenario and step together. A value the
 * engine left out is 0 or null. With no requests, `avg` and `min` are `0s`, so check `requests` first.
 *
 * Example: printf("%d requests, p95 %s, %.2f%% errors\n", $result->summary->requests, $result->summary->p95, $result->summary->errorRate);
 */
final readonly class Summary
{
    /**
     * @param int $requests Requests sent.
     * @param int $successfulRequests Requests the engine counted as successful.
     * @param int $failedRequests Requests the engine counted as failed.
     * @param float $rps All requests divided by the whole time the test ran. A limit on `rps` counts in
     *                   another way, see `Threshold::rps()`.
     * @param float $errorRate Failed requests in percent (0 to 100).
     * @param Duration|null $avg Mean response time, in whole milliseconds truncated by the engine.
     * @param Duration|null $min Fastest response time, in whole milliseconds truncated by the engine.
     * @param Duration|null $max Slowest response time, exact.
     * @param Duration|null $p50 Median response time; null when the engine left it out.
     * @param Duration|null $p75 75th percentile response time.
     * @param Duration|null $p90 90th percentile response time.
     * @param Duration|null $p95 95th percentile response time.
     * @param Duration|null $p99 99th percentile response time.
     * @param Duration|null $p999 99.9th percentile response time; can be slightly above max.
     * @param array<string, Duration> $percentiles Every response time percentile the engine wrote,
     *                                             keyed as in the JSON ("p50" ... "p99.9") and in
     *                                             its order, from a histogram: a high one can be
     *                                             slightly above max. A cloud run on several load
     *                                             nodes can have only p50, p90, p95 and p99.
     * @param Timing|null $timing Time per request phase; null when the engine left it out.
     * @param int $iterations Scenario iterations that completed.
     * @param int $droppedIterations Iterations that should have started but were dropped, because no
     *                               virtual user was free. Only `Load::rate()` and
     *                               `Load::rampingRate()` drop iterations.
     * @param int $interruptedIterations Iterations cancelled when a stop or ramp-down grace ran
     *                                   out. They are not request errors and not in errorRate.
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
