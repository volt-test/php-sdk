<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\Steps;

final class PrivateScenario extends Scenario
{
    private function __construct()
    {
    }

    public static function create(): self
    {
        return new self();
    }

    public function steps(Steps $s): void
    {
        $s->step('Home')->get('/');
    }
}
