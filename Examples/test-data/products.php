<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Data\Csv;
use VoltTest\Load\Load;
use VoltTest\OnFail;
use VoltTest\VoltTest;

$test = VoltTest::create('Products')
    ->target('http://127.0.0.1:8000') // the address of your app
    ->load(Load::constant(virtualUsers: 5, duration: '10s'));

$test->scenario('Visitor')
    ->data(Csv::file(__DIR__ . '/products.csv'))
    ->thinkTime('1s')
    ->step('Product')
    ->get('/api/products/${id}')
    ->checkStatus(200)
    ->assert('json("title") == title', name: 'is the right product', onFail: OnFail::Fail);

$result = $test->run();

exit($result->passed() ? 0 : 1);
