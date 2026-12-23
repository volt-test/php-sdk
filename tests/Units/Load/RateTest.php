<?php

namespace Tests\Units\Load;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Load\Rate;

class RateTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Turns a PHP 8.5 float-to-int warning into a failure.
        ErrorHandler::register();
    }

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testEveryArgumentInTheDefinitionsKeyOrder(): void
    {
        $load = Load::rate(rate: 500, duration: '5m', preallocatedVirtualUsers: 200, maxVirtualUsers: 1000, timeUnit: '1m', stopGrace: '10s');

        $this->assertInstanceOf(Rate::class, $load);
        $this->assertSame('rate', $load->type());
        $this->assertSame([
            'rate' => 500,
            'time_unit' => '1m',
            'duration' => '5m',
            'preallocated_virtual_users' => 200,
            'max_virtual_users' => 1000,
            'stop_grace' => '10s',
        ], $load->toArray());
    }

    public function testOnlyTheRequiredArguments(): void
    {
        $this->assertSame(
            ['rate' => 5, 'duration' => '30s', 'preallocated_virtual_users' => 1],
            Load::rate(rate: 5, duration: '30s', preallocatedVirtualUsers: 1)->toArray()
        );
    }

    public function testPositionalArgumentsFollowTheDocumentedOrder(): void
    {
        $this->assertSame(
            Load::rate(rate: 5, duration: '30s', preallocatedVirtualUsers: 2, maxVirtualUsers: 4, timeUnit: '1m', stopGrace: '0s')->toArray(),
            Load::rate(5, '30s', 2, 4, '1m', '0s')->toArray()
        );
    }

    public function testDurationObjectsAreEmittedAsGoStrings(): void
    {
        $this->assertSame(
            ['rate' => 5, 'time_unit' => '1m', 'duration' => '1h2m', 'preallocated_virtual_users' => 1, 'stop_grace' => '1s500ms'],
            Load::rate(rate: 5, duration: Duration::of(hours: 1, minutes: 2), preallocatedVirtualUsers: 1, timeUnit: Duration::minutes(1), stopGrace: Duration::milliseconds(1500))->toArray()
        );
    }

    public function testMaxEqualToPreallocatedIsKept(): void
    {
        $this->assertSame(3, Load::rate(rate: 1, duration: '1s', preallocatedVirtualUsers: 3, maxVirtualUsers: 3)->toArray()['max_virtual_users'] ?? null);
    }

    // --- rps ---

    public function testRpsEmitsExactlyWhatRateWithAOneSecondTimeUnitEmits(): void
    {
        $rps = Load::rate(rps: 50, duration: '1m', preallocatedVirtualUsers: 10, maxVirtualUsers: 20, stopGrace: '5s');
        $rate = Load::rate(rate: 50, timeUnit: '1s', duration: '1m', preallocatedVirtualUsers: 10, maxVirtualUsers: 20, stopGrace: '5s');

        $this->assertSame($rate->toArray(), $rps->toArray());
        $this->assertSame('1s', $rps->toArray()['time_unit'] ?? null, 'rps writes time_unit out');
    }

    /**
     * @return array<string, array{\Closure(): Rate}>
     */
    public static function rpsMixedWithRate(): array
    {
        return [
            'rps and rate' => [static fn (): Rate => Load::rate(rate: 5, duration: '1s', preallocatedVirtualUsers: 1, rps: 5)],
            'rps and timeUnit' => [static fn (): Rate => Load::rate(duration: '1s', preallocatedVirtualUsers: 1, timeUnit: '1m', rps: 5)],
            'rps and a one-second timeUnit' => [static fn (): Rate => Load::rate(duration: '1s', preallocatedVirtualUsers: 1, timeUnit: '1s', rps: 5)],
            'rps, rate and timeUnit' => [static fn (): Rate => Load::rate(rate: 5, duration: '1s', preallocatedVirtualUsers: 1, timeUnit: '1s', rps: 5)],
        ];
    }

    /**
     * @param \Closure(): Rate $build
     */
    #[DataProvider('rpsMixedWithRate')]
    public function testRpsWithRateOrTimeUnitIsRefused(\Closure $build): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::rate() takes rps alone, or rate with an optional timeUnit: rps: N is short for rate: N, timeUnit: '1s'");

        $build();
    }

    public function testNeitherRateNorRpsIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::rate() needs rate, the iterations started per timeUnit, or rps, the iterations started per second');

        Load::rate(duration: '1s', preallocatedVirtualUsers: 1);
    }

    public function testTimeUnitWithoutRateIsRefusedAsMissingRate(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::rate() needs rate');

        Load::rate(duration: '1s', preallocatedVirtualUsers: 1, timeUnit: '1m');
    }

    public function testMissingDurationIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::rate() needs duration, how long the load runs, such as '5m'");

        Load::rate(rate: 5, preallocatedVirtualUsers: 1);
    }

    public function testMissingPreallocatedVirtualUsersIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::rate() needs preallocatedVirtualUsers, the virtual users started before the load begins (at least 1)');

        Load::rate(rate: 5, duration: '1s');
    }

    public function testTheDocblockSaysARateCountsIterationsNotRequests(): void
    {
        $doc = (string) (new \ReflectionMethod(Load::class, 'rate'))->getDocComment();

        $this->assertStringContainsString('A rate counts iterations of a scenario started per time unit, not requests', $doc);
        $this->assertStringContainsString('it is not the rps throughput metric of thresholds', $doc);
    }

    // --- numeric guards ---

    /**
     * The step's float and int cases: [value, the int emitted or null when refused, message part].
     *
     * @return array<string, array{int|float, ?int, string}>
     */
    public static function rateValues(): array
    {
        return [
            'float 0.5' => [0.5, null, 'must be a whole number of iterations per time unit, got a fraction'],
            'float 2.5' => [2.5, null, 'must be a whole number of iterations per time unit, got a fraction'],
            'INF' => [INF, null, 'must be a finite whole number, got INF or NAN'],
            '-INF' => [-INF, null, 'must be a finite whole number, got INF or NAN'],
            'NAN' => [NAN, null, 'must be a finite whole number, got INF or NAN'],
            '2.0**63' => [2.0 ** 63, null, 'must be below 2^63'],
            '1e300' => [1e300, null, 'must be below 2^63'],
            'int -1' => [-1, null, 'must be at least 1, got -1'],
            'float -1.0' => [-1.0, null, 'must be at least 1, got a negative number'],
            'int 0' => [0, null, 'must be at least 1, got 0'],
            'float 0.0' => [0.0, null, 'must be at least 1, got 0'],
            'float 1.0' => [1.0, 1, ''],
            'int 1' => [1, 1, ''],
            'PHP_INT_MAX' => [PHP_INT_MAX, PHP_INT_MAX, ''],
            'largest float below 2^63' => [9223372036854774784.0, 9223372036854774784, ''],
        ];
    }

    #[DataProvider('rateValues')]
    public function testRateGuard(int|float $value, ?int $emitted, string $message): void
    {
        $this->assertGuard(static fn (): Rate => Load::rate(rate: $value, duration: '1s', preallocatedVirtualUsers: 1), $emitted, 'Load::rate() rate ', $message);
    }

    #[DataProvider('rateValues')]
    public function testRpsGuard(int|float $value, ?int $emitted, string $message): void
    {
        $this->assertGuard(static fn (): Rate => Load::rate(rps: $value, duration: '1s', preallocatedVirtualUsers: 1), $emitted, 'Load::rate() rps ', $message);
    }

    public function testFractionMessageSuggestsALongerTimeUnitWithoutEchoingTheValue(): void
    {
        try {
            Load::rate(rate: 0.123456789, duration: '1s', preallocatedVirtualUsers: 1);
            $this->fail('A fractional rate was accepted');
        } catch (VoltTestException $e) {
            $this->assertStringContainsString("use a longer timeUnit, such as rate: 30, timeUnit: '1m'", $e->getMessage());
            $this->assertStringNotContainsString('123456789', $e->getMessage());
        }
    }

    // --- virtual users and durations ---

    public function testZeroPreallocatedVirtualUsersIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::rate() preallocatedVirtualUsers must be at least 1, got 0');

        Load::rate(rate: 1, duration: '1s', preallocatedVirtualUsers: 0);
    }

    public function testZeroMaxVirtualUsersIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::rate() maxVirtualUsers must be at least preallocatedVirtualUsers (1), got 0; leave it out to use preallocatedVirtualUsers');

        Load::rate(rate: 1, duration: '1s', preallocatedVirtualUsers: 1, maxVirtualUsers: 0);
    }

    public function testMaxBelowPreallocatedIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::rate() maxVirtualUsers must be at least preallocatedVirtualUsers (5), got 4');

        Load::rate(rate: 1, duration: '1s', preallocatedVirtualUsers: 5, maxVirtualUsers: 4);
    }

    public function testZeroDurationIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::rate() duration must be a positive duration like '30s' or '5m', got '0s'");

        Load::rate(rate: 1, duration: '0s', preallocatedVirtualUsers: 1);
    }

    public function testZeroTimeUnitIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::rate() timeUnit must be a positive duration like '30s' or '5m', got '0'");

        Load::rate(rate: 1, duration: '1s', preallocatedVirtualUsers: 1, timeUnit: '0');
    }

    public function testNegativeStopGraceIsRefusedAndZeroIsKept(): void
    {
        $this->assertSame('0s', Load::rate(rate: 1, duration: '1s', preallocatedVirtualUsers: 1, stopGrace: '0s')->toArray()['stop_grace'] ?? null);

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::rate() stopGrace must be a duration like '0s', '30s' or '5m', got '-1s'");

        Load::rate(rate: 1, duration: '1s', preallocatedVirtualUsers: 1, stopGrace: '-1s');
    }

    /**
     * @param \Closure(): Rate $build
     */
    private function assertGuard(\Closure $build, ?int $emitted, string $field, string $message): void
    {
        if ($emitted !== null) {
            $rate = $build()->toArray()['rate'];
            $this->assertSame($emitted, $rate);
            $this->assertSame('{"rate":' . $emitted . '}', json_encode(['rate' => $rate]), 'an int, so json_encode() writes no .0');

            return;
        }

        try {
            $build();
            $this->fail('The value was accepted');
        } catch (VoltTestException $e) {
            $this->assertSame($field . $message, substr($e->getMessage(), 0, strlen($field . $message)));
        }
    }
}
