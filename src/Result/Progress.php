<?php

namespace VoltTest\Result;

use VoltTest\Duration;

/**
 * One window of a running test, about a second long, as passed to run()'s onProgress callback.
 * Counts and rates cover only this window.
 *
 * Example: $test->run(function (Progress $p) { printf("%s  users: %d  p95: %s\n", $p->elapsed, $p->activeVirtualUsers, $p->p95); });
 */
final readonly class Progress
{
    /**
     * @param Duration $elapsed Time from the start of the run to the end of this window.
     * @param int $activeVirtualUsers Virtual users running at the end of the window.
     * @param float $rps Requests completed per second in this window.
     * @param float $errorRate Failed requests in this window, in percent (0 to 100).
     * @param Duration|null $p50 Median response time; null when the window has no
     *                            requests, or the engine's value is negative or too long.
     * @param Duration|null $p95 95th percentile response time; null when the window has no
     *                            requests, or the engine's value is negative or too long.
     * @param Duration|null $p99 99th percentile response time; null when the window has no
     *                            requests, or the engine's value is negative or too long.
     * @param int $requests Requests completed in this window.
     * @param int $failedRequests Requests that failed in this window.
     * @param string|null $phase "load", or "grace" once the duration has ended and virtual users
     *                           are finishing their iterations; null when the engine doesn't say.
     *
     * @internal Built by run() from the engine's progress stream.
     */
    public function __construct(
        public Duration $elapsed,
        public int $activeVirtualUsers,
        public float $rps,
        public float $errorRate,
        public ?Duration $p50,
        public ?Duration $p95,
        public ?Duration $p99,
        public int $requests,
        public int $failedRequests,
        public ?string $phase,
    ) {
    }
}
