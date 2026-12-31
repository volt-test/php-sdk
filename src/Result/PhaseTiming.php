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
     * @param Duration|null $avg The average time of this phase.
     * @param Duration|null $min The shortest time of this phase.
     * @param Duration|null $max The longest time of this phase.
     * @param array<string, Duration> $percentiles Every percentile the engine wrote, keyed as in
     *                                             the JSON ("p50" ... "p99.9") and in its order.
     *                                             The engine writes them only for waiting.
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
