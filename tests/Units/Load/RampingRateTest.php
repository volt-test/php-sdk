<?php

namespace Tests\Units\Load;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Load\RampingRate;

class RampingRateTest extends TestCase
{
    private const EMPTY_MESSAGE = 'Load::rampingRate() needs at least one rampTo() or hold() step. '
        . 'rampTo() and hold() return a new object, so use the value they return.';

    private const ZERO_MESSAGE = 'Load::rampingRate() never goes above a rate of 0, so the run would do nothing; rampTo() a rate above 0';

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
        $load = Load::rampingRate(preallocatedVirtualUsers: 50, maxVirtualUsers: 400, timeUnit: '1m', stopGrace: '10s')
            ->rampTo(600, over: '2m')
            ->hold('5m')
            ->rampTo(0, over: '1m');

        $this->assertInstanceOf(RampingRate::class, $load);
        $this->assertSame('ramping_rate', $load->type());
        $this->assertSame([
            'time_unit' => '1m',
            'stages' => [
                ['duration' => '2m', 'target' => 600],
                ['duration' => '5m', 'target' => 600],
                ['duration' => '1m', 'target' => 0],
            ],
            'preallocated_virtual_users' => 50,
            'max_virtual_users' => 400,
            'stop_grace' => '10s',
        ], $load->toArray());
    }

    public function testOnlyTheRequiredArguments(): void
    {
        $this->assertSame(
            ['stages' => [['duration' => '1s', 'target' => 20]], 'preallocated_virtual_users' => 2],
            Load::rampingRate(preallocatedVirtualUsers: 2)->rampTo(20, over: '1s')->toArray()
        );
    }

    public function testDurationObjectsAreEmittedAsGoStrings(): void
    {
        $this->assertSame(
            ['time_unit' => '1m', 'stages' => [['duration' => '1h2m', 'target' => 5], ['duration' => '1s500ms', 'target' => 5]], 'preallocated_virtual_users' => 1, 'stop_grace' => '0s'],
            Load::rampingRate(preallocatedVirtualUsers: 1, timeUnit: Duration::minutes(1), stopGrace: Duration::of())
                ->rampTo(5, over: Duration::of(hours: 1, minutes: 2))
                ->hold(Duration::milliseconds(1500))
                ->toArray()
        );
    }

    public function testHoldBeforeAnyRampToHoldsARateOfZero(): void
    {
        $this->assertSame(
            ['stages' => [['duration' => '30s', 'target' => 0], ['duration' => '1m', 'target' => 10]], 'preallocated_virtual_users' => 1],
            Load::rampingRate(preallocatedVirtualUsers: 1)->hold('30s')->rampTo(10, over: '1m')->toArray()
        );
    }

    public function testTheDocblocksSayTheRateStartsAtZero(): void
    {
        $this->assertStringContainsString('The rate starts at 0, so a hold() before any rampTo() holds a rate of 0', self::docText(Load::class, 'rampingRate'));
        $this->assertStringContainsString('The rate starts at 0, so a hold() before any rampTo() holds a rate of 0', self::docText(RampingRate::class, 'hold'));
    }

    /**
     * @param class-string $class
     */
    private static function docText(string $class, string $method): string
    {
        // One line per sentence, whatever the wrapping.
        return (string) preg_replace('/\s*\n\s*\*\s*/', ' ', (string) (new \ReflectionMethod($class, $method))->getDocComment());
    }

    public function testStepsReturnANewObjectAndLeaveTheOriginalUnchanged(): void
    {
        $a = Load::rampingRate(preallocatedVirtualUsers: 1);
        $b = $a->rampTo(5, over: '1m');
        $c = $b->hold('2m');

        $this->assertNotSame($a, $b);
        $this->assertNotSame($b, $c);
        $this->assertSame([['duration' => '1m', 'target' => 5]], $b->toArray()['stages']);
        $this->assertCount(2, $c->toArray()['stages']);

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(self::EMPTY_MESSAGE);
        $a->toArray();
    }

    public function testNoStepsIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(self::EMPTY_MESSAGE);

        Load::rampingRate(preallocatedVirtualUsers: 1)->toArray();
    }

    public function testEveryRateZeroIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(self::ZERO_MESSAGE);

        Load::rampingRate(preallocatedVirtualUsers: 1)->hold('1m')->rampTo(0, over: '1m')->toArray();
    }

    public function testRampingDownToZeroIsKept(): void
    {
        $this->assertSame(0, Load::rampingRate(preallocatedVirtualUsers: 1)->rampTo(5, over: '1m')->rampTo(0, over: '1m')->toArray()['stages'][1]['target']);
    }

    // --- numeric guards ---

    /**
     * The step's float and int cases: [value, the int emitted or null when refused, message part].
     * 0 is a valid step rate here.
     *
     * @return array<string, array{int|float, ?int, string}>
     */
    public static function rateValues(): array
    {
        return [
            'float 0.5' => [0.5, null, 'must be a whole number of iterations per time unit, got a fraction'],
            'float 2.5' => [2.5, null, 'must be a whole number of iterations per time unit, got a fraction'],
            'INF' => [INF, null, 'must be a finite whole number, got INF or NAN'],
            'NAN' => [NAN, null, 'must be a finite whole number, got INF or NAN'],
            '2.0**63' => [2.0 ** 63, null, 'must be below 2^63'],
            'int -1' => [-1, null, 'must be 0 or more, got -1'],
            'float -0.5' => [-0.5, null, 'must be 0 or more, got a negative number'],
            'int 0' => [0, 0, ''],
            'float -0.0' => [-0.0, 0, ''],
            'float 1.0' => [1.0, 1, ''],
        ];
    }

    #[DataProvider('rateValues')]
    public function testRampToGuard(int|float $value, ?int $emitted, string $message): void
    {
        $build = static fn (): RampingRate => Load::rampingRate(preallocatedVirtualUsers: 1)->rampTo(1, over: '1s')->rampTo($value, over: '1s');
        if ($emitted !== null) {
            $target = $build()->toArray()['stages'][1]['target'];
            $this->assertSame($emitted, $target);
            $this->assertSame('{"target":' . $emitted . '}', json_encode(['target' => $target]));

            return;
        }

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('rampTo() rate ' . $message);
        $build();
    }

    // --- virtual users and durations ---

    public function testZeroPreallocatedVirtualUsersIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::rampingRate() preallocatedVirtualUsers must be at least 1, got 0');

        Load::rampingRate(preallocatedVirtualUsers: 0);
    }

    public function testMaxBelowPreallocatedIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::rampingRate() maxVirtualUsers must be at least preallocatedVirtualUsers (2), got 1');

        Load::rampingRate(preallocatedVirtualUsers: 2, maxVirtualUsers: 1);
    }

    public function testZeroTimeUnitIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::rampingRate() timeUnit must be a positive duration like '30s' or '5m', got '0s'");

        Load::rampingRate(preallocatedVirtualUsers: 1, timeUnit: '0s');
    }

    public function testZeroRampToOverIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("rampTo() over must be a positive duration like '30s' or '5m', got '0s'");

        Load::rampingRate(preallocatedVirtualUsers: 1)->rampTo(5, over: '0s');
    }

    public function testZeroHoldIsRefused(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("hold() duration must be a positive duration like '30s' or '5m', got '0'");

        Load::rampingRate(preallocatedVirtualUsers: 1)->hold('0');
    }
}
