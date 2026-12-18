<?php

namespace VoltTest;

use VoltTest\Exceptions\VoltTestException;

/**
 * A length of time for load arguments. Prints as a Go duration string such as "1h2m".
 *
 * Example: Duration::of(hours: 1, minutes: 30), Duration::minutes(5), Duration::seconds(30)
 */
final readonly class Duration implements \Stringable
{
    // Go's longest duration, math.MaxInt64 nanoseconds, rounded down to milliseconds.
    private const MAX_MS = 9_223_372_036_854;

    private const UNITS = ['h' => 3_600_000, 'm' => 60_000, 's' => 1_000, 'ms' => 1];

    private function __construct(
        private int $milliseconds,
    ) {
    }

    /**
     * A duration made of whole hours, minutes, seconds and milliseconds, added together.
     *
     * @param int|float $hours Zero or more, a whole number.
     * @param int|float $minutes Zero or more, a whole number.
     * @param int|float $seconds Zero or more, a whole number.
     * @param int|float $milliseconds Zero or more, a whole number.
     *
     * @throws VoltTestException when a part is negative or not a whole number, or the total is
     *                           longer than the engine accepts
     */
    public static function of(
        int|float $hours = 0,
        int|float $minutes = 0,
        int|float $seconds = 0,
        int|float $milliseconds = 0,
    ): self {
        $total = self::add(0, 'hours', $hours, self::UNITS['h']);
        $total = self::add($total, 'minutes', $minutes, self::UNITS['m']);
        $total = self::add($total, 'seconds', $seconds, self::UNITS['s']);
        $total = self::add($total, 'milliseconds', $milliseconds, self::UNITS['ms']);

        return new self($total);
    }

    /**
     * @param int|float $hours Zero or more, a whole number.
     *
     * @throws VoltTestException when the value is negative, not a whole number or too long
     */
    public static function hours(int|float $hours): self
    {
        return self::of(hours: $hours);
    }

    /**
     * @param int|float $minutes Zero or more, a whole number.
     *
     * @throws VoltTestException when the value is negative, not a whole number or too long
     */
    public static function minutes(int|float $minutes): self
    {
        return self::of(minutes: $minutes);
    }

    /**
     * @param int|float $seconds Zero or more, a whole number.
     *
     * @throws VoltTestException when the value is negative, not a whole number or too long
     */
    public static function seconds(int|float $seconds): self
    {
        return self::of(seconds: $seconds);
    }

    /**
     * @param int|float $milliseconds Zero or more, a whole number.
     *
     * @throws VoltTestException when the value is negative, not a whole number or too long
     */
    public static function milliseconds(int|float $milliseconds): self
    {
        return self::of(milliseconds: $milliseconds);
    }

    /**
     * The Go duration string, largest unit first, e.g. "1h30m", "1s500ms" or "0s".
     */
    public function __toString(): string
    {
        if ($this->milliseconds === 0) {
            return '0s';
        }

        $text = '';
        $rest = $this->milliseconds;
        foreach (self::UNITS as $unit => $size) {
            $count = intdiv($rest, $size);
            if ($count > 0) {
                $text .= $count . $unit;
                $rest -= $count * $size;
            }
        }

        return $text;
    }

    /**
     * The length in whole milliseconds, which is how it is stored.
     *
     * @internal
     */
    public function toMilliseconds(): int
    {
        return $this->milliseconds;
    }

    /**
     * @throws VoltTestException
     */
    private static function add(int $total, string $name, int|float $part, int $unitMs): int
    {
        // Checked on the float itself: casting a huge float to int can wrap into range.
        if (is_float($part) && (! is_finite($part) || floor($part) !== $part)) {
            // Spelled out: PHP 8.5 warns when NAN is turned into a string.
            $shown = is_nan($part) ? 'NAN' : (string) $part;

            throw new VoltTestException(sprintf('Duration %s must be a whole number, got %s', $name, $shown));
        }
        if ($part < 0) {
            throw new VoltTestException(sprintf('Duration %s must be 0 or more, got %s', $name, $part));
        }
        // Compared before the cast and multiply, so neither can overflow.
        if ($part > intdiv(self::MAX_MS - $total, $unitMs)) {
            throw new VoltTestException(
                'Duration is longer than the engine accepts (at most 2562047h47m16s854ms)'
            );
        }

        return $total + (int) $part * $unitMs;
    }
}
