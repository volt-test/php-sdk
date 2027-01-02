<?php

// The practice app in Examples/ with one change, the one that PRACTICE_APP_CHANGE names. For the
// requests it is about, it changes what the app gets. The practice app then gives all the answers.

$changes = [
    'the bestsellers answer 500' => ['GET /bestsellers', static function (): void {
        $_SERVER['REQUEST_URI'] = '/broken';
    }],
    'the offers answer 500' => ['GET /offers', static function (): void {
        $_SERVER['REQUEST_URI'] = '/broken';
    }],
    'the home page answers 500' => ['GET /', static function (): void {
        $_SERVER['REQUEST_URI'] = '/broken';
    }],
    'the home page needs 800 ms' => ['GET /', static function (): void {
        $_GET['wait'] = '800';
    }],
    'the login leads back to the form' => ['POST /login', static function (): void {
        $_POST['password'] = 'wrong';
    }],
    'the app forgets who is logged in' => ['GET /account', static function (): void {
        // The page after the login is still right. PHP saves the session after this function.
        register_shutdown_function(static function (): void {
            unset($_SESSION['user']);
        });
    }],
    'each account can log in only once' => ['POST */login', static function (): void {
        $login = $_POST ?: (array) json_decode((string) file_get_contents('php://input'), true);
        $file = sys_get_temp_dir() . '/' . (is_string($login['email'] ?? null) ? $login['email'] : 'nobody');
        if (is_file($file)) {
            $_POST = ['password' => 'wrong'] + $login;
        }
        touch($file);
    }],
    'the login answers 500' => ['POST /api/login', static function (): void {
        $_SERVER['REQUEST_URI'] = '/broken';
    }],
    'the app refuses the token' => ['GET /api/account', static function (): void {
        unset($_SERVER['HTTP_AUTHORIZATION']);
    }],
    'the app keeps no sessions' => ['* /contact', static function (): void {
        $_COOKIE = [];
    }],
    'the app sends the visitor back to the form' => ['POST /contact', static function (): void {
        $_POST['message'] = '';
    }],
    'every answer is the first product' => ['GET /api/products/*', static function (): void {
        $_SERVER['REQUEST_URI'] = '/api/products/1';
    }],
    'the app reads the same id from every order' => ['POST /api/orders', static function (): void {
        $_POST = ['id' => 'order-1'];
    }],
    '5% of the answers are a 500' => ['GET /offers', static function (): void {
        $file = sys_get_temp_dir() . '/offers.txt';
        file_put_contents($file, 'x', FILE_APPEND);
        if (filesize($file) % 20 === 0) {
            $_SERVER['REQUEST_URI'] = '/broken';
        }
    }],
    'every answer needs 600 ms' => ['GET /offers', static function (): void {
        $_GET['wait'] = '600';
    }],
];

$name = (string) getenv('PRACTICE_APP_CHANGE');
if (! isset($changes[$name])) {
    http_response_code(500);
    exit("No change has the name: {$name}");
}

[$requests, $change] = $changes[$name];
$method = is_string($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '';
$uri = is_string($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
if (fnmatch($requests, $method . ' ' . strtok($uri, '?'))) {
    $change();
}

require __DIR__ . '/../../Examples/practice-app.php';
