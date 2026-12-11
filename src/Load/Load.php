<?php

namespace VoltTest\Load;

use VoltTest\Exceptions\VoltTestException;

/**
 * The load model of a test. Build one with Load::constant() or Load::stages().
 *
 * Durations use Go's format without a sign, e.g. '0', '30s', '1h30m', '1.5h', '300ms'.
 * An argument left out is left out of the test definition, so the engine default applies.
 *
 * @phpstan-sealed Constant|Stages
 */
abstract readonly class Load
{
    /**
     * A fixed number of virtual users.
     *
     * Example: Load::constant(virtualUsers: 100, duration: '5m', rampUp: '30s')
     *
     * @param int $virtualUsers Virtual users to run, at least 1.
     * @param string|null $duration How long the test runs, greater than zero. Leave it out to have
     *                              each virtual user run its scenario once.
     * @param string|null $rampUp Time to start all virtual users, zero or more.
     * @param string|null $stopGrace How long each virtual user may finish its current iteration once
     *                               the load ends, zero or more (engine default '30s').
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public static function constant(
        int $virtualUsers,
        ?string $duration = null,
        ?string $rampUp = null,
        ?string $stopGrace = null,
    ): Constant {
        return new Constant($virtualUsers, $duration, $rampUp, $stopGrace);
    }

    /**
     * Virtual users that change over time. Add steps with rampTo() and hold().
     *
     * Example: Load::stages(initialVirtualUsers: 10)->rampTo(50, over: '1m')->hold('3m')->rampTo(0, over: '30s')
     *
     * @param int|null $initialVirtualUsers Virtual users when the load starts, zero or more (engine default 1).
     * @param string|null $rampDownGrace How long a virtual user removed by a stage that lowers the target
     *                                   may finish its current iteration, zero or more (engine default '30s').
     * @param string|null $stopGrace How long each virtual user may finish its current iteration once
     *                               the load ends, zero or more (engine default '30s').
     *
     * @throws VoltTestException when an argument is out of range or not a valid duration
     */
    public static function stages(
        ?int $initialVirtualUsers = null,
        ?string $rampDownGrace = null,
        ?string $stopGrace = null,
    ): Stages {
        return new Stages($initialVirtualUsers, $rampDownGrace, $stopGrace);
    }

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
}
