<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Adds the steps the closure it is given adds.
 */
final class ClosureScenario extends Scenario
{
    /**
     * @param \Closure(Steps): mixed $steps
     */
    public function __construct(private readonly \Closure $steps, private readonly string $name = 'S')
    {
    }

    public function configure(ScenarioConfig $c): void
    {
        $c->name($this->name)->thinkTime('10ms');
    }

    public function steps(Steps $s): void
    {
        ($this->steps)($s);
    }
}
