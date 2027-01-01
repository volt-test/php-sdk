<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\Steps;
use VoltTest\Threshold;
use VoltTest\VoltTest;

$test = VoltTest::create('Shop')
    ->target('http://127.0.0.1:8000') // the address of your app
    ->load(Load::constant(virtualUsers: 5, duration: '10s'))
    ->expectedStatuses([200])
    ->thresholds([
        'p95 < 500ms',
        'error_rate < 1%',
        Threshold::rps(atLeast: 4),
    ]);

$test->scenario('Visitor')
    ->thinkTime('1s')
    ->thresholds(['iteration_duration < 3s'])
    ->steps(function (Steps $s) {
        $s->step('Home page')
            ->get('/')
            ->thresholds(['p99 < 1s']);
    });

$result = $test->run();

exit($result->passed() ? 0 : 1);
