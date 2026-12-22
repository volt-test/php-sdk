<?php

// Starts a cloud run with dispatch() and exits without wait(), for the cloud-e2e group.
// Usage: php cloud-dispatch.php <autoload.php> <definition.json>
// Reads VOLTTEST_E2E_BASE_URL and VOLTTEST_E2E_API_KEY_FILE from the environment, as the test
// does. Prints {"run_id", "test_id", "dashboard_url"} and exits 0, or prints {"error"} and exits 3.

use Tests\Support\LocalApiUrl;
use VoltTest\Exceptions\CloudException;
use VoltTest\VoltTest;

$argv = is_array($_SERVER['argv'] ?? null) ? array_map(static fn (mixed $a): string => is_string($a) ? $a : '', $_SERVER['argv']) : [];
[, $autoload, $definitionFile] = $argv + ['', '', ''];
require $autoload;

try {
    // Checked here too: this process does not get phpunit.xml's environment.
    putenv('VOLTTEST_CLOUD_BASE_URL=' . LocalApiUrl::check(getenv('VOLTTEST_E2E_BASE_URL')));
    $keyFile = getenv('VOLTTEST_E2E_API_KEY_FILE');
    $key = is_string($keyFile) && $keyFile !== '' ? trim((string) @file_get_contents($keyFile)) : '';
    if ($key === '') {
        throw new \RuntimeException('The file named by VOLTTEST_E2E_API_KEY_FILE holds no key');
    }

    $client = VoltTest::fromJson((string) file_get_contents($definitionFile))->cloud(apiKey: $key);
    for ($try = 1; ; $try++) {
        try {
            $run = $client->dispatch();

            break;
        } catch (CloudException $e) {
            if ($e->errorCode() !== 'START_IN_PROGRESS' || $try === 5) {
                throw $e;
            }
            sleep(2);
        }
    }
} catch (\Throwable $e) {
    echo json_encode(['error' => $e::class . ': ' . $e->getMessage()]), "\n";
    exit(3);
}

echo json_encode(['run_id' => $run->id, 'test_id' => $run->testId, 'dashboard_url' => $run->dashboardUrl()]), "\n";
