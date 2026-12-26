<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

final class BuyerScenario extends Scenario
{
    public function configure(ScenarioConfig $c): void
    {
        $c->thinkTime('10ms');
    }

    public function steps(Steps $s): void
    {
        $s->step('Home')->get('/')->checkStatus(200);
        $s->step('Cart')->get('/cart')->checkStatus(200);
    }
}
