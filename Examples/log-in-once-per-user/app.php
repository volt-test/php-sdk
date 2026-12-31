<?php

// A tiny app to practise on. Start it with: php -S 127.0.0.1:8000 app.php
// It knows the ten users of users.csv.
$users = [];
for ($i = 1; $i <= 10; $i++) {
    $users["user{$i}@example.com"] = "password{$i}";
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');

if ($path === '/api/login') {
    $login = json_decode(file_get_contents('php://input'), true);
    $email = $login['email'] ?? '';
    $password = $login['password'] ?? '';
    if (($users[$email] ?? null) === $password) {
        echo json_encode(['token' => base64_encode($email)]);
    } else {
        http_response_code(401);
        echo json_encode(['error' => 'Wrong email or password']);
    }
} elseif ($path === '/api/account') {
    $token = str_replace('Bearer ', '', $_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $email = base64_decode($token);
    if (isset($users[$email])) {
        echo json_encode(['email' => $email]);
    } else {
        http_response_code(401);
        echo json_encode(['error' => 'Please log in']);
    }
} else {
    http_response_code(404);
    echo json_encode(['error' => 'Not found']);
}
