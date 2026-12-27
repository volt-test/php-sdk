<?php

namespace Tests\Scenarios;

use VoltTest\Data\Csv;
use VoltTest\Data\Data;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Reads users.csv, unless it is given other data. A class in another folder extends it.
 */
class ShopperScenario extends Scenario
{
    public function __construct(private readonly ?Data $data = null)
    {
    }

    public function configure(ScenarioConfig $c): void
    {
        $c->thinkTime('10ms')->data($this->data ?? Csv::file('users.csv'));
    }

    public function steps(Steps $s): void
    {
        $s->step('Buy')->get('/buy?email=${email}')->checkStatus(200);
    }
}
