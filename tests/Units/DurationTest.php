<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\DurationArgument;
use VoltTest\Exceptions\VoltTestException;

class DurationTest extends TestCase
{
    private const NEGATIVE = 'must be 0 or more';

    private const NOT_WHOLE = 'must be a whole number';

    private const TOO_LONG = 'Duration is longer than the engine accepts (at most 2562047h47m16s854ms)';

    // The ms column is checked through Duration::milliseconds() because the string form is unique per value.
    /**
     * @return array<string, array{Duration, string, int}>
     */
    public static function canonicalProvider(): array
    {
        return [
            'hours and minutes' => [Duration::of(hours: 1, minutes: 2), '1h2m', 3_720_000],
            'zero' => [Duration::of(), '0s', 0],
            'zero seconds' => [Duration::seconds(0), '0s', 0],
            'minutes carry into hours' => [Duration::of(minutes: 90), '1h30m', 5_400_000],
            'seconds carry into hours' => [Duration::seconds(3600), '1h', 3_600_000],
            'milliseconds carry into seconds' => [Duration::milliseconds(1500), '1s500ms', 1500],
            'all parts' => [Duration::of(hours: 1, minutes: 2, seconds: 3, milliseconds: 4), '1h2m3s4ms', 3_723_004],
            'gap in the middle' => [Duration::of(hours: 1, seconds: 5), '1h5s', 3_605_000],
            'hours and milliseconds' => [Duration::milliseconds(3_600_001), '1h1ms', 3_600_001],
            'milliseconds' => [Duration::milliseconds(300), '300ms', 300],
            'seconds' => [Duration::seconds(30), '30s', 30_000],
            'minutes' => [Duration::minutes(5), '5m', 300_000],
            'hours' => [Duration::hours(2), '2h', 7_200_000],
            'milliseconds carry into minutes' => [Duration::milliseconds(60_000), '1m', 60_000],
            'whole float' => [Duration::seconds(2.0), '2s', 2000],
            'maximum' => [Duration::milliseconds(9_223_372_036_854), '2562047h47m16s854ms', 9_223_372_036_854],
            'maximum from parts' => [
                Duration::of(hours: 2_562_047, minutes: 47, seconds: 16, milliseconds: 854),
                '2562047h47m16s854ms',
                9_223_372_036_854,
            ],
        ];
    }

    #[DataProvider('canonicalProvider')]
    public function testCanonicalString(Duration $duration, string $expected, int $expectedMs): void
    {
        $this->assertSame($expected, (string) $duration);
        $this->assertSame($expected, (string) Duration::milliseconds($expectedMs));
    }

    public function testMaximumIsAccepted(): void
    {
        $this->assertSame('2562047h47m16s854ms', (string) Duration::milliseconds(9_223_372_036_854));
        $this->assertSame('2562047h', (string) Duration::hours(2_562_047));
    }

    public function testIsStringable(): void
    {
        $this->assertInstanceOf(\Stringable::class, Duration::minutes(1));
    }

    /**
     * Invalid cases are closures, so the exception is thrown inside the test, not in the provider.
     *
     * @return array<string, array{\Closure(): Duration, string}>
     */
    public static function invalidProvider(): array
    {
        return [
            'negative hours' => [static fn () => Duration::hours(-1), 'Duration hours ' . self::NEGATIVE . ', got -1'],
            'negative minutes' => [static fn () => Duration::minutes(-1), 'Duration minutes ' . self::NEGATIVE . ', got -1'],
            'negative seconds' => [static fn () => Duration::seconds(-1), 'Duration seconds ' . self::NEGATIVE . ', got -1'],
            'negative milliseconds' => [
                static fn () => Duration::milliseconds(-1),
                'Duration milliseconds ' . self::NEGATIVE . ', got -1',
            ],
            'negative part with positive total' => [
                static fn () => Duration::of(hours: 1, minutes: -30),
                'Duration minutes ' . self::NEGATIVE . ', got -30',
            ],
            'fractional seconds' => [static fn () => Duration::seconds(1.5), 'Duration seconds ' . self::NOT_WHOLE . ', got 1.5'],
            'fractional hours' => [static fn () => Duration::hours(0.5), 'Duration hours ' . self::NOT_WHOLE . ', got 0.5'],
            'fractional milliseconds' => [
                static fn () => Duration::milliseconds(0.1),
                'Duration milliseconds ' . self::NOT_WHOLE . ', got 0.1',
            ],
            'infinity' => [static fn () => Duration::seconds(INF), 'Duration seconds ' . self::NOT_WHOLE . ', got INF'],
            'negative infinity' => [static fn () => Duration::seconds(-INF), 'Duration seconds ' . self::NOT_WHOLE . ', got -INF'],
            'not a number' => [static fn () => Duration::seconds(NAN), 'Duration seconds ' . self::NOT_WHOLE . ', got NAN'],
            'maximum plus one millisecond' => [static fn () => Duration::milliseconds(9_223_372_036_855), self::TOO_LONG],
            'hours above maximum' => [static fn () => Duration::hours(2_562_048), self::TOO_LONG],
            'minutes push the sum above maximum' => [static fn () => Duration::of(hours: 2_562_047, minutes: 48), self::TOO_LONG],
            'milliseconds push the sum above maximum' => [
                static fn () => Duration::of(hours: 2_562_047, minutes: 47, seconds: 16, milliseconds: 855),
                self::TOO_LONG,
            ],
            'largest int hours' => [static fn () => Duration::hours(PHP_INT_MAX), self::TOO_LONG],
            'largest int minutes' => [static fn () => Duration::minutes(PHP_INT_MAX), self::TOO_LONG],
            'huge float milliseconds' => [static fn () => Duration::milliseconds(1e20), self::TOO_LONG],
            'largest int as float seconds' => [static fn () => Duration::seconds((float) PHP_INT_MAX), self::TOO_LONG],
            // These two cast to an in-range int (0 and 2**40), so they catch a cast before the bound check.
            'float hours that wrap to zero' => [static fn () => Duration::hours(2.0 ** 64), self::TOO_LONG],
            'float milliseconds that wrap into range' => [
                static fn () => Duration::milliseconds(2.0 ** 65 + 2.0 ** 40),
                self::TOO_LONG,
            ],
        ];
    }

