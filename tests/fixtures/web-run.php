<?php

// Router script for `php -S`: /run runs a test on the fake engine inside a web request and answers
// with its verdict. Every other path answers as fixtures/server.php does.

use Tests\Support\FakeRun;

require __DIR__ . '/../../vendor/autoload.php';

if (($_SERVER['REQUEST_URI'] ?? null) !== '/run') {
    echo '{"status":"ok"}';

    return;
}

// As apps do that call console commands in a web request.
define('STDOUT', fopen('php://stdout', 'w'));
echo FakeRun::test('{"passed":false,"status":"completed"}' . "\n")->run()->passed() ? 'Passed' : 'Failed';
