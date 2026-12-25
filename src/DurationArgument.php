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

    // One <number><unit> part of a string PATTERN accepts.
    private const PART = '/([0-9]*)(?:\.([0-9]*))?(ns|us|µs|μs|ms|s|m|h)/u';

    private const UNITS = [
        'ns' => 1,
        'us' => 1_000,
        'µs' => 1_000,
        'μs' => 1_000,
        'ms' => 1_000_000,
        's' => 1_000_000_000,
        'm' => 60_000_000_000,
        'h' => 3_600_000_000_000,
    ];

    // math.MaxInt64 nanoseconds.
    private const GO_MAX = '2562047h47m16.854775807s';

    /**
     * @throws VoltTestException when the value is not a duration greater than zero
     */
    public static function positive(string $field, Duration|string $value): string
    {
        $value = $value instanceof Duration ? (string) $value : $value;
        if (! self::matches($value)) {
            throw new VoltTestException(sprintf(
                "%s must be a positive duration like '30s' or '5m', got '%s'",
                $field,
                $value
            ));
        }
        $nanoseconds = self::nanoseconds($value);
        if ($nanoseconds === null) {
            throw new VoltTestException(sprintf(
                "%s is longer than the engine accepts (at most %s), got '%s'",
                $field,
                self::GO_MAX,
                $value
            ));
        }
        if ($nanoseconds === 0) {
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
        if (self::nanoseconds($value) === null) {
            throw new VoltTestException(sprintf(
                "%s is longer than the engine accepts (at most %s), got '%s'",
                $field,
                self::GO_MAX,
                $value
            ));
        }

        return $value;
    }

    /**
     * Checks a think time: a duration such as '500ms', or a range 'MIN-MAX' such as '1s-3s' with
     * the shorter one first. Each part must be at most Go's longest duration. With $max, $value and
     * $max are one duration each and the result is the range '$value-$max'.
     *
     * @throws VoltTestException when the value is not such a duration or range
     */
    public static function thinkTime(string $field, Duration|string $value, Duration|string|null $max = null): string
    {
        $value = $value instanceof Duration ? (string) $value : $value;
        if ($max !== null) {
            $max = $max instanceof Duration ? (string) $max : $max;
            // PATTERN has no '-', so the joined string has exactly two halves.
            foreach ([$value, $max] as $argument) {
                if (! self::matches($argument)) {
                    throw new VoltTestException(sprintf(
                        "%s must be one duration per argument when a maximum is given, such as '1s' and '3s', got '%s'",
                        $field,
                        $argument
                    ));
                }
            }
            $value .= '-' . $max;
        }
        self::thinkTimeBounds($field, $value);

        return $value;
    }

    private static function matches(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    /**
     * @return array{int, int} the shortest and longest pause in nanoseconds
     *
     * @throws VoltTestException when the value is not a think time
     */
    private static function thinkTimeBounds(string $field, string $value): array
    {
        if (! str_contains($value, '-')) {
            $nanoseconds = self::thinkTimeBound($field, $value, $value);

            return [$nanoseconds, $nanoseconds];
        }

        $halves = explode('-', $value);
        if (count($halves) !== 2 || $halves[0] === '' || $halves[1] === '') {
            throw self::thinkTimeSyntax($field, $value);
        }
        $lo = self::thinkTimeBound($field, $halves[0], $value);
        $hi = self::thinkTimeBound($field, $halves[1], $value);
        if ($lo > $hi) {
            throw new VoltTestException(sprintf(
                "%s must give the shorter duration first, such as '1s-3s', got '%s'",
                $field,
                $value
            ));
        }

        return [$lo, $hi];
    }

    /**
     * @throws VoltTestException when the part is not a duration up to Go's longest
     */
    private static function thinkTimeBound(string $field, string $part, string $value): int
    {
        if (! self::matches($part)) {
            throw self::thinkTimeSyntax($field, $value);
        }
        $nanoseconds = self::nanoseconds($part);
        if ($nanoseconds === null) {
            throw new VoltTestException(sprintf(
                "%s is longer than the engine accepts (at most %s), got '%s'",
                $field,
                self::GO_MAX,
                $value
            ));
        }

        return $nanoseconds;
    }

    private static function thinkTimeSyntax(string $field, string $value): VoltTestException
    {
        return new VoltTestException(sprintf(
            "%s must be a duration such as '500ms' or a range such as '1s-3s', got '%s'",
            $field,
            $value
        ));
    }

    /**
     * Nanoseconds of a PATTERN-checked duration, computed as Go's time.ParseDuration does, or null
     * when it is longer than math.MaxInt64 nanoseconds.
     */
    private static function nanoseconds(string $value): ?int
    {
        if ($value === '0') {
            return 0;
        }
        preg_match_all(self::PART, $value, $parts, PREG_SET_ORDER);
        $total = 0;
        foreach ($parts as $part) {
            $unit = self::UNITS[$part[3]];
            $integer = self::leadingInt($part[1]);
            if ($integer === null || $integer > intdiv(PHP_INT_MAX, $unit)) {
                return null;
            }
            $nanoseconds = $integer * $unit;
            [$fraction, $scale] = self::leadingFraction($part[2]);
            if ($fraction > 0) {
                // Go: uint64(float64(f) * (float64(unit) / scale)), at most 3.6e12.
                $extra = (int) floor($fraction * ((float) $unit / $scale));
                if ($nanoseconds > PHP_INT_MAX - $extra) {
                    return null;
                }
                $nanoseconds += $extra;
            }
            if ($total > PHP_INT_MAX - $nanoseconds) {
                return null;
            }
            $total += $nanoseconds;
        }

        return $total;
    }

    /**
     * The integer part, or null above PHP_INT_MAX (Go's leadingInt overflow, or a total Go refuses).
     */
    private static function leadingInt(string $digits): ?int
    {
        $digits = ltrim($digits, '0');
        $max = (string) PHP_INT_MAX;
        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            return null;
        }

        return (int) $digits;
    }

    /**
     * Go's leadingFraction: the digits as an integer up to 1<<63, ignoring the digits after an
     * overflow, and 10 to the power of the digits kept.
     *
     * @return array{float, float}
     */
    private static function leadingFraction(string $digits): array
    {
        $fraction = 0;
        $twoTo63 = false;
        $scale = 1.0;
        foreach (str_split($digits) as $char) {
            if ($twoTo63 || $fraction > intdiv(PHP_INT_MAX, 10)) {
                break;
            }
            $digit = ord($char) - ord('0');
            $tens = $fraction * 10;
            // tens + digit compared with 1<<63, which is PHP_INT_MAX + 1.
            if ($digit > 0 && $tens > PHP_INT_MAX - ($digit - 1)) {
                break;
            }
            if ($digit > 0 && $tens === PHP_INT_MAX - ($digit - 1)) {
                $twoTo63 = true;
            } else {
                $fraction = $tens + $digit;
            }
            $scale *= 10;
        }

        return [$twoTo63 ? 9223372036854775808.0 : (float) $fraction, $scale];
    }
}
