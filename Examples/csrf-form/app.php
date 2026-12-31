<?php

// A tiny app to practise on. Start it with: php -S 127.0.0.1:8000 app.php
session_start();
$_SESSION['token'] ??= bin2hex(random_bytes(16));
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/contact' && $_SERVER['REQUEST_METHOD'] === 'GET') {
    echo '<form method="post">
        <input type="hidden" name="_token" value="' . $_SESSION['token'] . '">
        <input name="message">
        <button>Send</button>
    </form>';
} elseif ($path === '/contact') {
    if (hash_equals($_SESSION['token'], $_POST['_token'] ?? '')) {
        header('Location: /thank-you');
    } else {
        http_response_code(419);
        echo 'Page expired';
    }
} elseif ($path === '/thank-you') {
    echo '<h1>Thank you for your message</h1>';
} else {
    http_response_code(404);
    echo 'Not found';
}
