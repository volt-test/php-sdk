<?php

namespace VoltTest\Load;

use VoltTest\Duration;
use VoltTest\Exceptions\VoltTestException;

/**
 * How much load a test sends, and for how long. Make one with `Load::constant()`, `Load::stages()`,
 * `Load::rate()` or `Load::rampingRate()`, and give it to `load()`.
 *
 * An iteration is one pass of a virtual user through the steps of a scenario. A length of time is
 * a string with a unit, such as `'300ms'`, `'30s'`, `'5m'` or `'1h30m'`, or a `Duration`, such as
 * `Duration::minutes(5)`.
 *
 * @phpstan-sealed Constant|Stages|Rate|RampingRate
 */
abstract readonly class Load
{
    /**
     * Keeps a fixed number of virtual users busy. Each one starts its next iteration when the last
     * one ends.
     *
     * Example: Load::constant(virtualUsers: 100, duration: '5m', rampUp: '30s')
     *
     * @param int $virtualUsers How many virtual users run at the same time, 1 or more.
     * @param Duration|string|null $duration How long virtual users start new iterations, greater than zero,
     *                                       such as `'30s'`. The test can take up to `stopGrace` longer.
     *                                       When left out, each virtual user makes one iteration. On a
     *                                       scenario, `load()` throws a `ConfigException` without it.
     * @param Duration|string|null $rampUp Time over which the virtual users start, zero or more, such as
     *                                     `'30s'`. It is part of `duration`, so keep it shorter: a user whose
     *                                     turn comes after the end never starts. When left out, all start at
     *                                     once. On a scenario, `load()` throws a `ConfigException` with it;
     *                                     use `Load::stages()` there.
     * @param Duration|string|null $stopGrace How long virtual users get to finish their current iteration
     *                                        after `duration` ends, zero or more; `'30s'` when left out. What
     *                                        isn't finished by then is cut off. It counts as interrupted, not
     *                                        as a failed request. Without `duration`, nothing is cut off.
     *
     * @throws VoltTestException when `virtualUsers` is below 1, or a time can't be used, such as `'30'`
     *                           without a unit or a `duration` of `'0s'`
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
     * Runs a number of virtual users that changes over time. Set the changes with `rampTo()` and `hold()`.
     *
     * Example: Load::stages(initialVirtualUsers: 10)->rampTo(50, over: '1m')->hold('3m')->rampTo(0, over: '30s')
     *
     * It needs at least one `rampTo()` or `hold()`, or `load()` throws a `VoltTestException`. The load
     * ends after the last one. `rampTo()` and `hold()` don't change the object you call them on: they
     * return a new one, so use the value they return.
     *
     * @param int|null $initialVirtualUsers Virtual users at the start, 0 or more; 1 when left out.
     * @param Duration|string|null $rampDownGrace How long a virtual user gets to finish its current
     *                                            iteration when it has to stop because `rampTo()` lowers the
     *                                            number, zero or more; `'30s'` when left out. When the load
     *                                            ends, `stopGrace` can cut it off sooner. What isn't finished
     *                                            by then is cut off. It counts as interrupted, not as a
     *                                            failed request.
     * @param Duration|string|null $stopGrace How long virtual users get to finish their current iteration
     *                                        after the load ends, zero or more; `'30s'` when left out. The test
     *                                        can take that much longer than its `rampTo()` and `hold()` times
     *                                        together. What isn't finished by then is cut off. It counts as
     *                                        interrupted, not as a failed request.
     *
     * @throws VoltTestException when `initialVirtualUsers` is below 0, or a time can't be used, such as
     *                           `'30'` without a unit
     */
    public static function stages(
        ?int $initialVirtualUsers = null,
        Duration|string|null $rampDownGrace = null,
        Duration|string|null $stopGrace = null,
    ): Stages {
        return new Stages($initialVirtualUsers, $rampDownGrace, $stopGrace);
    }

    /**
     * Starts a fixed number of iterations per second, or per `timeUnit`, also when the app gets slow.
     *
     * Set either `rps`, or `rate` with an optional `timeUnit`, not both. `rps: 50` is the same as
     * `rate: 50, timeUnit: '1s'`. Both count iterations, not requests: an iteration that sends three
     * requests counts once.
     *
     * When no virtual user is free and `maxVirtualUsers` are running, an iteration that should start is
     * dropped. The printed result calls it `not started`. It doesn't make the result Failed. To change
     * that, set a limit on the test: `->thresholds(['dropped_iterations < 1'])`.
     *
     * Example: Load::rate(rps: 50, duration: '5m', preallocatedVirtualUsers: 30, maxVirtualUsers: 100)
     * Example: Load::rate(rate: 30, timeUnit: '1m', duration: '10m', preallocatedVirtualUsers: 5)
     *
     * @param int|float|null $rate Iterations started per `timeUnit`, a whole number of 1 or more. For less
     *                             than one per second, set a longer `timeUnit`: `rate: 30, timeUnit: '1m'`
     *                             starts one every 2 seconds.
     * @param Duration|string|null $duration How long the load starts new iterations, greater than zero, such as
     *                                       `'30s'`. The test can take up to `stopGrace` longer. Required.
     * @param int|null $preallocatedVirtualUsers Virtual users started before the load begins, 1 or more. You
     *                                           need about iterations per second × seconds per iteration, think
     *                                           time included, plus some spare: 50 per second × 0.5 s is
     *                                           25 users, so take 30. Required.
     * @param int|null $maxVirtualUsers The most virtual users that may run, at least
     *                                  `preallocatedVirtualUsers`. When all are busy, more are started, up to
     *                                  this number. When left out, no more are started.
     * @param Duration|string|null $timeUnit The time that `rate` counts over, greater than zero, such as
     *                                       `'1m'`; `'1s'` when left out.
     * @param Duration|string|null $stopGrace How long virtual users get to finish their current iteration
     *                                        after the load ends, zero or more; `'30s'` when left out. What
     *                                        isn't finished by then is cut off. It counts as interrupted, not
     *                                        as a failed request.
     * @param int|float|null $rps Iterations started per second, a whole number of 1 or more. In a limit such
     *                            as `rps > 100`, `rps` means something else: requests per second.
     *
     * @throws VoltTestException when `duration` or `preallocatedVirtualUsers` is left out, when `rate` and
     *                           `rps` are both set or both left out, when `timeUnit` is set with `rps`, or
     *                           when a value can't be used, such as `rps: 1.5`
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
     * Starts a number of iterations per second, or per `timeUnit`, that changes over time. Set the
     * changes with `rampTo()` and `hold()`.
     *
     * It counts iterations, not requests. The number starts at 0, and at least one `rampTo()` must go
     * above 0, or `load()` throws a `VoltTestException`. The load ends after the last `rampTo()` or
     * `hold()`. They don't change the object you call them on: they return a new one, so use the value
     * they return.
     *
     * When no virtual user is free and `maxVirtualUsers` are running, an iteration that should start is
     * dropped. The printed result calls it `not started`. It doesn't make the result Failed. To change
     * that, set a limit on the test: `->thresholds(['dropped_iterations < 1'])`.
     *
     * Example: Load::rampingRate(preallocatedVirtualUsers: 60, maxVirtualUsers: 200)->rampTo(100, over: '2m')->hold('5m')->rampTo(0, over: '1m')
     *
     * @param int $preallocatedVirtualUsers Virtual users started before the load begins, 1 or more. Take the
     *                                      highest number of iterations per second × seconds per iteration,
     *                                      think time included, plus some spare: 100 per second × 0.5 s is
     *                                      50 users, so take 60.
     * @param int|null $maxVirtualUsers The most virtual users that may run, at least
     *                                  `preallocatedVirtualUsers`. When all are busy, more are started, up to
     *                                  this number. When left out, no more are started.
     * @param Duration|string|null $timeUnit The time that the number in `rampTo()` counts over, greater than
     *                                       zero, such as `'1m'`; `'1s'` when left out.
     * @param Duration|string|null $stopGrace How long virtual users get to finish their current iteration
     *                                        after the load ends, zero or more; `'30s'` when left out. The test
     *                                        can take that much longer than its `rampTo()` and `hold()` times
     *                                        together. What isn't finished by then is cut off. It counts as
     *                                        interrupted, not as a failed request.
     *
     * @throws VoltTestException when `preallocatedVirtualUsers` is below 1, `maxVirtualUsers` is below
     *                           `preallocatedVirtualUsers`, or a time can't be used, such as `'30'`
     *                           without a unit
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
