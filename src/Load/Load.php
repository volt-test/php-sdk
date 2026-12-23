<?php

namespace VoltTest\Load;

use VoltTest\Duration;
use VoltTest\Exceptions\VoltTestException;

/**
 * The load model of a test. Build one with Load::constant(), Load::stages(), Load::rate() or
 * Load::rampingRate().
 *
 * Durations are a Duration, such as Duration::minutes(5), or a Go duration string without a sign,
 * e.g. '0', '30s', '1h30m', '1.5h', '300ms'. Strings are sent unchanged.
 * An argument left out is left out of the test definition, so the engine default applies.
 *
 * @phpstan-sealed Constant|Stages|Rate|RampingRate
 */
abstract readonly class Load
{
    /**
     * A fixed number of virtual users.
     *
     * Example: Load::constant(virtualUsers: 100, duration: Duration::minutes(5), rampUp: '30s')
     *
     * @param int $virtualUsers Virtual users to run, at least 1.
     * @param Duration|string|null $duration How long the test runs, greater than zero: a Duration or a
     *                                       Go duration string such as '30s'. Leave it out to have
     *                                       each virtual user run its scenario once.
     * @param Duration|string|null $rampUp Time to start all virtual users, zero or more: a Duration or
     *                                     a Go duration string such as '30s'.
     * @param Duration|string|null $stopGrace How long each virtual user may finish its current iteration
     *                                        once the load ends, zero or more (engine default '30s'):
     *                                        a Duration or a Go duration string such as '30s'.
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public static function constant(
        int $virtualUsers,
        Duration|string|null $duration = null,
        Duration|string|null $rampUp = null,
        Duration|string|null $stopGrace = null,
    ): Constant {
        return new Constant($virtualUsers, $duration, $rampUp, $stopGrace);
    }

    /**
     * Virtual users that change over time. Add steps with rampTo() and hold().
     *
     * Example: Load::stages(initialVirtualUsers: 10)->rampTo(50, over: '1m')->hold('3m')->rampTo(0, over: '30s')
     *
     * @param int|null $initialVirtualUsers Virtual users when the load starts, zero or more (engine default 1).
     * @param Duration|string|null $rampDownGrace How long a virtual user removed by a stage that lowers
     *                                            the target may finish its current iteration, zero or
     *                                            more (engine default '30s'): a Duration or a Go
     *                                            duration string such as '30s'.
     * @param Duration|string|null $stopGrace How long each virtual user may finish its current iteration
     *                                        once the load ends, zero or more (engine default '30s'):
     *                                        a Duration or a Go duration string such as '30s'.
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public static function stages(
        ?int $initialVirtualUsers = null,
        Duration|string|null $rampDownGrace = null,
        Duration|string|null $stopGrace = null,
    ): Stages {
        return new Stages($initialVirtualUsers, $rampDownGrace, $stopGrace);
    }

    /**
     * Iterations started at a fixed rate, however long each one takes: an arrival-rate load.
     *
     * A rate counts iterations of a scenario started per time unit, not requests: an iteration
     * that sends three requests counts once. A virtual user runs each iteration; when every
     * virtual user is busy, an iteration that is due is dropped and counted in the result.
     *
     * Give either rate (with an optional timeUnit) or rps. rps: N is short for rate: N,
     * timeUnit: '1s'; it is not the rps throughput metric of thresholds.
     *
     * Example: Load::rate(rate: 500, timeUnit: '1s', duration: '5m', preallocatedVirtualUsers: 200, maxVirtualUsers: 1000)
     * Example: Load::rate(rps: 50, duration: '1m', preallocatedVirtualUsers: 10)
     *
     * @param int|float|null $rate Iterations started per timeUnit, a whole number of 1 or more. For less
     *                             than one per second, use a longer timeUnit, such as rate: 30, timeUnit: '1m'.
     * @param Duration|string|null $duration How long the load runs, greater than zero. Required.
     * @param int|null $preallocatedVirtualUsers Virtual users started before the load begins, at least 1. Required.
     * @param int|null $maxVirtualUsers Most virtual users the load may run, at least preallocatedVirtualUsers
     *                                  (engine default: preallocatedVirtualUsers).
     * @param Duration|string|null $timeUnit The period rate counts over, greater than zero (engine default '1s').
     * @param Duration|string|null $stopGrace How long each virtual user may finish its current iteration
     *                                        once the load ends, zero or more (engine default '30s').
     * @param int|float|null $rps Iterations started per second, instead of rate and timeUnit.
     *
     * @throws VoltTestException when a required argument is missing, rate and rps are mixed, or an
     *                           argument is out of range or not a valid duration
     */
    public static function rate(
        int|float|null $rate = null,
        Duration|string|null $duration = null,
        ?int $preallocatedVirtualUsers = null,
        ?int $maxVirtualUsers = null,
        Duration|string|null $timeUnit = null,
        Duration|string|null $stopGrace = null,
        int|float|null $rps = null,
    ): Rate {
        if ($rps !== null) {
            if ($rate !== null || $timeUnit !== null) {
                throw new VoltTestException(
                    'Load::rate() takes rps alone, or rate with an optional timeUnit: rps: N is short for rate: N, timeUnit: \'1s\''
                );
            }
            // 0 reads as "not set" in the definition, so it is refused rather than sent.
            $rate = self::wholeRate('Load::rate() rps', $rps, min: 1);
            $timeUnit = '1s';
        } elseif ($rate === null) {
            throw new VoltTestException('Load::rate() needs rate, the iterations started per timeUnit, or rps, the iterations started per second');
        } else {
            $rate = self::wholeRate('Load::rate() rate', $rate, min: 1);
        }
        if ($duration === null) {
            throw new VoltTestException('Load::rate() needs duration, how long the load runs, such as \'5m\'');
        }
        if ($preallocatedVirtualUsers === null) {
            throw new VoltTestException('Load::rate() needs preallocatedVirtualUsers, the virtual users started before the load begins (at least 1)');
        }

        return new Rate($rate, $duration, $preallocatedVirtualUsers, $maxVirtualUsers, $timeUnit, $stopGrace);
    }

    /**
     * Iterations started at a rate that changes over time. Add steps with rampTo() and hold().
     *
     * The rate starts at 0, so a hold() before any rampTo() holds a rate of 0. A rate counts
     * iterations started per timeUnit, not requests; when every virtual user is busy, an
     * iteration that is due is dropped and counted in the result.
     *
     * Example: Load::rampingRate(preallocatedVirtualUsers: 50, maxVirtualUsers: 400, timeUnit: '1m')->rampTo(600, over: '2m')->hold('5m')->rampTo(0, over: '1m')
     *
     * @param int $preallocatedVirtualUsers Virtual users started before the load begins, at least 1.
     * @param int|null $maxVirtualUsers Most virtual users the load may run, at least preallocatedVirtualUsers
     *                                  (engine default: preallocatedVirtualUsers).
     * @param Duration|string|null $timeUnit The period each rampTo() rate counts over, greater than zero
     *                                       (engine default '1s').
     * @param Duration|string|null $stopGrace How long each virtual user may finish its current iteration
     *                                        once the load ends, zero or more (engine default '30s').
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public static function rampingRate(
        int $preallocatedVirtualUsers,
        ?int $maxVirtualUsers = null,
        Duration|string|null $timeUnit = null,
        Duration|string|null $stopGrace = null,
    ): RampingRate {
        return new RampingRate($preallocatedVirtualUsers, $maxVirtualUsers, $timeUnit, $stopGrace);
    }

    /**
     * The definition's load type: 'constant', 'stages', 'rate' or 'ramping_rate'.
     *
     * @internal
     */
    abstract public function type(): string;

    /**
     * The test definition keys for this load.
     *
     * @internal
     *
     * @return array<string, int|string|list<array{duration: string, target: int}>>
     *
     * @throws VoltTestException when the load can't be sent as is
     */
    abstract public function toArray(): array;

    /**
     * A rate as the definition takes it: a whole number from $min up, below 2^63. Checked on the
     * raw value before any cast; the message never prints a float.
     *
     * @throws VoltTestException when the value is not finite, has a fraction, is below $min or too large
     */
    protected static function wholeRate(string $field, int|float $value, int $min): int
    {
        $atLeast = $min === 0 ? '0 or more' : sprintf('at least %d', $min);
        if (is_float($value)) {
            if (! is_finite($value)) {
                throw new VoltTestException(sprintf('%s must be a finite whole number, got INF or NAN', $field));
            }
            if ($value < 0) {
                throw new VoltTestException(sprintf('%s must be %s, got a negative number', $field, $atLeast));
            }
            // (float) PHP_INT_MAX is 2^63, so a "> PHP_INT_MAX" check would let 2^63 through.
            if ($value >= 9223372036854775808.0) {
                throw new VoltTestException(sprintf('%s must be below 2^63', $field));
            }
            if (floor($value) !== $value) {
                throw new VoltTestException(sprintf(
                    "%s must be a whole number of iterations per time unit, got a fraction; for a lower rate, "
                        . "use a longer timeUnit, such as rate: 30, timeUnit: '1m' for one iteration every 2 seconds",
                    $field
                ));
            }
            $value = (int) $value;
        }
        if ($value < $min) {
            throw new VoltTestException(sprintf('%s must be %s, got %d', $field, $atLeast, $value));
        }

        return $value;
    }

    /**
     * @throws VoltTestException when preallocated is below 1, or max is below 1 or below preallocated
     */
    protected static function checkVirtualUsers(string $factory, int $preallocated, ?int $max): void
    {
        if ($preallocated < 1) {
            throw new VoltTestException(sprintf('%s preallocatedVirtualUsers must be at least 1, got %d', $factory, $preallocated));
        }
        if ($max === null) {
            return;
        }
        if ($max < $preallocated) {
            throw new VoltTestException(sprintf(
                '%s maxVirtualUsers must be at least preallocatedVirtualUsers (%d), got %d; leave it out to use preallocatedVirtualUsers',
                $factory,
                $preallocated,
                $max
            ));
        }
    }
}
