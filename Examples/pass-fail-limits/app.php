<?php

// A tiny app to practise on. Start it with: php -S 127.0.0.1:8000 app.php
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if ($path === '/search') {
    // Every 200th search fails. The file count.txt gets one letter for each search.
    $file = __DIR__ . '/count.txt';
    file_put_contents($file, 'x', FILE_APPEND);
    if (filesize($file) % 200 === 0) {
        http_response_code(500);
        echo 'Something went wrong';
    } else {
        echo '<h1>3 lamps found</h1>';
    }
} else {
    http_response_code(404);
    echo 'Not found';
}
