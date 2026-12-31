<?php

// A tiny app to practise on. Start it with: php -S 127.0.0.1:8000 app.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/') {
    echo '<h1>Welcome to the shop</h1>';
} elseif ($path === '/broken') {
    http_response_code(500);
    echo 'Something went wrong';
} else {
    http_response_code(404);
    echo 'Not found';
}
