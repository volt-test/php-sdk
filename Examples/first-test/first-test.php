<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('First test')
    ->target('http://127.0.0.1:8000') // the address of your app
    ->load(Load::constant(virtualUsers: 5, duration: '10s'))
    ->thresholds(['p95 < 500ms']);

$test->scenario('Visitor')
    ->thinkTime('1s')
    ->step('Home page')
    ->get('/')
    ->checkStatus(200);

$result = $test->run();

exit($result->passed() ? 0 : 1);
