<?php

namespace Tests\Units\Load;

use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Stage;

class StageTest extends TestCase
{
    public function testToArray(): void
    {
        $this->assertSame(['duration' => '5m', 'target' => 100], (new Stage('5m', 100))->toArray());
    }

    public function testZeroTargetIsKept(): void
    {
        $stage = new Stage('30s', 0);

        $this->assertSame(0, $stage->target());
        $this->assertSame(['duration' => '30s', 'target' => 0], $stage->toArray());
    }

    public function testGoDurationFormatIsAccepted(): void
    {
        $this->assertSame(['duration' => '1h30m', 'target' => 5], (new Stage('1h30m', 5))->toArray());
    }

    public function testNegativeTargetThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('stage target must be 0 or more, got -1');

        new Stage('1m', -1);
    }

    public function testZeroDurationThrows(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("stage duration must be a positive duration like '30s' or '5m', got '0s'");

        new Stage('0s', 10);
    }

    public function testInvalidDurationThrows(): void
    {
        $this->expectException(VoltTestException::class);

        new Stage('5x', 10);
    }
}
