<?php

namespace VoltTest;

use VoltTest\Exceptions\VoltTestException;

/**
 * Turns a duration argument into the string sent to the engine, checked against Go's
 * time.ParseDuration grammar without a sign. Strings are returned unchanged.
 *
 * @internal
 */
final class DurationArgument
{
    // "0", or one or more <number><unit> parts such as "1h30m", "1.5h", "300ms".
    // [0-9], not \d: with the u flag \d also matches non-ASCII digits, which Go rejects.
    private const PATTERN = '/\A(?:0|(?:(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)(?:ns|us|µs|μs|ms|s|m|h))+)\z/u';

    /**
     * @throws VoltTestException when the value is not a duration greater than zero
     */
    public static function positive(string $field, Duration|string $value): string
    {
        $value = $value instanceof Duration ? (string) $value : $value;
        // Units hold no digits, so any non-zero digit means a part above zero.
        if (! self::matches($value) || preg_match('/[1-9]/', $value) !== 1) {
            throw new VoltTestException(sprintf(
                "%s must be a positive duration like '30s' or '5m', got '%s'",
                $field,
                $value
            ));
        }

        return $value;
    }

    /**
     * @throws VoltTestException when the value is not a duration of zero or more
     */
    public static function nonNegative(string $field, Duration|string $value): string
    {
        $value = $value instanceof Duration ? (string) $value : $value;
        if (! self::matches($value)) {
            throw new VoltTestException(sprintf(
                "%s must be a duration like '0s', '30s' or '5m', got '%s'",
                $field,
                $value
            ));
        }

        return $value;
    }

    private static function matches(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }
}
