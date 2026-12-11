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
