<?php

// Router script for `php -S`: a stand-in for VoltTest Cloud that answers what the engine asks while
// it waits for a run. The first 8 digits of the run id are the time in hex at which the run was
// dispatched: for 3 s its servers are starting, then it runs, and from 7 s on it has passed. The engine
// asks every 3 s, so it sees each state.

header('Content-Type: application/json');
$path = is_string($_SERVER['REQUEST_URI'] ?? null) ? $_SERVER['REQUEST_URI'] : '/';

if (preg_match('~^/api/v1/runs/(([0-9a-f]{8})-[0-9a-f-]{27})(/[a-z]+)?$~', $path, $run) !== 1) {
    echo '{"status":"ok"}';

    return;
}

$age = time() - (int) hexdec($run[2]);
$now = gmdate('Y-m-d\TH:i:s\Z');
echo json_encode(match ($run[3] ?? '') {
    '' => [
        'id' => $run[1],
        'test_id' => '0c9e8d7f-6a5b-4c3d-8e2f-9a8b7c6d5e4f',
        'status' => $age < 3 ? 'provisioning' : ($age < 7 ? 'running' : 'completed'),
        'schema_version' => '2.0',
        'passed' => $age < 7 ? null : true,
        'started_at' => $age < 3 ? null : $now,
        'completed_at' => $age < 7 ? null : $now,
        'node_count' => 1,
    ],
    '/results' => [
        'run_id' => $run[1],
        'total_requests' => 100,
        'successful_requests' => 100,
        'failed_requests' => 0,
        'requests_per_second' => 50.0,
        'latency' => ['p50' => 1, 'p75' => 1, 'p90' => 1, 'p95' => 1, 'p99' => 1, 'p99.9' => 1, 'max' => 1],
        'scenario_stats' => [],
        'created_at' => $now,
    ],
    '/thresholds' => ['thresholds' => []],
    '/checks' => ['checks' => []],
    default => ['errors' => []],
});