    /**
     * @param \Closure(): Duration $make
     */
    #[DataProvider('invalidProvider')]
    public function testInvalidThrows(\Closure $make, string $message): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage($message);

        $make();
    }

    public function testNotANumberFailsWithoutAPhpWarning(): void
    {
        // The SDK error handler turns warnings into ErrorException; PHP 8.5 warns when NAN becomes a string.
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });

        try {
            $this->expectException(VoltTestException::class);
            $this->expectExceptionMessage('Duration seconds ' . self::NOT_WHOLE . ', got NAN');

            Duration::seconds(NAN);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @return array<string, array{int, string}> nanoseconds, string form
     */
    public static function nanosecondProvider(): array
    {
        return [
            'zero' => [0, '0s'],
            'one nanosecond' => [1, '0.000001ms'],
            'one microsecond' => [1_000, '0.001ms'],
            'sub-millisecond' => [416_000, '0.416ms'],
            'milliseconds with a fraction' => [51_679_000, '51.679ms'],
            'trailing zeros trimmed' => [1_500_000, '1.5ms'],
            'seconds and milliseconds' => [1_500_000_000, '1s500ms'],
            'seconds and a nanosecond' => [1_000_000_001, '1s0.000001ms'],
            'hours and a fraction' => [3_600_000_000_000 + 250_500_000, '1h250.5ms'],
            'whole seconds' => [2_000_000_000, '2s'],
            'largest factory value' => [9_223_372_036_854_000_000, '2562047h47m16s854ms'],
            'largest value' => [PHP_INT_MAX, '2562047h47m16s854.775807ms'],
        ];
    }

    #[DataProvider('nanosecondProvider')]
    public function testNanosecondsPrintWithDecimalMilliseconds(int $nanoseconds, string $expected): void
    {
        $duration = Duration::fromNanoseconds($nanoseconds);

        $this->assertNotNull($duration);
        $this->assertSame($expected, (string) $duration);
        $this->assertSame($nanoseconds, $duration->toNanoseconds());
        // The engine must read it back: nonNegative() checks PATTERN and the Go maximum.
        $this->assertSame($expected, DurationArgument::nonNegative('stop_grace', $duration));
    }

    #[DataProvider('canonicalProvider')]
    public function testFactoryStringsAreValidArguments(Duration $duration, string $expected): void
    {
        $this->assertSame($expected, DurationArgument::nonNegative('stop_grace', $duration));
    }

    public function testReaders(): void
    {
        $this->assertSame(1_500_000_000, Duration::milliseconds(1500)->toNanoseconds());
        $this->assertSame(1500.0, Duration::milliseconds(1500)->toMilliseconds());
        $this->assertSame(0.0, Duration::of()->toMilliseconds());
        $this->assertSame(9_223_372_036_854_000_000, Duration::milliseconds(9_223_372_036_854)->toNanoseconds());
        $this->assertSame(51.679, Duration::fromNanoseconds(51_679_000)?->toMilliseconds());
        $this->assertSame(0.000001, Duration::fromNanoseconds(1)?->toMilliseconds());
        $this->assertSame(9223372036854.775807, Duration::fromNanoseconds(PHP_INT_MAX)?->toMilliseconds());
        // Summing a whole part and a float fraction rounds twice and is one ulp off for these.
        $this->assertSame(26.798, Duration::fromNanoseconds(26_798_000)?->toMilliseconds());
        $this->assertSame(8.601, Duration::fromNanoseconds(8_601_000)?->toMilliseconds());
        $this->assertSame(1.469, Duration::fromNanoseconds(1_469_000)?->toMilliseconds());
    }

    public function testToMillisecondsKeepsTheDigitsAbove2To53Nanoseconds(): void
    {
        // 2^53 + 1 ns: as a float it becomes 2^53, so dividing it by 1e6 ends in ...992.
        $this->assertSame(9007199254.740993, Duration::fromNanoseconds(9_007_199_254_740_993)?->toMilliseconds());
    }

    public function testResultMillisecondsRoundTripThroughToMilliseconds(): void
    {
        $offBy = [];
        for ($i = 0; $i < 100_000; $i++) {
            $milliseconds = $i / 1000.0;
            $back = Duration::fromResultMilliseconds($milliseconds)?->toMilliseconds();
            if ($back !== $milliseconds) {
                $offBy[] = var_export($milliseconds, true) . ' => ' . var_export($back, true);
            }
        }

        $this->assertSame([], array_slice($offBy, 0, 5), count($offBy) . ' of 100000 values did not round-trip');
    }

    public function testMillisecondsText(): void
    {
        $this->assertSame('0ms', Duration::of()->toMillisecondsText());
        $this->assertSame('1500ms', Duration::of(seconds: 1, milliseconds: 500)->toMillisecondsText());
        $this->assertSame('0.000001ms', Duration::fromNanoseconds(1)?->toMillisecondsText());
        $this->assertSame('9223372036854.775807ms', Duration::fromNanoseconds(PHP_INT_MAX)?->toMillisecondsText());
    }

    public function testNegativeNanosecondsAreNull(): void
    {
        $this->assertNull(Duration::fromNanoseconds(-1));
        $this->assertNull(Duration::fromNanoseconds(PHP_INT_MIN));
    }

    /**
     * @return array<string, array{int|float, int}> milliseconds, nanoseconds
     */
    public static function resultMillisecondsProvider(): array
    {
        return [
            'int zero' => [0, 0],
            'float zero' => [0.0, 0],
            'negative zero' => [-0.0, 0],
            'one microsecond' => [0.001, 1_000],
            'sub-millisecond' => [0.416, 416_000],
            'milliseconds with a fraction' => [51.679, 51_679_000],
            'int milliseconds' => [42, 42_000_000],
            // Above 2^53 ns (about 104 days) the float * 1e6 keeps about a microsecond.
            'largest int factory value' => [9_223_372_036_854, 9_223_372_036_853_999_616],
            // Just under 2^63 ns after * 1e6.
            'just under the limit' => [9223372036854.774, 9_223_372_036_854_773_760],
        ];
    }

    #[DataProvider('resultMillisecondsProvider')]
    public function testResultMilliseconds(int|float $milliseconds, int $expected): void
    {
        $duration = $this->withoutWarnings(static fn () => Duration::fromResultMilliseconds($milliseconds));

        $this->assertNotNull($duration);
        $this->assertSame($expected, $duration->toNanoseconds());
    }

    /**
     * The overflow rows would warn on PHP 8.5, and wrap on older versions, if cast to int.
     *
     * @return array<string, array{int|float}>
     */
    public static function unusableResultMillisecondsProvider(): array
    {
        return [
            'rounds to 2^63 nanoseconds' => [9223372036854.775],
            'above the limit' => [9223372036854.776],
            'wraps to a positive int' => [2.0e13],
            'wraps to zero' => [1e300],
            'largest int' => [PHP_INT_MAX],
            'negative' => [-0.001],
            'negative int' => [-1],
            'not a number' => [NAN],
            'infinity' => [INF],
            'negative infinity' => [-INF],
        ];
    }

    #[DataProvider('unusableResultMillisecondsProvider')]
    public function testUnusableResultMillisecondsAreNull(int|float $milliseconds): void
    {
        $this->assertNull($this->withoutWarnings(static fn () => Duration::fromResultMilliseconds($milliseconds)));
    }

    /**
     * Runs $call with warnings, notices and deprecations turned into ErrorException.
     *
     * @param \Closure(): ?Duration $call
     */
    private function withoutWarnings(\Closure $call): ?Duration
    {
        set_error_handler(static function (int $errno, string $errstr): never {
            throw new \ErrorException($errstr, 0, $errno);
        });

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }
}
