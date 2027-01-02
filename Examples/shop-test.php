<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Shop')
    ->target('http://127.0.0.1:8000') // the address of your app
    ->load(Load::constant(virtualUsers: 5, duration: '10s', rampUp: '1s'))
    ->thresholds(['p95 < 300ms']);

$visitor = $test->scenario('Visitor')->thinkTime('1s');
$visitor->step('Bestsellers')->get('/bestsellers')->checkStatus(200);
$visitor->step('Offers')->get('/offers')->checkStatus(200);

$result = $test->run();

exit($result->passed() ? 0 : 1);
