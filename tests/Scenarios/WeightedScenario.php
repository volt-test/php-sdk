<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

final class WeightedScenario extends Scenario
{
    public function configure(ScenarioConfig $c): void
    {
        $c->weight(40);
    }

    public function steps(Steps $s): void
    {
        $s->step('Home')->get('/');
    }
}
