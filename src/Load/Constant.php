<?php

namespace VoltTest\Load;

use VoltTest\Exceptions\VoltTestException;

/**
 * A fixed number of virtual users. Build it with Load::constant().
 */
final readonly class Constant extends Load
{
    /**
     * @internal Use Load::constant().
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public function __construct(
        private int $virtualUsers,
        private ?string $duration = null,
        private ?string $rampUp = null,
        private ?string $stopGrace = null,
    ) {
        if ($virtualUsers < 1) {
            throw new VoltTestException(sprintf(
                'Load::constant() virtualUsers must be at least 1, got %d',
                $virtualUsers
            ));
        }
        if ($duration !== null) {
            Duration::assertPositive('Load::constant() duration', $duration);
        }
        if ($rampUp !== null) {
            Duration::assertNonNegative('Load::constant() rampUp', $rampUp);
        }
        if ($stopGrace !== null) {
            Duration::assertNonNegative('Load::constant() stopGrace', $stopGrace);
        }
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
