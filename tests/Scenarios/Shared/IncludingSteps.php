<?php

namespace Tests\Scenarios\Shared;

use VoltTest\SharedSteps;
use VoltTest\Steps;

/**
 * Includes what it is given, or itself when it is given nothing, and then adds a step.
 */
final class IncludingSteps implements SharedSteps
{
    public function __construct(private readonly ?SharedSteps $next = null, private readonly ?string $prefix = null)
    {
    }

    public function steps(Steps $s): void
    {
        $s->include($this->next ?? self::class, prefix: $this->prefix);
        $s->step('Last')->get('/last');
    }
}
