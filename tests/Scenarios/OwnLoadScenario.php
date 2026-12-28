<?php

namespace Tests\Scenarios;

use VoltTest\Load\Load;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Sets its own load and, against the rules for such a scenario, a weight.
 */
final class OwnLoadScenario extends Scenario
{
    public function configure(ScenarioConfig $c): void
    {
        $c->name('Nightly')->weight(40)->load(Load::constant(virtualUsers: 2, duration: '1m'))->startAt('5s');
    }

    public function steps(Steps $s): void
    {
        $s->step('Home')->get('/');
    }
}
