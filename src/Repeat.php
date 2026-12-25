<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * Checks the until and max of Step::repeat() and Steps::repeat().
 *
 * @internal
 */
final class Repeat
{
    // The most runs, as the definition format allows.
    private const MAX = 1000;

    /**
     * The definition's repeat object.
     *
     * @return array{until: string, max: int}
     *
     * @throws ConfigException when $until is not accepted as Expression::check() says, or $max is not
     *                         from 1 to 1000
     */
    public static function check(string $until, int $max): array
    {
        Expression::check('repeat() until', $until);
        if ($max < 1 || $max > self::MAX) {
            throw new ConfigException(sprintf('repeat() max must be from 1 to %d, got %d', self::MAX, $max));
        }

        return ['until' => $until, 'max' => $max];
    }
}
