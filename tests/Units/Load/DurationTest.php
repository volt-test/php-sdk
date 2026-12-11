<?php

namespace Tests\Units\Load;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Duration;

class DurationTest extends TestCase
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
    public function testPositiveAcceptsPositiveDurations(string $value): void
    {
        $this->expectNotToPerformAssertions();

        Duration::assertPositive('duration', $value);
    }

    #[DataProvider('positiveProvider')]
    #[DataProvider('zeroProvider')]
    public function testNonNegativeAcceptsZeroAndPositiveDurations(string $value): void
    {
        $this->expectNotToPerformAssertions();

        Duration::assertNonNegative('duration', $value);
    }

    #[DataProvider('zeroProvider')]
    #[DataProvider('invalidProvider')]
    public function testPositiveRejectsZeroAndInvalidDurations(string $value): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(
            sprintf("rampUp must be a positive duration like '30s' or '5m', got '%s'", $value)
        );

        Duration::assertPositive('rampUp', $value);
    }

    #[DataProvider('invalidProvider')]
    public function testNonNegativeRejectsInvalidDurations(string $value): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(
            sprintf("stopGrace must be a duration like '0s', '30s' or '5m', got '%s'", $value)
        );

        Duration::assertNonNegative('stopGrace', $value);
    }
}
