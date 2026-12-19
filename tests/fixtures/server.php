<?php

// /slow?ms=<n>&mark=<name> touches <temp dir>/volt-test-slow-<name> (when given), then answers
// after n ms (at most 30 s). Every other path answers at once.
if (parse_url(is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH) === '/slow') {
    $mark = $_GET['mark'] ?? null;
    if (is_string($mark) && preg_match('/^[a-z0-9-]{1,64}$/', $mark) === 1) {
        touch(sys_get_temp_dir() . '/volt-test-slow-' . $mark);
    }
    $ms = $_GET['ms'] ?? null;
    usleep(min(30000, max(0, is_string($ms) ? (int) $ms : 0)) * 1000);
}

header('Content-Type: application/json');
echo json_encode(['status' => 'ok']);
