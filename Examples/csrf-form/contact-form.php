<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\OnFail;
use VoltTest\Steps;
use VoltTest\VoltTest;

$test = VoltTest::create('Contact form')
    ->target('http://127.0.0.1:8000') // the address of your app
    ->load(Load::constant(virtualUsers: 5, duration: '10s'))
    ->thresholds(['p95 < 500ms']);

$test->scenario('Visitor')
    ->thinkTime('1s')
    ->steps(function (Steps $s) {
        $s->step('Open the form')
            ->get('/contact')
            ->checkStatus(200)
            ->extractHtml(
                'token',
                'input[name=_token]',
                attribute: 'value',
                required: true,
            );

        $s->step('Send the form')
            ->post('/contact')
            ->form(['_token' => '${token}', 'message' => 'Hello'])
            ->checkStatus(200)
            // A refused form can lead back to the form page, which answers 200 too.
            ->checkBodyContains('Thank you', onFail: OnFail::Fail);
    });

$result = $test->run();

exit($result->passed() ? 0 : 1);
