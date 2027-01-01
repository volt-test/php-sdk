<?php

namespace VoltTest\Load;

use VoltTest\Duration;
use VoltTest\DurationArgument;
use VoltTest\Exceptions\VoltTestException;

/**
 * A number of iterations started per second that changes over time. Make it with
 * `Load::rampingRate()`, then call `rampTo()` and `hold()`. They don't change the object you call
 * them on: they return a new one.
 */
final readonly class RampingRate extends Load
{
    private ?string $timeUnit;

    private ?string $stopGrace;

    /**
     * @internal Use Load::rampingRate().
     *
     * @param list<Stage> $stages
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public function __construct(
        private int $preallocatedVirtualUsers,
        private ?int $maxVirtualUsers = null,
        Duration|string|null $timeUnit = null,
        Duration|string|null $stopGrace = null,
        private array $stages = [],
    ) {
        self::checkVirtualUsers('Load::rampingRate()', $preallocatedVirtualUsers, $maxVirtualUsers);
        $this->timeUnit = $timeUnit === null
            ? null
            : DurationArgument::positive('Load::rampingRate() timeUnit', $timeUnit);
        $this->stopGrace = $stopGrace === null
            ? null
            : DurationArgument::nonNegative('Load::rampingRate() stopGrace', $stopGrace);
    }

    /**
     * Raises or lowers the number of iterations started per second, or per `timeUnit`, to `rate`,
     * evenly over the time `over`. Returns a new object.
     *
     * Example: Load::rampingRate(preallocatedVirtualUsers: 60)->rampTo(100, over: '2m')->hold('5m')
     *
     * The load ends after the last `rampTo()` or `hold()`, so add a `hold()` to keep the new number.
     *
     * @param int|float $rate Iterations started per second, or per `timeUnit`, at the end of `over`, a
     *                        whole number of 0 or more.
     * @param Duration|string $over How long the change takes, greater than zero, such as `'30s'`.
     *
     * @throws VoltTestException when `rate` is below 0 or not a whole number, or `over` is zero or not
     *                           a time such as `'30s'`
     */
    public function rampTo(int|float $rate, Duration|string $over): self
    {
        $rate = self::wholeRate('rampTo() rate', $rate, min: 0);
        $over = DurationArgument::positive('rampTo() over', $over);

        return $this->withStage(new Stage($over, $rate));
    }

    /**
     * Keeps the number of iterations started per second, or per `timeUnit`, as it is for `duration`.
     * Returns a new object.
     *
     * Example: Load::rampingRate(preallocatedVirtualUsers: 60)->rampTo(50, over: '1m')->hold('3m')->rampTo(100, over: '1m')->hold('3m')
     *
     * The number starts at 0, so call it after a `rampTo()`.
     *
     * @param Duration|string $duration How long to keep it, greater than zero, such as `'30s'`.
     *
     * @throws VoltTestException when `duration` is zero or not a time such as `'30s'`
     */
    public function hold(Duration|string $duration): self
    {
        $duration = DurationArgument::positive('hold() duration', $duration);
        $rate = $this->stages === [] ? 0 : $this->stages[array_key_last($this->stages)]->target();

        return $this->withStage(new Stage($duration, $rate));
    }

    /**
     * @internal
     */
    public function type(): string
    {
        return 'ramping_rate';
    }

    /**
     * @internal
     *
     * @throws VoltTestException when there is no step, or every step's rate is 0
     */
    public function check(): void
    {
        if ($this->stages === []) {
            throw new VoltTestException(
                'Load::rampingRate() needs at least one rampTo() or hold() step. '
                . 'rampTo() and hold() return a new object, so use the value they return.'
            );
        }
        foreach ($this->stages as $stage) {
            if ($stage->target() > 0) {
                return;
            }
        }

        throw new VoltTestException('Load::rampingRate() never goes above a rate of 0, so the run would do nothing; rampTo() a rate above 0');
    }

    /**
     * In the definition's key order, without type.
     *
     * @internal
     *
     * @return array{time_unit?: string, stages: list<array{duration: string, target: int}>, preallocated_virtual_users: int, max_virtual_users?: int, stop_grace?: string}
     *
     * @throws VoltTestException when there is no step, or every step's rate is 0
     */
    public function toArray(): array
    {
        $this->check();

        $data = [];
        if ($this->timeUnit !== null) {
            $data['time_unit'] = $this->timeUnit;
        }
        $data['stages'] = array_map(static fn (Stage $stage): array => $stage->toArray(), $this->stages);
        $data['preallocated_virtual_users'] = $this->preallocatedVirtualUsers;
        if ($this->maxVirtualUsers !== null) {
            $data['max_virtual_users'] = $this->maxVirtualUsers;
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
        return new self($this->preallocatedVirtualUsers, $this->maxVirtualUsers, $this->timeUnit, $this->stopGrace, [...$this->stages, $stage]);
    }
}
