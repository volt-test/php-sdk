<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\Steps;

final class FailingScenario extends Scenario
{
    public function __construct()
    {
        throw new \DomainException('no shop is configured');
    }

    public function steps(Steps $s): void
    {
    }
}
