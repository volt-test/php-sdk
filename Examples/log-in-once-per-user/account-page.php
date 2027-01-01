<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Data\Csv;
use VoltTest\Load\Load;
use VoltTest\OnFail;
use VoltTest\Steps;
use VoltTest\VoltTest;

$app = 'http://127.0.0.1:8000'; // the address of your app
$page = '/account';             // the page that opens after the login

$test = VoltTest::create('Account page')
    ->target($app)
    ->load(Load::constant(virtualUsers: 5, duration: '10s'));

$test->scenario('Customer')
    ->data(Csv::file(__DIR__ . '/users.csv'))
    ->thinkTime('1s')
    ->steps(function (Steps $s) use ($app, $page) {
        $s->step('Open the login form')
            ->get('/login')
            ->checkStatus(200)
            ->extractHtml(
                'token',
                'input[name=_token]',
                attribute: 'value',
                required: true,
            )
            ->oncePerVu();

        $s->step('Log in')
            ->post('/login')
            ->form([
                '_token' => '${token}',
                'email' => '${email}',
                'password' => '${password}',
            ])
            ->checkStatus(200)
            ->checkFinalUrl($app . $page, onFail: OnFail::Fail)
            ->oncePerVu();

        $s->step('Account')
            ->get($page)
            ->checkStatus(200)
            ->checkFinalUrl($app . $page, onFail: OnFail::Fail)
            ->thresholds(['p95 < 500ms']);
    });

$result = $test->run();

exit($result->passed() ? 0 : 1);
