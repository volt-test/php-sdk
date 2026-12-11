<?php

namespace VoltTest\Load;

use VoltTest\DurationArgument;
use VoltTest\Exceptions\VoltTestException;

/**
 * One step of a staged load: move to $target virtual users over $duration.
 *
 * @internal Built by Stages::rampTo() and Stages::hold().
 */
final readonly class Stage
{
    /**
     * @throws VoltTestException when the duration is not positive or the target is negative
     */
    public function __construct(
        private string $duration,
        private int $target,
    ) {
        DurationArgument::positive('stage duration', $duration);
        if ($target < 0) {
            throw new VoltTestException(sprintf('stage target must be 0 or more, got %d', $target));
        }
    }

    public function target(): int
    {
        return $this->target;
    }

    /**
     * @return array{duration: string, target: int}
     */
    public function toArray(): array
    {
        return [
            'duration' => $this->duration,
            'target' => $this->target,
        ];
    }
}
