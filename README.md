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

## Scenarios as classes

A scenario can be a class, so several tests can use it. `configure()` holds its settings, and `steps()` its steps:

```php
// BuyerScenario.php, with a users.csv next to it
use VoltTest\Data\Csv;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

final class BuyerScenario extends Scenario
{
    public function configure(ScenarioConfig $c): void
    {
        $c->thinkTime('1s-3s')->data(Csv::file('users.csv'));
    }

    public function steps(Steps $s): void
    {
        $s->include(LoginSteps::class, prefix: 'Auth');
        $s->step('Order')->post('/orders')->json(['sku' => 'lamp'])->checkStatus(200);
    }
}
```

`include()` adds steps that several classes share. With the prefix, this one is `Auth: Login` in the result:

```php
// LoginSteps.php
use VoltTest\SharedSteps;
use VoltTest\Steps;

final class LoginSteps implements SharedSteps
{
    public function steps(Steps $s): void
    {
        $s->step('Login')->post('/login')
            ->json(['email' => '${email}', 'password' => '${env.SHOP_PASSWORD}'])
            ->checkStatus(200);
    }
}
```

`run()` runs one class on its own:

```php
use VoltTest\Load\Load;

$result = BuyerScenario::run(
    target: 'https://shop.example.com',
    load: Load::constant(virtualUsers: 10, duration: '1m'),
    thresholds: ['error_rate < 1%'],
    env: ['SHOP_PASSWORD' => getenv('SHOP_PASSWORD') ?: ''],
);

echo $result->summary->p95, "\n";
exit($result->passed() ? 0 : 1);
```

`scenarios()` puts classes into a test, next to inline scenarios. Give every scenario a weight, or none:

```php
use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Shop')
    ->target('https://shop.example.com')
    ->load(Load::constant(virtualUsers: 20, duration: '1m'))
    ->scenarios([BuyerScenario::class => 30]);
$test->scenario('Visitor', weight: 70)->thinkTime('1s-3s')->step('Home')->get('/')->checkStatus(200);

$result = $test->run(env: ['SHOP_PASSWORD' => getenv('SHOP_PASSWORD') ?: '']);

echo $result->scenario(BuyerScenario::class)->step('Auth: Login')->p95, "\n";
exit($result->passed() ? 0 : 1);
```

To run one class in the cloud, pass it to `scenarios()` and start the run with `dispatch()`, as [Cloud runs](#cloud-runs) describes:

```php
use VoltTest\Load\Load;
use VoltTest\VoltTest;

$cloud = VoltTest::create('Buyer')
    ->target('https://shop.example.com')
    ->load(Load::constant(virtualUsers: 500, duration: '5m'))
    ->scenarios([BuyerScenario::class])
    ->cloud(env: ['SHOP_PASSWORD' => getenv('SHOP_PASSWORD') ?: '']);
```

- **`run()`** needs `load:` unless `configure()` calls `load()`, and leaves the class's weight out. It also takes `http:`, `tls:` and `onProgress:`. A `runOnce()` or `teardown()` class can't run alone. An error limit in `configure()` belongs to the scenario and doesn't replace the added `failed < 1`, so pass it in `thresholds:` ([When the result is Failed](#when-the-result-is-failed)).
- **Constructor arguments:** pass an object to `scenarios()`, such as `new RegionScenario('de')`. `run()` only takes a class that needs none.
- **Files:** a relative path in a class is read from the folder of the class's own file. For a cloud run that uploads files, start PHP in your project's folder.
- **JSON:** `toJson()` writes the same JSON for a class as for the inline form. `fromJson()` reads the scenarios back, but not their classes, so look up their results by name.

## When the result is Failed

Unless you set an error limit of your own, one failed request makes the result Failed. The test still runs to its end, so you get all the numbers:

```php
use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Shop')
    ->target('https://shop.example.com')
    ->http(timeout: '5s')
    ->load(Load::constant(virtualUsers: 20, duration: '1m'));
$test->scenario('Buyer')->step('Cart')->get('/cart');

$result = $test->run();

foreach ($result->failures() as $failure) {
    echo $failure->describe(), "\n"; // failed < 1 (actual 16 failed requests)
}
exit($result->passed() ? 0 : 1);
```

- **The added limit:** a test without an `error_rate` or `failed` threshold gets `failed < 1`. A request fails when no answer comes back before its timeout, when its status is not expected (200 to 399, unless you set others), or when a check with `OnFail::Fail` or `OnFail::Abort` fails on it; status checks have `OnFail::Fail` by default. A test read by `fromJson()` keeps the thresholds in its JSON, and none is added.
- **Your own limit** in the test's `thresholds()` replaces it, such as `$test->thresholds(['error_rate < 1%'])`. One on a scenario or a step doesn't.
- **A stress test** that accepts errors needs two lines, one for the requests and one for the check:

  ```php
  $test->thresholds(['error_rate <= 100%']);
  $step->checkStatus(200, onFail: OnFail::Record); // use VoltTest\OnFail;
  ```

- **A request still waiting when the test ends** isn't counted as failed, so a short test of a page that never answers can pass. Set a request timeout well below the length of the test, as above, or add the threshold `interrupted_iterations < 1`.
- **`failures()`** lists the thresholds and checks that failed, and `$result->errors` says why requests failed. The list can be empty when the result is Failed, for example when you allow every error and no request got an answer, so decide with `passed()`.

## Cloud runs

`cloud()` runs the same test on VoltTest Cloud's load nodes instead of on your machine.

> The engine the SDK installs runs cloud tests. An engine from `VOLTTEST_BINARY` or `PATH` is used before it and needs `protocol_version` 3 or higher (`volt-test --version --json` prints it). Otherwise, or with a 2.0 preview too old for this SDK, `dispatch()` throws an `UnsupportedByEngineException` (a `ConfigException`).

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
