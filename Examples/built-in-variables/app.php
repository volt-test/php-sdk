<?php

// Takes an order and refuses an id it already has.
// Start it with: php -S 127.0.0.1:8000 app.php
$order = json_decode(file_get_contents('php://input'), true);
$id = $order['id'] ?? '';

$file = __DIR__ . '/orders.txt';
$known = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES) : [];

header('Content-Type: application/json');

if (in_array($id, $known, true)) {
    http_response_code(409);
    echo json_encode(['error' => 'This order already exists']);
} else {
    file_put_contents($file, $id . "\n", FILE_APPEND);
    http_response_code(201);
    echo json_encode(['id' => $id]);
}
