<?php

// Router script for `php -S`: /run and /live run a test on the fake engine inside a web request and
// answer with its verdict. /live is a long one. Every other path answers as fixtures/server.php does.

use Tests\Support\FakeRun;
use Tests\Support\LiveRun;

require __DIR__ . '/../../vendor/autoload.php';

$path = $_SERVER['REQUEST_URI'] ?? null;
if ($path !== '/run' && $path !== '/live') {
    echo '{"status":"ok"}';

    return;
}

// As apps do that call console commands in a web request.
define('STDOUT', fopen('php://stdout', 'w'));
define('STDERR', fopen('php://stderr', 'w'));
if ($path === '/live') {
    echo LiveRun::test(60, [['sleep_ms' => 300]])->run()->passed() ? 'Passed' : 'Failed';

    return;
}
echo FakeRun::test('{"passed":false,"status":"completed"}' . "\n")->run()->passed() ? 'Passed' : 'Failed';
