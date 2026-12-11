<?php

namespace VoltTest\Load;

use VoltTest\Exceptions\VoltTestException;

/**
 * Virtual users that change over time. Build it with Load::stages(), then add steps.
 *
 * Each step returns a new object and leaves the one it was called on unchanged.
 */
final readonly class Stages extends Load
{
    /**
     * @internal Use Load::stages().
     *
     * @param list<Stage> $stages
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public function __construct(
        private ?int $initialVirtualUsers = null,
        private ?string $rampDownGrace = null,
        private ?string $stopGrace = null,
        private array $stages = [],
    ) {
        if ($initialVirtualUsers !== null && $initialVirtualUsers < 0) {
            throw new VoltTestException(sprintf(
                'Load::stages() initialVirtualUsers must be 0 or more, got %d',
                $initialVirtualUsers
            ));
        }
        if ($rampDownGrace !== null) {
            Duration::assertNonNegative('Load::stages() rampDownGrace', $rampDownGrace);
        }
        if ($stopGrace !== null) {
            Duration::assertNonNegative('Load::stages() stopGrace', $stopGrace);
        }
    }

    /**
     * Returns a new load that moves to $virtualUsers over the given time.
     *
     * Example: Load::stages()->rampTo(100, over: '2m')
     *
     * @param int $virtualUsers Virtual users at the end of the step, zero or more.
     * @param string $over How long the step takes, greater than zero.
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public function rampTo(int $virtualUsers, string $over): self
    {
        if ($virtualUsers < 0) {
            throw new VoltTestException(sprintf('rampTo() virtualUsers must be 0 or more, got %d', $virtualUsers));
        }
        Duration::assertPositive('rampTo() over', $over);

        return $this->withStage(new Stage($over, $virtualUsers));
    }

    /**
     * Returns a new load that keeps the current virtual users for $duration.
     *
     * Before any rampTo(), the current count is initialVirtualUsers, or 1 when it was not set.
     *
     * Example: Load::stages(initialVirtualUsers: 10)->hold('5m')
     *
     * @param string $duration How long to hold, greater than zero.
     *
     * @throws VoltTestException when the duration is not valid
     */
    public function hold(string $duration): self
    {
        Duration::assertPositive('hold() duration', $duration);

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
