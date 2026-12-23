<?php

namespace VoltTest\Load;

use VoltTest\Duration;
use VoltTest\DurationArgument;
use VoltTest\Exceptions\VoltTestException;

/**
 * A fixed number of virtual users. Build it with Load::constant().
 */
final readonly class Constant extends Load
{
    private ?string $duration;

    private ?string $rampUp;

    private ?string $stopGrace;

    /**
     * @internal Use Load::constant().
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public function __construct(
        private int $virtualUsers,
        Duration|string|null $duration = null,
        Duration|string|null $rampUp = null,
        Duration|string|null $stopGrace = null,
    ) {
        if ($virtualUsers < 1) {
            throw new VoltTestException(sprintf(
                'Load::constant() virtualUsers must be at least 1, got %d',
                $virtualUsers
            ));
        }
        $this->duration = $duration === null
            ? null
            : DurationArgument::positive('Load::constant() duration', $duration);
        $this->rampUp = $rampUp === null
            ? null
            : DurationArgument::nonNegative('Load::constant() rampUp', $rampUp);
        $this->stopGrace = $stopGrace === null
            ? null
            : DurationArgument::nonNegative('Load::constant() stopGrace', $stopGrace);
    }

    /**
     * @internal
     */
    public function type(): string
    {
        return 'constant';
    }

    /**
     * @internal
     *
     * @return array{virtual_users: int, duration?: string, ramp_up?: string, stop_grace?: string}
     */
    public function toArray(): array
    {
        $data = ['virtual_users' => $this->virtualUsers];
        if ($this->duration !== null) {
            $data['duration'] = $this->duration;
        }
        if ($this->rampUp !== null) {
            $data['ramp_up'] = $this->rampUp;
        }
        if ($this->stopGrace !== null) {
            $data['stop_grace'] = $this->stopGrace;
        }

        return $data;
    }
}
