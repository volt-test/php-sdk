<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

final class SeedScenario extends Scenario
{
    public function configure(ScenarioConfig $c): void
    {
        $c->runOnce();
    }

    public function steps(Steps $s): void
    {
        $s->step('Create')->post('/products')->json(['name' => 'Lamp']);
    }
}
