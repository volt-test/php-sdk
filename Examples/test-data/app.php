<?php

// A tiny app to practise on. Start it with: php -S 127.0.0.1:8000 app.php
$titles = [
    '/api/products/1' => 'Desk lamp',
    '/api/products/2' => 'Office chair',
    '/api/products/3' => 'Bookshelf',
    '/api/products/4' => 'Wall clock',
    '/api/products/5' => 'Floor mat',
];
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');

if (isset($titles[$path])) {
    echo json_encode(['title' => $titles[$path]]);
} else {
    http_response_code(404);
    echo json_encode(['error' => 'Not found']);
}
