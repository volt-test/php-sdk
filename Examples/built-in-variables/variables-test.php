<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Orders')
    ->target('http://127.0.0.1:8000') // the address of your app
    ->load(Load::constant(virtualUsers: 5, duration: '10s'));

$test->scenario('Customer')
    ->thinkTime('1s')
    ->step('Place order')
    ->post('/api/orders')
    ->json([
        'id' => '${uuid}',
        'email' => '${fake.email}',
        'quantity' => '${random_int(1,3)}',
    ])
    ->checkStatus(201);

$result = $test->run();

exit($result->passed() ? 0 : 1);
