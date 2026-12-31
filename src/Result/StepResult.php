<?php

namespace VoltTest\Result;

use VoltTest\Duration;

/**
 * One step's requests over the run. A value the engine left out is 0 or null; a step that never
 * sent a request has null percentiles and timing. `avg` and `min` are then `0s`, so check `requests`
 * first.
 *
 * Example: $step = $result->scenario('Checkout')->step('Pay'); printf("%s: p99 %s\n", $step->name, $step->p99);
 */
final readonly class StepResult
{
    /**
     * @param string $name The step's name.
     * @param int $requests Requests sent.
     * @param int $successfulRequests Requests the engine counted as successful.
     * @param int $failedRequests Requests the engine counted as failed.
     * @param float $rps The step's requests per second. A limit on `rps` counts in another way, see
     *                   `Threshold::rps()`.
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
     * @param int $skipped Times skipIf() or onlyIf() skipped the step. A skipped step sends nothing.
     * @param int $redirects Redirects followed, summed over the step's requests.
     * @param int|null $http2Requests Requests whose final response was HTTP/2; null when the
     *                                engine left it out, e.g. for a step with no requests.
     * @param float|null $http2Rate http2Requests in percent of all requests (0 to 100); null when
     *                              the engine left it out.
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
     * The step's response time histogram as the engine wrote it: base64 HdrHistogram data, not
     * decoded. Null without `VoltTest::histograms()`, and for a step that sent no request.
     *
     * Example: $result = $test->histograms()->run(); echo $result->scenario('Shop')->step('Home')->histogram();
     */
    public function histogram(): ?string
    {
        return $this->histogram;
    }
}
