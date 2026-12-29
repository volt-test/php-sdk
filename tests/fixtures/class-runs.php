<?php

// Runs scenario classes on their own, as a user script does, one iteration each.
// Usage: php class-runs.php <autoload.php> <target url>
// VOLTTEST_BINARY names the engine. Anything on stdout or stderr is what run() printed.

namespace App\LoadTests {
    use VoltTest\Scenario;
    use VoltTest\Steps;

    require is_array($_SERVER['argv'] ?? null) && is_string($_SERVER['argv'][1] ?? null) ? $_SERVER['argv'][1] : '';

    final class BuyerScenario extends Scenario
    {
        public function steps(Steps $s): void
        {
            $s->step('Home')->get('/');
        }
    }
}

namespace {
    use App\LoadTests\BuyerScenario;
    use VoltTest\Load\Load;
    use VoltTest\Scenario;
    use VoltTest\ScenarioConfig;
    use VoltTest\Steps;

    final class VisitorScenario extends Scenario
    {
        public function steps(Steps $s): void
        {
            $s->step('Home')->get('/');
        }
    }

    $anonymous = new class () extends Scenario {
        public function configure(ScenarioConfig $c): void
        {
            $c->name('Night shift');
        }

        public function steps(Steps $s): void
        {
            $s->step('Home')->get('/');
        }
    };

    $target = is_array($_SERVER['argv'] ?? null) && is_string($_SERVER['argv'][2] ?? null) ? $_SERVER['argv'][2] : '';
    $load = Load::constant(virtualUsers: 1);
    foreach ([BuyerScenario::class, VisitorScenario::class, $anonymous::class] as $class) {
        $class::run(target: $target, load: $load);
    }
    BuyerScenario::run(target: $target, load: $load, printResult: false);
}
