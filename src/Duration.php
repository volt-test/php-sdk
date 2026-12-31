<?php

namespace VoltTest;

use VoltTest\Exceptions\VoltTestException;

/**
 * A length of time, for an argument that also takes a string such as '5m'. Printed, it is text such
 * as "1h2m", with the part under a second in milliseconds, e.g. "1s500ms" or "51.679ms".
 *
 * Example: Load::constant(virtualUsers: 10, duration: Duration::minutes(5))
 */
final readonly class Duration implements \Stringable
{
    // Go's longest duration, math.MaxInt64 nanoseconds, rounded down to milliseconds.
    private const MAX_MS = 9_223_372_036_854;

    private const UNITS = ['h' => 3_600_000, 'm' => 60_000, 's' => 1_000, 'ms' => 1];

    private const NS_PER_MS = 1_000_000;

    private const NS_PER_S = 1_000_000_000;

    // 2^63 as a float: (float) PHP_INT_MAX rounds up to it, so "> PHP_INT_MAX" can't catch overflow.
    private const NS_LIMIT = 9.2233720368547758E18;

    private function __construct(
        private int $nanoseconds,
    ) {
    }

    /**
     * A duration made of whole hours, minutes, seconds and milliseconds, added together. A part you
     * leave out is 0.
     *
     * Example: Duration::of(hours: 1, minutes: 30)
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

        // MAX_MS * NS_PER_MS is below PHP_INT_MAX.
        return new self($total * self::NS_PER_MS);
    }

    /**
     * A duration of whole hours. For an hour and a half, use `of(hours: 1, minutes: 30)`.
     *
     * Example: Load::constant(virtualUsers: 20, duration: Duration::hours(2))
     *
     * @param int|float $hours Zero or more, a whole number.
     *
     * @throws VoltTestException when the value is negative, not a whole number or too long
     */
    public static function hours(int|float $hours): self
    {
        return self::of(hours: $hours);
    }

    /**
     * A duration of whole minutes. It can be more than an hour: `minutes(90)` is the same as '1h30m'.
     *
     * Example: Load::stages()->rampTo(50, over: Duration::minutes(2))
     *
     * @param int|float $minutes Zero or more, a whole number.
     *
     * @throws VoltTestException when the value is negative, not a whole number or too long
     */
    public static function minutes(int|float $minutes): self
    {
        return self::of(minutes: $minutes);
    }

    /**
     * A duration of whole seconds. For a second and a half, use `milliseconds(1500)`.
     *
     * Example: $scenario->thinkTime(Duration::seconds(2))
     *
     * @param int|float $seconds Zero or more, a whole number.
     *
     * @throws VoltTestException when the value is negative, not a whole number or too long
     */
    public static function seconds(int|float $seconds): self
    {
        return self::of(seconds: $seconds);
    }

    /**
     * A duration of whole milliseconds. 1,000 milliseconds is a second.
     *
     * Example: Threshold::p95(Duration::milliseconds(500))
     *
     * @param int|float $milliseconds Zero or more, a whole number.
     *
     * @throws VoltTestException when the value is negative, not a whole number or too long
     */
    public static function milliseconds(int|float $milliseconds): self
    {
        return self::of(milliseconds: $milliseconds);
    }

    /**
     * A duration from a nanosecond count, or null when it is negative.
     *
     * @internal
     */
    public static function fromNanoseconds(int $nanoseconds): ?self
    {
        return $nanoseconds < 0 ? null : new self($nanoseconds);
    }

    /**
     * A duration from a millisecond value in an engine result, rounded to the nearest nanosecond.
     * Null when the value is negative, not finite or longer than PHP_INT_MAX nanoseconds; never
     * throws or warns.
     *
     * @internal
     */
    public static function fromResultMilliseconds(int|float $milliseconds): ?self
    {
        if (! is_finite((float) $milliseconds) || $milliseconds < 0) {
            return null;
        }
        // Checked on the float: casting one at or above 2^63 to int wraps, and PHP 8.5 warns.
        $nanoseconds = $milliseconds * 1e6;
        if ($nanoseconds >= self::NS_LIMIT) {
            return null;
        }

        return new self((int) round($nanoseconds));
    }

    /**
     * The duration as text, largest unit first, e.g. "1h30m", "1s500ms", "51.679ms" or "0s".
     * Hours, minutes and seconds are whole; the rest is milliseconds with up to 6 decimals.
     */
    public function __toString(): string
    {
        if ($this->nanoseconds === 0) {
            return '0s';
        }

        $text = '';
        $rest = intdiv($this->nanoseconds, self::NS_PER_S) * self::UNITS['s'];
        foreach (['h', 'm', 's'] as $unit) {
            $count = intdiv($rest, self::UNITS[$unit]);
            if ($count > 0) {
                $text .= $count . $unit;
                $rest -= $count * self::UNITS[$unit];
            }
        }
        $subSecond = $this->nanoseconds % self::NS_PER_S;

        return $subSecond === 0 ? $text : $text . self::millisecondsText($subSecond);
    }

    /**
     * The length in milliseconds, with the nanoseconds as a fraction: the float nearest the
     * exact value, so very long durations lose the last digits; toNanoseconds() is exact. 2 seconds
     * is 2000.0.
     *
     * Example: echo $result->summary->p95?->toMilliseconds();
     */
    public function toMilliseconds(): float
    {
        // Parsing the exact decimal text rounds once; whole + fraction / 1e6 rounds twice.
        return (float) (intdiv($this->nanoseconds, self::NS_PER_MS) . '.'
            . str_pad((string) ($this->nanoseconds % self::NS_PER_MS), 6, '0', STR_PAD_LEFT));
    }

    /**
     * The length in nanoseconds, which is how it is stored. 1 millisecond is 1000000.
     *
     * Example: echo $result->summary->max?->toNanoseconds();
     */
    public function toNanoseconds(): int
    {
        return $this->nanoseconds;
    }

    /**
     * The whole length as decimal milliseconds, e.g. "1500ms", "0.5ms" or "0ms".
     *
     * @internal
     */
    public function toMillisecondsText(): string
    {
        return self::millisecondsText($this->nanoseconds);
    }

    // "<ms>[.<up to 6 digits>]ms" with trailing zeros trimmed, in integer math so no float
    // rounding or locale can change the digits.
    private static function millisecondsText(int $nanoseconds): string
    {
        $text = (string) intdiv($nanoseconds, self::NS_PER_MS);
        $fraction = $nanoseconds % self::NS_PER_MS;
        if ($fraction !== 0) {
            $text .= '.' . rtrim(str_pad((string) $fraction, 6, '0', STR_PAD_LEFT), '0');
        }

        return $text . 'ms';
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
