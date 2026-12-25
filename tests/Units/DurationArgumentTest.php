<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\DurationArgument;
use VoltTest\Exceptions\VoltTestException;

class DurationArgumentTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function positiveProvider(): array
    {
        return [
            'seconds' => ['30s'],
            'minutes' => ['5m'],
            'hours' => ['1h'],
            'hours and minutes' => ['1h30m'],
            'fraction' => ['1.5h'],
            'leading dot fraction' => ['.5s'],
            'milliseconds' => ['300ms'],
            'microseconds' => ['10us'],
            'micro sign' => ['10µs'],
            'greek mu' => ['10μs'],
            'nanoseconds' => ['5ns'],
            'zero part then positive' => ['0h1s'],
            'large' => ['999m'],
            'fractional minutes' => ['1.5m'],
            'seconds over a minute' => ['90s'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function zeroProvider(): array
    {
        return [
            'bare zero' => ['0'],
            'zero seconds' => ['0s'],
            'zero minutes zero seconds' => ['0m0s'],
            'zero fraction' => ['0.0s'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidProvider(): array
    {
        return [
            'empty' => [''],
            'negative' => ['-1s'],
            'plus sign' => ['+1s'],
            'bare number' => ['5'],
            'double zero' => ['00'],
            'unknown unit' => ['5x'],
            'word unit' => ['30min'],
            'only unit' => ['s'],
            'trailing newline' => ["30s\n"],
            'leading space' => [' 30s'],
            'inner space' => ['1h 30m'],
            'trailing number without unit' => ['1m30'],
            'dot without digits' => ['.s'],
            'upper case unit' => ['5S'],
            'arabic-indic digits' => ['٣٠s'],
            'fullwidth digits' => ['３０s'],
            'mixed digits' => ['1٠s'],
        ];
    }

    #[DataProvider('positiveProvider')]
    public function testPositiveReturnsPositiveStringsVerbatim(string $value): void
    {
        $this->assertSame($value, DurationArgument::positive('duration', $value));
    }

    #[DataProvider('positiveProvider')]
    #[DataProvider('zeroProvider')]
    public function testNonNegativeReturnsZeroAndPositiveStringsVerbatim(string $value): void
    {
        $this->assertSame($value, DurationArgument::nonNegative('duration', $value));
    }

    #[DataProvider('zeroProvider')]
    #[DataProvider('invalidProvider')]
    public function testPositiveRejectsZeroAndInvalidDurations(string $value): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(
            sprintf("rampUp must be a positive duration like '30s' or '5m', got '%s'", $value)
        );

        DurationArgument::positive('rampUp', $value);
    }

    #[DataProvider('invalidProvider')]
    public function testNonNegativeRejectsInvalidDurations(string $value): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(
            sprintf("stopGrace must be a duration like '0s', '30s' or '5m', got '%s'", $value)
        );

        DurationArgument::nonNegative('stopGrace', $value);
    }

    public function testDurationReturnsItsCanonicalString(): void
    {
        $this->assertSame('1h2m', DurationArgument::positive('duration', Duration::of(hours: 1, minutes: 2)));
        $this->assertSame('1h2m', DurationArgument::nonNegative('duration', Duration::of(hours: 1, minutes: 2)));
        $this->assertSame('0s', DurationArgument::nonNegative('duration', Duration::of()));
    }

    public function testZeroDurationFailsExactlyLikeTheZeroString(): void
    {
        $this->assertSame(
            $this->messageOf(static fn () => DurationArgument::positive('x', '0s')),
            $this->messageOf(static fn () => DurationArgument::positive('x', Duration::of()))
        );
    }

    /**
     * Think times the SDK writes, with the lo and hi nanoseconds Go's time.ParseDuration gives.
     *
     * @return array<string, array{string, int, int}>
     */
    public static function acceptedThinkTimes(): array
    {
        return [
            'bare zero' => ['0', 0, 0],
            'zero seconds' => ['0s', 0, 0],
            'range from zero' => ['0-1m30s', 0, 90_000_000_000],
            'equal bounds' => ['1s-1s', 1_000_000_000, 1_000_000_000],
            'equal bounds, fraction and ms' => ['1.5s-1500ms', 1_500_000_000, 1_500_000_000],
            'equal bounds, tenth and ms' => ['0.1s-100ms', 100_000_000, 100_000_000],
            'milliseconds' => ['300ms', 300_000_000, 300_000_000],
            'range' => ['1s-3s', 1_000_000_000, 3_000_000_000],
            'leading dot' => ['.5s', 500_000_000, 500_000_000],
            'leading dot range' => ['.5s-1s', 500_000_000, 1_000_000_000],
            'micro sign and us' => ['1us-1µs', 1_000, 1_000],
            'greek mu and us' => ['1us-1μs', 1_000, 1_000],
            'go maximum' => ['2562047h47m16s854775807ns', PHP_INT_MAX, PHP_INT_MAX],
            'go maximum in ns' => ['9223372036854775807ns', PHP_INT_MAX, PHP_INT_MAX],
            'go maximum with fraction' => ['2562047h47m16.854775807s', PHP_INT_MAX, PHP_INT_MAX],
            'go maximum range' => ['2562047h47m16s854775807ns-2562047h47m16s854775807ns', PHP_INT_MAX, PHP_INT_MAX],
            'fraction of 2^63' => ['0.9223372036854775808h', 3_320_413_933_267, 3_320_413_933_267],
            'fraction digit past overflow' => ['0.9223372036854775809h', 3_320_413_933_267, 3_320_413_933_267],
            'long fraction' => ['0.12345678901234567890123s', 123_456_789, 123_456_789],
            'repeating fraction of hours' => ['1.333333333333333333333h', 4_800_000_000_000, 4_800_000_000_000],
            'fraction of hours' => ['1.1h', 3_960_000_000_000, 3_960_000_000_000],
            'fraction of minutes' => ['0.3m', 18_000_000_000, 18_000_000_000],
            'one ns fraction' => ['0.000000001s-1ns', 1, 1],
            'leading zeros' => ['00000000000000000000001s-0009223372036854775807ns', 1_000_000_000, PHP_INT_MAX],
            'one ns apart' => ['1h-1h0m0.000000001s', 3_600_000_000_000, 3_600_000_000_001],
        ];
    }

    /**
     * Think times the SDK refuses. Go accepts '', the signed single values and the digit-dot
     * forms; the SDK is stricter there on purpose.
     *
     * @return array<string, array{string}>
     */
    public static function refusedThinkTimes(): array
    {
        return [
            'empty' => [''],
            'reversed' => ['3s-1s'],
            'missing upper bound' => ['1s-'],
            'three parts' => ['1s-3s-5s'],
            'inner space' => ['1 s'],
            'spaces around hyphen' => ['1s - 3s'],
            'negative upper bound' => ['1s--3s'],
            'negative' => ['-1s'],
            'negative zero' => ['-0s'],
            'negative bare zero' => ['-0'],
            'plus zero' => ['+0s'],
            'plus sign' => ['+1s'],
            'plus sign range' => ['+1s-2s'],
            'digit dot' => ['1.s'],
            'digit dot range' => ['1.s-2s'],
            'one ns over go maximum' => ['2562047h47m16s854775808ns'],
            'range bound over go maximum' => ['0s-2562047h47m16s854775808ns'],
            'integer over 64 bits' => ['99999999999999999999s'],
            'ns over go maximum' => ['9223372036854775808ns'],
            'fraction over go maximum' => ['2562047h47m16.854775808s'],
            'only hyphen' => ['-'],
            'bare number' => ['5'],
        ];
    }

    #[DataProvider('acceptedThinkTimes')]
    public function testThinkTimeReturnsAcceptedStringsVerbatim(string $value): void
    {
        $this->assertSame($value, DurationArgument::thinkTime('think_time', $value));
    }

    #[DataProvider('acceptedThinkTimes')]
    public function testThinkTimeBoundsMatchGo(string $value, int $lo, int $hi): void
    {
        $bounds = new \ReflectionMethod(DurationArgument::class, 'thinkTimeBounds');

        $this->assertSame([$lo, $hi], $bounds->invoke(null, 'think_time', $value));
    }

    #[DataProvider('refusedThinkTimes')]
    public function testThinkTimeRefuses(string $value): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessageMatches('/^think_time .*' . preg_quote("got '{$value}'", '/') . '$/u');

        DurationArgument::thinkTime('think_time', $value);
    }

    public function testThinkTimeTakesADuration(): void
    {
        $this->assertSame('2s', DurationArgument::thinkTime('think_time', Duration::seconds(2)));
        $this->assertSame('1h2m', DurationArgument::thinkTime('think_time', Duration::of(hours: 1, minutes: 2)));
    }

    public function testThinkTimeMessages(): void
    {
        $this->assertSame(
            "think_time must be a duration such as '500ms' or a range such as '1s-3s', got '1s-'",
            $this->messageOf(static fn () => DurationArgument::thinkTime('think_time', '1s-'))
        );
        $this->assertSame(
            "think_time must give the shorter duration first, such as '1s-3s', got '3s-1s'",
            $this->messageOf(static fn () => DurationArgument::thinkTime('think_time', '3s-1s'))
        );
        $this->assertSame(
            "think_time is longer than the engine accepts (at most 2562047h47m16.854775807s), got '9223372036854775808ns'",
            $this->messageOf(static fn () => DurationArgument::thinkTime('think_time', '9223372036854775808ns'))
        );
    }

    /**
     * A minimum and a maximum, the range written, and the lo and hi nanoseconds Go gives for it.
     *
     * @return array<string, array{Duration|string, Duration|string, string, int, int}>
     */
    public static function acceptedThinkTimePairs(): array
    {
        return [
            'two durations' => [Duration::seconds(1), Duration::seconds(5), '1s-5s', 1_000_000_000, 5_000_000_000],
            'zero to minutes' => ['0s', Duration::of(minutes: 1, seconds: 30), '0s-1m30s', 0, 90_000_000_000],
            'string then duration' => ['500ms', Duration::of(seconds: 1, milliseconds: 500), '500ms-1s500ms', 500_000_000, 1_500_000_000],
            'duration then string' => [Duration::seconds(1), '1.5s', '1s-1.5s', 1_000_000_000, 1_500_000_000],
            'equal bounds' => [Duration::seconds(1), Duration::seconds(1), '1s-1s', 1_000_000_000, 1_000_000_000],
            'equal bounds, different units' => ['1.5s', Duration::milliseconds(1500), '1.5s-1s500ms', 1_500_000_000, 1_500_000_000],
            'zero duration minimum' => [Duration::seconds(0), Duration::seconds(1), '0s-1s', 0, 1_000_000_000],
            'bare zero minimum' => ['0', '1s', '0-1s', 0, 1_000_000_000],
            'both zero' => [Duration::of(), '0s', '0s-0s', 0, 0],
            'hours and minutes' => [Duration::minutes(90), Duration::of(hours: 1, minutes: 30, milliseconds: 1), '1h30m-1h30m1ms', 5_400_000_000_000, 5_400_001_000_000],
            'one ns apart' => [Duration::hours(1), '1h0m0.000000001s', '1h-1h0m0.000000001s', 3_600_000_000_000, 3_600_000_000_001],
            'go maximum' => ['0s', '2562047h47m16s854775807ns', '0s-2562047h47m16s854775807ns', 0, PHP_INT_MAX],
            'go maximum both' => ['9223372036854775807ns', '2562047h47m16.854775807s', '9223372036854775807ns-2562047h47m16.854775807s', PHP_INT_MAX, PHP_INT_MAX],
        ];
    }

    #[DataProvider('acceptedThinkTimePairs')]
    public function testThinkTimeWithAMaximumReturnsTheRange(Duration|string $min, Duration|string $max, string $range): void
    {
        $this->assertSame($range, DurationArgument::thinkTime('think_time', $min, $max));
    }

    #[DataProvider('acceptedThinkTimePairs')]
    public function testThinkTimeWithAMaximumBoundsMatchGo(
        Duration|string $min,
        Duration|string $max,
        string $range,
        int $lo,
        int $hi
    ): void {
        $bounds = new \ReflectionMethod(DurationArgument::class, 'thinkTimeBounds');

        $this->assertSame(
            [$lo, $hi],
            $bounds->invoke(null, 'think_time', DurationArgument::thinkTime('think_time', $min, $max))
        );
    }

    /**
     * The minimum, the maximum and the argument the message quotes.
     *
     * @return array<string, array{Duration|string, Duration|string, string}>
     */
    public static function thinkTimePairsWithABadArgument(): array
    {
        return [
            'range as minimum' => ['1s-2s', '3s', '1s-2s'],
            'range as maximum' => ['1s', '2s-3s', '2s-3s'],
            'range as maximum after a duration' => [Duration::seconds(1), '2s-3s', '2s-3s'],
            'range as both' => ['1s-2s', '3s-4s', '1s-2s'],
            'empty minimum' => ['', '1s', ''],
            'empty maximum' => ['1s', '', ''],
            'empty both' => ['', '', ''],
            'empty maximum after a duration' => [Duration::seconds(1), '', ''],
            'negative minimum' => ['-1s', '2s', '-1s'],
            'negative maximum' => ['1s', '-2s', '-2s'],
            'negative zero minimum' => ['-0s', '1s', '-0s'],
            'plus sign minimum' => ['+1s', '2s', '+1s'],
            'plus sign maximum' => ['1s', '+2s', '+2s'],
            'spaced minimum' => ['1 s', '2s', '1 s'],
            'leading space maximum' => ['1s', ' 2s', ' 2s'],
            'trailing newline maximum' => ['1s', "2s\n", "2s\n"],
            'trailing hyphen minimum' => ['1s-', '2s', '1s-'],
            'only hyphen maximum' => ['1s', '-', '-'],
            'bare number minimum' => ['1', '2s', '1'],
            'digit dot maximum' => ['1s', '2.s', '2.s'],
            'unknown unit maximum' => ['1s', '2x', '2x'],
        ];
    }

    #[DataProvider('thinkTimePairsWithABadArgument')]
    public function testThinkTimeWithAMaximumTakesOneDurationPerArgument(
        Duration|string $min,
        Duration|string $max,
        string $quoted
    ): void {
        $this->assertSame(
            "think_time must be one duration per argument when a maximum is given, such as '1s' and '3s', got '{$quoted}'",
            $this->messageOf(static fn () => DurationArgument::thinkTime('think_time', $min, $max))
        );
    }

    /**
     * @return array<string, array{Duration|string, Duration|string, string}>
     */
    public static function reversedThinkTimePairs(): array
    {
        return [
            'two durations' => [Duration::seconds(5), Duration::seconds(1), '5s-1s'],
            'two strings' => ['3s', '1s', '3s-1s'],
            'different units' => ['1501ms', Duration::milliseconds(1500), '1501ms-1s500ms'],
            'one ns apart' => ['1h0m0.000000001s', Duration::hours(1), '1h0m0.000000001s-1h'],
            'zero maximum' => [Duration::milliseconds(1), '0', '1ms-0'],
        ];
    }

    #[DataProvider('reversedThinkTimePairs')]
    public function testThinkTimeWithAShorterMaximumIsRefused(Duration|string $min, Duration|string $max, string $joined): void
    {
        $this->assertSame(
            "think_time must give the shorter duration first, such as '1s-3s', got '{$joined}'",
            $this->messageOf(static fn () => DurationArgument::thinkTime('think_time', $min, $max))
        );
    }

    /**
     * @return array<string, array{Duration|string, Duration|string, string}>
     */
    public static function thinkTimePairsOverGoMaximum(): array
    {
        return [
            'maximum one ns over' => ['0s', '2562047h47m16s854775808ns', '0s-2562047h47m16s854775808ns'],
            'maximum one ns over after a duration' => [Duration::seconds(1), '9223372036854775808ns', '1s-9223372036854775808ns'],
            'both one ns over' => ['9223372036854775808ns', '9223372036854775808ns', '9223372036854775808ns-9223372036854775808ns'],
            'minimum over 64 bits' => ['99999999999999999999s', '1s', '99999999999999999999s-1s'],
        ];
    }

    #[DataProvider('thinkTimePairsOverGoMaximum')]
    public function testThinkTimeWithAMaximumOverGoMaximumIsRefused(Duration|string $min, Duration|string $max, string $joined): void
    {
        $this->assertSame(
            "think_time is longer than the engine accepts (at most 2562047h47m16.854775807s), got '{$joined}'",
            $this->messageOf(static fn () => DurationArgument::thinkTime('think_time', $min, $max))
        );
    }

    public function testThinkTimeWithANullMaximumIsTheOneArgumentForm(): void
    {
        $this->assertSame('2s', DurationArgument::thinkTime('think_time', '2s', null));
        $this->assertSame('1s-3s', DurationArgument::thinkTime('think_time', '1s-3s', null));
        $this->assertSame('2s', DurationArgument::thinkTime('think_time', Duration::seconds(2), null));
        $this->assertSame(
            $this->messageOf(static fn () => DurationArgument::thinkTime('think_time', '3s-1s')),
            $this->messageOf(static fn () => DurationArgument::thinkTime('think_time', '3s-1s', null))
        );
    }

    public function testPositiveAndNonNegativeRefuseDurationsOverGoMaximum(): void
    {
        $this->assertSame(
            "duration is longer than the engine accepts (at most 2562047h47m16.854775807s), got '9999999999h'",
            $this->messageOf(static fn () => DurationArgument::positive('duration', '9999999999h'))
        );
        $this->assertSame(
            "duration is longer than the engine accepts (at most 2562047h47m16.854775807s), got '9999999999h'",
            $this->messageOf(static fn () => DurationArgument::nonNegative('duration', '9999999999h'))
        );
        $this->assertSame(
            '2562047h47m16.854775807s',
            DurationArgument::positive('duration', '2562047h47m16.854775807s')
        );
        $this->assertSame(
            '2562047h47m16.854775807s',
            DurationArgument::nonNegative('duration', '2562047h47m16.854775807s')
        );
    }

    public function testPositiveRefusesSubNanosecondDurationThatRoundsToZero(): void
    {
        $this->assertSame(
            "duration must be a positive duration like '30s' or '5m', got '0.5ns'",
            $this->messageOf(static fn () => DurationArgument::positive('duration', '0.5ns'))
        );
        $this->assertSame('0.5ns', DurationArgument::nonNegative('duration', '0.5ns'));
        $this->assertSame('1ns', DurationArgument::positive('duration', '1ns'));
    }

    /**
     * @param \Closure(): mixed $call
     */
    private function messageOf(\Closure $call): string
    {
        try {
            $call();
        } catch (VoltTestException $e) {
            return $e->getMessage();
        }
        $this->fail('Expected a VoltTestException');
    }
}
