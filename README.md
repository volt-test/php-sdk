# VoltTest PHP SDK

VoltTest is a high-performance PHP performance testing SDK powered by a Golang engine.
It combines PHP’s simplicity with Go’s speed and concurrency, allowing you to define, run, and analyze tests with an intuitive API while leveraging Go for efficient load generation.

## Features
- [x] **Multiple Scenario Support with Weights** – Run different test scenarios with custom weight distributions.
- [x] **Data Provider for Virtual Users** - Assign dynamic data to virtual users for realistic test simulations.
- [x] **Extract Data from Requests** – Capture and reuse response data in subsequent requests.
- [x] **Request Customization & Response Validation** – Modify headers, payloads, and assert results.
- [x] **Think Time & Ramp-Up Configuration** – Simulate real-user behavior.
- [x] **Detailed Reports & Distributed Execution** – Scale tests and analyze results.
- [x] **Debug Requests** - Inspect and troubleshoot request/response payloads easily.
- [x] **Cloud Execution** – Seamless cloud-based testing.


## Architecture
VoltTest PHP SDK works as a bridge between your PHP application and the VoltTest Engine (written in Go). When you run a test:

Your PHP code defines the test scenarios and configurations
The SDK transforms these into a format the Go engine understands
The Go engine executes the actual load testing
Results are streamed back to your PHP application for analysis

This architecture provides several benefits:

Write tests in PHP while getting Go's performance benefits
True parallel execution of virtual users
Minimal resource footprint during test execution
Accurate timing and metrics collection

## Cloud runs

`cloud()` runs the same test on VoltTest Cloud's load nodes instead of on your machine.

> The engine the SDK installs runs cloud tests. An engine from `VOLTTEST_BINARY` or `PATH` is used before it and needs `protocol_version` 3 or higher (`volt-test --version --json` prints it); otherwise `dispatch()` throws an `UnsupportedByEngineException` (a `ConfigException`).

```php
use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Checkout')
    ->target('https://shop.example.com')
    ->load(Load::constant(virtualUsers: 500, duration: '5m'))
    ->thresholds(['p95 < 500ms']);
$test->scenario('Browse')->step('Home')->get('/')->header('X-Token', '${env.TOKEN}');

$run = $test->cloud(
    regions: ['us-east-1' => 70, 'eu-west-1' => 30],
    env: ['TOKEN' => getenv('SHOP_TOKEN') ?: ''],
)->dispatch();

echo $run->dashboardUrl(), "\n";

$result = $run->wait('15m')->result();
echo $result->summary->p95, "\n";
exit($result->passed() ? 0 : 1);
```

- **API key:** set `VOLTTEST_API_KEY`, or pass `apiKey:`. Create a key at <https://volt-test.com/settings?tab=api_keys>.
- **`dispatch()`** returns as soon as the run has started. `$run->status()` asks for its status now, and `$run->wait()` waits for its end, 30 minutes unless you pass another timeout.
- **`regions:`** is a list of region codes, which share the users evenly, or a map of region code to percent that adds up to 100. Without it, the run uses the default region.
- **`env:`** holds the values of `${env.NAME}` in the test. They are sent with the run and not stored with the test. A local run takes them too: `$test->run(env: [...])`.
- **The result** is the same `Result` a local run returns. Its verdict covers all load nodes together. `p75` and `p999` can be null for a run on several nodes.

A run that ends without passing doesn't throw, and neither does one stopped from the dashboard: check `passed()` and `status`. What does throw:

| Exception | When | What to do |
|---|---|---|
| `AuthenticationException` | the cloud refused the API key | check the key |
| `PlanLimitException` | your plan doesn't allow the run now | wait for another run to end, lower the load or change the plan |
| `CloudConnectionException` | the cloud could not be reached | check the network; a run that had started keeps going |
| `CloudTimeoutException` | `wait()` ran out of time, or a request did | after `wait()`, the run keeps going: call `wait()` again |
| `RunFailedException` | the run failed before it had a verdict | see `result()` and the dashboard |
| `RunStoppedException` | a signal such as Ctrl-C stopped the call | the message says whether the run was stopped or is still going |
| `CloudException` | any other refusal or failure; the parent of the first five | see `errorCode()` |

`CloudException` also has `runId()`, `testId()` and `dashboardUrl()`. When its `errorCode()` is `START_IN_PROGRESS`, another run of your organization was just starting and none was started for you, so you can call `dispatch()` again.

With `ext-pcntl` on Linux and macOS, Ctrl-C during `dispatch()` or `wait()` stops the cloud run. During `dispatch()` that can take up to two minutes, because the engine first has to learn whether the run started.

## Documentation

For detailed documentation, visit [https://docs.volt-test.com](https://docs.volt-test.com)

## Requirements

- PHP 8.2 or higher
- ext-json
- ext-pcntl
- ext-curl

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.

For more examples and detailed documentation, visit [https://docs.volt-test.com](https://docs.volt-test.com)
