<?php

namespace VoltTest\Cloud;

/**
 * What to send the engine once PHP got SIGINT or SIGTERM during a cloud call: one SIGTERM, since a
 * signal to PHP alone never reached it (it ignores repeats), then SIGKILL when it doesn't end.
 *
 * @internal
 */
final readonly class StopRule
{
    /**
     * During a submit the engine stops only when the request in flight has ended, which takes up to
     * 75 s for a run start and 120 s for an upload. A kill before that can leave a run going.
     */
    public const DISPATCH_KILL_AFTER = 130.0;

    /** During a wait the engine ends within 35 s of its first signal. */
    public const WAIT_KILL_AFTER = 45.0;

    // Not PHP's constants: they need ext-pcntl.
    public const SIGTERM = 15;

    public const SIGKILL = 9;

    /**
     * @param float $killAfter seconds the engine gets to end by itself, from the later of PHP's
     *                         signal and the SIGTERM
     * @param float $forwardAfter seconds from PHP's signal to the SIGTERM
     */
    public function __construct(public float $killAfter, public float $forwardAfter = 2.0)
    {
    }

    /**
     * The signal to send now, or null. Times are seconds on one clock.
     *
     * @param float $signalAt when PHP got its first stop signal
     * @param float|null $forwardAt when the SIGTERM was sent, or null
     * @param bool $aborting whether the engine said it is stopping
     */
    public function next(float $signalAt, ?float $forwardAt, float $now, bool $aborting): ?int
    {
        if ($forwardAt === null && ! $aborting) {
            return $now >= $signalAt + $this->forwardAfter ? self::SIGTERM : null;
        }

        return $now >= max($signalAt, $forwardAt ?? $signalAt) + $this->killAfter ? self::SIGKILL : null;
    }
}
