<?php

namespace Tests\Units\Load;

use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Load\Stages;

class StagesTest extends TestCase
{
    private const EMPTY_MESSAGE = 'Load::stages() needs at least one rampTo() or hold() step. '
        . 'rampTo() and hold() return a new object, so use the value they return.';

    public function testIssueExample(): void
    {
        $load = Load::stages(initialVirtualUsers: 10, rampDownGrace: '30s')
            ->rampTo(50, over: '1m')
            ->hold('3m')
            ->rampTo(200, over: '2m')
            ->rampTo(0, over: '30s');

        $this->assertInstanceOf(Stages::class, $load);
        $this->assertSame([
            'stages' => [
                ['duration' => '1m', 'target' => 50],
                ['duration' => '3m', 'target' => 50],
                ['duration' => '2m', 'target' => 200],
                ['duration' => '30s', 'target' => 0],
            ],
            'initial_virtual_users' => 10,
            'ramp_down_grace' => '30s',
        ], $load->toArray());
        $this->assertNoVusKey($load->toArray());
    }

    public function testAllArguments(): void
    {
        $load = Load::stages(initialVirtualUsers: 5, rampDownGrace: '10s', stopGrace: '1m')->rampTo(20, over: '1m');

        $this->assertSame([
            'stages' => [['duration' => '1m', 'target' => 20]],
            'initial_virtual_users' => 5,
            'ramp_down_grace' => '10s',
            'stop_grace' => '1m',
        ], $load->toArray());
        $this->assertNoVusKey($load->toArray());
    }

    public function testDurationObjectsAreEmittedAsGoStrings(): void
    {
        $load = Load::stages(rampDownGrace: Duration::of(minutes: 90), stopGrace: Duration::of())
            ->rampTo(50, over: Duration::of(hours: 1, minutes: 2))
            ->hold(Duration::milliseconds(1500));

        $this->assertSame([
            'stages' => [
                ['duration' => '1h2m', 'target' => 50],
                ['duration' => '1s500ms', 'target' => 50],
            ],
            'ramp_down_grace' => '1h30m',
            'stop_grace' => '0s',
        ], $load->toArray());
    }

    public function testStringsAreEmittedUnchanged(): void
    {
        $load = Load::stages(rampDownGrace: '90s', stopGrace: '1.5m')->rampTo(5, over: '90s')->hold('1.5m');

        $this->assertSame([
            'stages' => [
                ['duration' => '90s', 'target' => 5],
                ['duration' => '1.5m', 'target' => 5],
            ],
            'ramp_down_grace' => '90s',
            'stop_grace' => '1.5m',
        ], $load->toArray());
    }

    public function testZeroDurationObjectInRampToFailsExactlyLikeTheZeroString(): void
    {
        $this->assertSame(
            $this->messageOf(static fn () => Load::stages()->rampTo(10, over: '0s')),
            $this->messageOf(static fn () => Load::stages()->rampTo(10, over: Duration::seconds(0)))
        );
    }

    public function testZeroDurationObjectInHoldFailsExactlyLikeTheZeroString(): void
    {
        $this->assertSame(
            $this->messageOf(static fn () => Load::stages()->hold('0s')),
            $this->messageOf(static fn () => Load::stages()->hold(Duration::of()))
        );
    }

    public function testHoldBeforeAnyStepUsesEngineDefaultOfOne(): void
    {
        $this->assertSame(
            ['stages' => [['duration' => '1m', 'target' => 1]]],
            Load::stages()->hold('1m')->toArray()
        );
    }

    public function testZeroInitialVirtualUsersIsHeldAndEmitted(): void
    {
        $this->assertSame(
            ['stages' => [['duration' => '1m', 'target' => 0]], 'initial_virtual_users' => 0],
            Load::stages(initialVirtualUsers: 0)->hold('1m')->toArray()
        );
    }

    public function testHoldBeforeAnyStepUsesInitialVirtualUsers(): void
    {
        $this->assertSame(
            ['stages' => [['duration' => '1m', 'target' => 10]], 'initial_virtual_users' => 10],
            Load::stages(initialVirtualUsers: 10)->hold('1m')->toArray()
        );
    }

    public function testHoldAfterRampToZeroKeepsZero(): void
    {
        $this->assertSame(
            ['stages' => [['duration' => '1m', 'target' => 0], ['duration' => '2m', 'target' => 0]]],
            Load::stages()->rampTo(0, over: '1m')->hold('2m')->toArray()
        );
    }

    public function testStepsReturnANewObjectAndLeaveTheOriginalUnchanged(): void
    {
        $a = Load::stages();
        $b = $a->rampTo(5, over: '1m');
        $c = $b->hold('2m');

        $this->assertNotSame($a, $b);
        $this->assertNotSame($b, $c);
        $this->assertFalse($a->hasSteps());
        $this->assertSame(['stages' => [['duration' => '1m', 'target' => 5]]], $b->toArray());
        $this->assertCount(2, $c->toArray()['stages']);

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(self::EMPTY_MESSAGE);
        $a->toArray();
    }

    public function testHasSteps(): void
    {
        $this->assertFalse(Load::stages(initialVirtualUsers: 3)->hasSteps());
        $this->assertTrue(Load::stages()->hold('1m')->hasSteps());
    }

    public function testNoStepsThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(self::EMPTY_MESSAGE);

        Load::stages()->toArray();
    }

    public function testNegativeInitialVirtualUsersThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::stages() initialVirtualUsers must be 0 or more, got -1');

        Load::stages(initialVirtualUsers: -1);
    }

    public function testNegativeRampDownGraceThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::stages() rampDownGrace must be a duration like '0s', '30s' or '5m', got '-1s'");

        Load::stages(rampDownGrace: '-1s');
    }

    public function testNegativeStopGraceThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("Load::stages() stopGrace must be a duration like '0s', '30s' or '5m', got '-1s'");

        Load::stages(stopGrace: '-1s');
    }

    public function testZeroGracesAreKept(): void
    {
        $this->assertSame(
            ['stages' => [['duration' => '1m', 'target' => 1]], 'ramp_down_grace' => '0s', 'stop_grace' => '0'],
            Load::stages(rampDownGrace: '0s', stopGrace: '0')->hold('1m')->toArray()
        );
    }

    public function testRampToNegativeVirtualUsersThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('rampTo() virtualUsers must be 0 or more, got -1');

        Load::stages()->rampTo(-1, over: '1m');
    }

    public function testRampToZeroOverThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("rampTo() over must be a positive duration like '30s' or '5m', got '0s'");

        Load::stages()->rampTo(10, over: '0s');
    }

    public function testHoldZeroDurationThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("hold() duration must be a positive duration like '30s' or '5m', got '0s'");

        Load::stages()->hold('0s');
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

    /**
     * Fails when any key, at any depth, contains "vus". The SDK uses JSON names, never k6 names.
     *
     * @param array<array-key, mixed> $data
     */
    private function assertNoVusKey(array $data, string $path = ''): void
    {
        foreach ($data as $key => $value) {
            $this->assertStringNotContainsString('vus', (string) $key, "Key {$path}{$key} contains 'vus'");
            if (is_array($value)) {
                $this->assertNoVusKey($value, "{$path}{$key}.");
            }
        }
    }
}
