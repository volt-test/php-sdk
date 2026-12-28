<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

final class CleanupScenario extends Scenario
{
    public function configure(ScenarioConfig $c): void
    {
        $c->teardown();
    }

    public function steps(Steps $s): void
    {
        $s->step('Delete')->delete('/products/1');
    }
}
