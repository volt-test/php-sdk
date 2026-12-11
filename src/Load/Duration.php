<?php

namespace VoltTest\Load;

use VoltTest\Exceptions\VoltTestException;

/**
 * Checks duration strings against Go's time.ParseDuration grammar, without a sign.
 *
 * @internal
 */
final class Duration
{
    // "0", or one or more <number><unit> parts such as "1h30m", "1.5h", "300ms".
    // [0-9], not \d: with the u flag \d also matches non-ASCII digits, which Go rejects.
    private const PATTERN = '/\A(?:0|(?:(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:ns|us|µs|μs|ms|s|m|h))+)\z/u';

    /**
     * @throws VoltTestException when the value is not a duration greater than zero
     */
    public static function assertPositive(string $field, string $value): void
    {
        // Units hold no digits, so any non-zero digit means a part above zero.
        if (! self::matches($value) || preg_match('/[1-9]/', $value) !== 1) {
            throw new VoltTestException(sprintf(
                "%s must be a positive duration like '30s' or '5m', got '%s'",
                $field,
                $value
            ));
        }
    }

    /**
     * @throws VoltTestException when the value is not a duration of zero or more
     */
    public static function assertNonNegative(string $field, string $value): void
    {
        if (! self::matches($value)) {
            throw new VoltTestException(sprintf(
                "%s must be a duration like '0s', '30s' or '5m', got '%s'",
                $field,
                $value
            ));
        }
    }

    private static function matches(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }
}
