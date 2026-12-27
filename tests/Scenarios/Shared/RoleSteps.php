<?php

namespace Tests\Scenarios\Shared;

use VoltTest\SharedSteps;
use VoltTest\Steps;

/**
 * Its constructor needs an argument, so it can only be included as an object.
 */
final class RoleSteps implements SharedSteps
{
    public function __construct(private readonly string $role)
    {
    }

    public function steps(Steps $s): void
    {
        $s->step('Login')->get('/login/' . $this->role);
    }
}
