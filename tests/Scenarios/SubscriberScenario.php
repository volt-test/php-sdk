<?php

namespace Tests\Scenarios;

use Tests\Scenarios\Shared\ReadsUsers;
use VoltTest\Scenario;
use VoltTest\Steps;

final class SubscriberScenario extends Scenario
{
    use ReadsUsers;

    public function steps(Steps $s): void
    {
        $s->step('Subscribe')->get('/subscribe?email=${email}');
    }
}
