<?php

namespace Tests\Scenarios\Shared;

use VoltTest\SharedSteps;
use VoltTest\Steps;

enum EnumSteps: string implements SharedSteps
{
    case Home = '/';

    public function steps(Steps $s): void
    {
        $s->step($this->name)->get($this->value);
    }
}
