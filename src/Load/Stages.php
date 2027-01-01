<?php

namespace VoltTest\Load;

use VoltTest\Duration;
use VoltTest\DurationArgument;
use VoltTest\Exceptions\VoltTestException;

/**
 * A number of virtual users that changes over time. Make it with `Load::stages()`, then call
 * `rampTo()` and `hold()`. They don't change the object you call them on: they return a new one.
 */
final readonly class Stages extends Load
{
    private ?string $rampDownGrace;

    private ?string $stopGrace;

    /**
     * @internal Use Load::stages().
     *
     * @param list<Stage> $stages
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public function __construct(
        private ?int $initialVirtualUsers = null,
        Duration|string|null $rampDownGrace = null,
        Duration|string|null $stopGrace = null,
        private array $stages = [],
    ) {
        if ($initialVirtualUsers !== null && $initialVirtualUsers < 0) {
            throw new VoltTestException(sprintf(
                'Load::stages() initialVirtualUsers must be 0 or more, got %d',
                $initialVirtualUsers
            ));
        }
        $this->rampDownGrace = $rampDownGrace === null
            ? null
            : DurationArgument::nonNegative('Load::stages() rampDownGrace', $rampDownGrace);
        $this->stopGrace = $stopGrace === null
            ? null
            : DurationArgument::nonNegative('Load::stages() stopGrace', $stopGrace);
    }

    /**
     * Raises or lowers the number of virtual users to `virtualUsers`, evenly over the time `over`.
     * Returns a new object.
     *
     * Example: Load::stages()->rampTo(100, over: '2m')->hold('5m')
     *
     * The load ends after the last `rampTo()` or `hold()`, so add a `hold()` to keep the new number.
     *
     * @param int $virtualUsers Virtual users at the end of `over`, 0 or more.
     * @param Duration|string $over How long the change takes, greater than zero, such as `'30s'`.
     *
     * @throws VoltTestException when `virtualUsers` is below 0, or `over` is zero or not a time such as `'30s'`
     */
    public function rampTo(int $virtualUsers, Duration|string $over): self
    {
        if ($virtualUsers < 0) {
            throw new VoltTestException(sprintf('rampTo() virtualUsers must be 0 or more, got %d', $virtualUsers));
        }
        $over = DurationArgument::positive('rampTo() over', $over);

        return $this->withStage(new Stage($over, $virtualUsers));
    }

    /**
     * Keeps the number of virtual users as it is for `duration`. Returns a new object.
     *
     * Example: Load::stages(initialVirtualUsers: 10)->hold('3m')->rampTo(50, over: '1m')->hold('3m')
     *
     * Before the first `rampTo()`, that number is `initialVirtualUsers`, or 1 when it was left out.
     *
     * @param Duration|string $duration How long to keep it, greater than zero, such as `'30s'`.
     *
     * @throws VoltTestException when `duration` is zero or not a time such as `'30s'`
     */
    public function hold(Duration|string $duration): self
    {
        $duration = DurationArgument::positive('hold() duration', $duration);

        // 0 is a real count, so only a missing value falls back to the engine default of 1.
        $target = $this->stages === []
            ? $this->initialVirtualUsers ?? 1
            : $this->stages[array_key_last($this->stages)]->target();

        return $this->withStage(new Stage($duration, $target));
    }

    /**
     * Whether at least one rampTo() or hold() step was added.
     *
     * @internal
     */
    public function hasSteps(): bool
    {
        return $this->stages !== [];
    }

    /**
     * @internal
     */
    public function type(): string
    {
        return 'stages';
    }

    /**
     * @internal
     *
     * @return array{stages: list<array{duration: string, target: int}>, initial_virtual_users?: int, ramp_down_grace?: string, stop_grace?: string}
     *
     * @throws VoltTestException when no step was added
     */
    public function toArray(): array
    {
        if (! $this->hasSteps()) {
            throw new VoltTestException(
                'Load::stages() needs at least one rampTo() or hold() step. '
                . 'rampTo() and hold() return a new object, so use the value they return.'
            );
        }

        $data = ['stages' => array_map(static fn (Stage $stage): array => $stage->toArray(), $this->stages)];
        if ($this->initialVirtualUsers !== null) {
            $data['initial_virtual_users'] = $this->initialVirtualUsers;
        }
        if ($this->rampDownGrace !== null) {
            $data['ramp_down_grace'] = $this->rampDownGrace;
        }
        if ($this->stopGrace !== null) {
            $data['stop_grace'] = $this->stopGrace;
        }

        return $data;
    }

    /**
     * @throws VoltTestException
     */
    private function withStage(Stage $stage): self
    {
        return new self($this->initialVirtualUsers, $this->rampDownGrace, $this->stopGrace, [...$this->stages, $stage]);
    }
}
