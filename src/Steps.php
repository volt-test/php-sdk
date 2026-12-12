<?php

namespace VoltTest;

/**
 * Adds steps to a scenario from inside Scenario::steps().
 */
final class Steps
{
    /**
     * @internal
     */
    public function __construct(
        private readonly Scenario $scenario,
    ) {
    }

    /**
     * Adds a step after the scenario's earlier steps.
     *
     * Example: $s->step('Home')->get('https://example.com/')
     */
    public function step(string $name): Step
    {
        return $this->scenario->step($name);
    }
}
