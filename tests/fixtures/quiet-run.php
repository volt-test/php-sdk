<?php

// Runs a passing and a threshold-failing test on an installed engine, as a user script would.
// Usage: php quiet-run.php <autoload.php> <engine binary> <target url>
// Anything on stdout or stderr is what run() printed.

use VoltTest\Engine;
use VoltTest\Load\Load;
use VoltTest\Result\Result;
use VoltTest\VoltTest;

$argv = is_array($_SERVER['argv'] ?? null) ? array_map(static fn (mixed $a): string => is_string($a) ? $a : '', $_SERVER['argv']) : [];
[, $autoload, $engine, $url] = $argv + ['', '', '', ''];
require $autoload;

foreach ([[], ['p95 < 1us']] as $i => $thresholds) {
    $test = VoltTest::create('Quiet')->engine(Engine::at($engine))->thresholds($thresholds);
    $test->load(Load::constant(virtualUsers: 1, duration: '1s'));
    $test->scenario('Browse')->step('Home')->get($url)->thinkTime('20ms');

    $result = $test->run();
    if (! $result instanceof Result || $result->passed() !== ($i === 0)) {
        exit(3);
    }
}
