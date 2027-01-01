<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Offers')
    ->target('http://127.0.0.1:8000') // the address of your app
    ->load(Load::constant(virtualUsers: 5, duration: '10s'))
    ->expectedStatuses([200])
    ->thresholds(['error_rate < 1%', 'p95 < 500ms']);

// No checkStatus() here: one failure of it makes the result Failed, whatever the limits say.
$test->scenario('Visitor')
    ->thinkTime('50ms')
    ->step('Offers')
    ->get('/offers');

$result = $test->run();

exit($result->passed() ? 0 : 1);
