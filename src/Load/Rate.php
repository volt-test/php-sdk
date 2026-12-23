<?php

namespace VoltTest\Load;

use VoltTest\Duration;
use VoltTest\DurationArgument;
use VoltTest\Exceptions\VoltTestException;

/**
 * Iterations started at a fixed rate. Build it with Load::rate().
 */
final readonly class Rate extends Load
{
    private string $duration;

    private ?string $timeUnit;

    private ?string $stopGrace;

    /**
     * @internal Use Load::rate().
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public function __construct(
        private int $rate,
        Duration|string $duration,
        private int $preallocatedVirtualUsers,
        private ?int $maxVirtualUsers = null,
        Duration|string|null $timeUnit = null,
        Duration|string|null $stopGrace = null,
    ) {
        // 0 reads as "not set" in the definition, so it is refused rather than sent.
        if ($rate < 1) {
            throw new VoltTestException(sprintf('Load::rate() rate must be at least 1, got %d', $rate));
        }
        self::checkVirtualUsers('Load::rate()', $preallocatedVirtualUsers, $maxVirtualUsers);
        $this->duration = DurationArgument::positive('Load::rate() duration', $duration);
        $this->timeUnit = $timeUnit === null ? null : DurationArgument::positive('Load::rate() timeUnit', $timeUnit);
        $this->stopGrace = $stopGrace === null
            ? null
            : DurationArgument::nonNegative('Load::rate() stopGrace', $stopGrace);
    }

    /**
     * @internal
     */
    public function type(): string
    {
        return 'rate';
    }

    /**
     * In the definition's key order, without type.
     *
     * @internal
     *
     * @return array{rate: int, time_unit?: string, duration: string, preallocated_virtual_users: int, max_virtual_users?: int, stop_grace?: string}
     */
    public function toArray(): array
    {
        $data = ['rate' => $this->rate];
        if ($this->timeUnit !== null) {
            $data['time_unit'] = $this->timeUnit;
        }
        $data['duration'] = $this->duration;
        $data['preallocated_virtual_users'] = $this->preallocatedVirtualUsers;
        if ($this->maxVirtualUsers !== null) {
            $data['max_virtual_users'] = $this->maxVirtualUsers;
        }
        if ($this->stopGrace !== null) {
            $data['stop_grace'] = $this->stopGrace;
        }

        return $data;
    }
}
