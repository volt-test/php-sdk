<?php

namespace VoltTest\Result;

use VoltTest\Duration;

/**
 * One phase of the requests' timing, e.g. waiting for the first byte. Values are null when the
 * engine left them out or wrote one that is negative or too long.
 *
 * Example: echo $result->summary->timing?->waiting?->avg;
 */
final readonly class PhaseTiming
{
    /**
     * @param array<string, Duration> $percentiles Keyed "p50", "p75", "p90", "p95", "p99" and
     *                                             "p99.9". The engine writes them only for waiting.
     */
    private function __construct(
        public ?Duration $avg,
        public ?Duration $min,
        public ?Duration $max,
        public array $percentiles,
    ) {
    }

    /**
     * @param array<array-key, mixed> $phase A phase object of the result document, decoded.
     *
     * @internal
     */
    public static function fromArray(array $phase): self
    {
        return new self(
            avg: Fields::duration($phase, 'avg'),
            min: Fields::duration($phase, 'min'),
            max: Fields::duration($phase, 'max'),
            percentiles: Fields::percentiles(Fields::object($phase, 'percentiles')),
        );
    }
}
