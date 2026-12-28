<?php

namespace Tests\Scenarios;

use VoltTest\Data\Csv;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Sets its own name and a weight, reads the users.csv next to it and sends ${env.TOKEN}.
 */
final class MemberScenario extends Scenario
{
    public function configure(ScenarioConfig $c): void
    {
        $c->name('Member of the shop')->weight(40)->thinkTime('10ms')->data(Csv::file('users.csv'));
    }

    public function steps(Steps $s): void
    {
        $s->step('Buy')->get('/buy?email=${email}&token=${env.TOKEN}')->checkStatus(200);
    }
}
