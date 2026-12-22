<?php

// Each request is logged as "request: METHOD TARGET" on stderr, which LocalServer writes to its log file.
file_put_contents('php://stderr', sprintf(
    "request: %s %s\n",
    is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : '-',
    is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '-'
));

// /slow?ms=<n>&mark=<name> touches <temp dir>/volt-test-slow-<name> (when given), then answers
// after n ms (at most 30 s). Every other path answers at once.
// Any path with ?echo=<value> also returns the value as "echo", for a step to extract.
if (parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH) === '/slow') {
    $mark = $_GET['mark'] ?? null;
    if (is_string($mark) && preg_match('/^[a-z0-9-]{1,64}$/', $mark) === 1) {
        touch(sys_get_temp_dir() . '/volt-test-slow-' . $mark);
    }
    $ms = $_GET['ms'] ?? null;
    usleep(min(30000, max(0, is_string($ms) ? (int) $ms : 0)) * 1000);
}

$response = ['status' => 'ok'];
$echo = $_GET['echo'] ?? null;
if (is_string($echo) && preg_match('/^[a-z0-9-]{1,64}$/', $echo) === 1) {
    $response['echo'] = $echo;
}

header('Content-Type: application/json');
echo json_encode($response);
