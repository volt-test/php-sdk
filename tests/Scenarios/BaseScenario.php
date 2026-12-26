<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Abstract, so it can't be passed itself. Its subclasses are named 'Out' and take a weight.
 */
abstract class BaseScenario extends Scenario
{
    public function __construct(private readonly ?int $weight = null)
    {
    }

    abstract protected function settings(ScenarioConfig $c): void;

    public function configure(ScenarioConfig $c): void
    {
        $this->settings($c->name('Out'));
        if ($this->weight !== null) {
            $c->weight($this->weight);
        }
    }

    public function steps(Steps $s): void
    {
        $s->step('Home')->get('/');
    }
}
