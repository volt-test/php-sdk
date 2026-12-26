<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Its constructor needs an argument, so it can only be passed as an object.
 */
final class RegionScenario extends Scenario
{
    public function __construct(private readonly string $region, private readonly ?int $weight = null)
    {
    }

    public function configure(ScenarioConfig $c): void
    {
        $c->name('Region ' . $this->region);
        if ($this->weight !== null) {
            $c->weight($this->weight);
        }
    }

    public function steps(Steps $s): void
    {
        $s->step('Home')->get('/' . $this->region);
    }
}
