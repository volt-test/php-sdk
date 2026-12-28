<?php

namespace Tests\Scenarios;

use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Records which of its methods ran.
 */
final class RecordingScenario extends Scenario
{
    /** @var list<string> */
    public static array $calls = [];

    public function __construct()
    {
        self::$calls[] = '__construct';
    }

    public function configure(ScenarioConfig $c): void
    {
        self::$calls[] = 'configure';
    }

    public function steps(Steps $s): void
    {
        self::$calls[] = 'steps';
        $s->step('Home')->get('/');
    }
}
