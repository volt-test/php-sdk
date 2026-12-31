<?php

namespace VoltTest\Result;

use VoltTest\Duration;

/**
 * One phase of the time of the requests, e.g. waiting for the first byte. A value is null when it isn't
 * known.
 *
 * Example: echo $result->summary->timing?->waiting?->avg;
 */
final readonly class PhaseTiming
{
    /**
     * @param Duration|null $avg The average time of this phase.
     * @param Duration|null $min The shortest time of this phase.
     * @param Duration|null $max The longest time of this phase.
     * @param array<string, Duration> $percentiles All percentiles of this phase, by the name in the JSON,
     *                                             "p50" to "p99.9". Only `waiting` has them; the list is
     *                                             empty for the others.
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
