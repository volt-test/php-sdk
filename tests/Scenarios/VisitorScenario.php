<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\Steps;

final class VisitorScenario extends Scenario
{
    public function steps(Steps $s): void
    {
        $s->step('Home')->get('/')->checkStatus(200);
    }
}
