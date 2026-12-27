<?php

namespace Tests\Scenarios\Shared;

use VoltTest\SharedSteps;
use VoltTest\Steps;

final class PrivateSteps implements SharedSteps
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
