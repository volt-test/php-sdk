<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Data\Csv;
use VoltTest\Load\Load;
use VoltTest\Steps;
use VoltTest\VoltTest;

$test = VoltTest::create('Account page')
    ->target('http://127.0.0.1:8000')
    ->load(Load::constant(virtualUsers: 10, duration: '10s'));

$test->scenario('Customer')
    ->data(Csv::file(__DIR__ . '/users.csv'))
    ->thinkTime('1s')
    ->steps(function (Steps $s) {
        $s->step('Log in')
            ->post('/api/login')
            ->json(['email' => '${email}', 'password' => '${password}'])
            ->checkStatus(200)
            ->extractJson('token', 'token', required: true)
            ->oncePerVu();

        $s->step('Account')
            ->get('/api/account')
            ->bearer('${token}')
            ->checkStatus(200)
            ->thresholds(['p95 < 500ms']);
    });

$result = $test->run();

exit($result->passed() ? 0 : 1);
