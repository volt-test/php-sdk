<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Sets an error limit of its own, which belongs to the scenario and not to the test.
 */
final class LimitedScenario extends Scenario
{
    public function configure(ScenarioConfig $c): void
    {
        $c->thresholds(['error_rate < 5%']);
    }

    public function steps(Steps $s): void
    {
        $s->step('Home')->get('/');
    }
}
