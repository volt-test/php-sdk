<?php

declare(strict_types=1);

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Threshold;

/**
 * A strict_types file gets PHP's TypeError for a value of the wrong type, before any SDK check.
 */
class ThresholdStrictTypesTest extends TestCase
{
    public function testAnIntRateIsATypeError(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('VoltTest\Threshold::errorRate(): Argument #1 ($below) must be of type ?string, int given');

        // @phpstan-ignore argument.type
        Threshold::errorRate(below: 1);
    }

    public function testAFloatCountIsATypeError(): void
    {
        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('VoltTest\Threshold::requests(): Argument #3 ($above) must be of type ?int, float given');

        // @phpstan-ignore argument.type
        Threshold::requests(above: 1.5);
    }
}
