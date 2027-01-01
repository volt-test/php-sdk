# VoltTest PHP SDK

Write a load test for a website or an API in PHP, and run it with `php`. The test sends requests as many virtual users (simulated visitors) at the same time, and tells you how fast the answers came and how many requests failed. The SDK starts the VoltTest engine, a separate program that sends the requests.

Coming from 1.x? Almost every method has a new name: see [UPGRADE.md](UPGRADE.md).

## Requirements

- PHP 8.3 or higher
- ext-json, ext-curl and ext-filter
- Linux or macOS (x86-64 or ARM64), or Windows (x86-64)
- ext-pcntl is optional. On Linux and macOS it lets Ctrl-C stop the engine cleanly.

## Install

2.0 is a beta: try it out, but things can still change before 2.0.0. For everyone else, 1.x stays the version to use, and `composer require volt-test/php-sdk` installs it.

```bash
composer require "volt-test/php-sdk:^2.0@beta"
```

If Composer stops because your project has an older `symfony/process`, run the command again with `-W`. If it stops because of your PHP version, you need PHP 8.3 or higher.

The first `run()` downloads the engine into `vendor/bin`, so it needs internet access.

## First test

Only test a site you own or have permission to test. This example uses an app on your own machine. Change the address to yours, and save the file as `load-test.php`:

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('First test')
    ->target('http://localhost:8000')
    ->load(Load::constant(virtualUsers: 5, duration: '10s'))
    ->thresholds(['p95 < 500ms']);

$test->scenario('Visitor')->thinkTime('1s')->step('Home')->get('/')->checkStatus(200);

$result = $test->run();

exit($result->passed() ? 0 : 1);
```

When the test ends, `run()` prints the result:

```
$ php load-test.php

First test: Passed
  Requests       50 in 10.0s (5.0 per second), 0 failed
  Response time  p50 2.5ms, p95 4.5ms, max 4.7ms
  Iterations     50 finished
```

- **Passed:** no request failed and p95 was below the limit. The exit code is 0 for Passed and 1 for Failed, so a CI job can use it.
- **Requests:** 5 virtual users each sent about one request a second for 10 seconds, because `thinkTime('1s')` is the pause after each step.
- **p95:** 95 of 100 requests finished within this time. The limit was 500 ms.
- **Iterations:** an iteration is one pass of a virtual user through the steps.

When the page answers with status 500, the same script prints:

```
First test: Failed
  Why            every request failed
                 failed < 1 (actual 50 failed requests)
                 Visitor/Home: check "status in [200]" failed 50 of 50 (0% passed)
  Errors         50x [Home] GET http://localhost:8000/: http_500: check failed: status in [200]
  Requests       50 in 10.0s (5.0 per second), 50 failed (100%)
  Response time  p50 2.4ms, p95 3.3ms, max 3.6ms
  Iterations     50 finished
```

`Why` lists what made the result Failed, and `Errors` why requests failed.

Redirects are followed. When a page sends visitors to a login page that answers 200, `checkStatus(200)` passes. To catch that, put `->http(followRedirects: false)` on the test.

### What run() prints

While the test runs, one line says how it is going:

```
First test: 7s of 10s, 5 users, 5 requests per second, 0 failed
```

- **The line** goes to stderr and is gone before the result is printed, so `php load-test.php > result.txt` saves only the result. In a CI log or a file, a test of 30 seconds or more gets one such line a minute instead. The first run also says that it downloads the engine.
- **Only the result, without the line:** `$test->run(onProgress: fn () => null)`. A function of your own there takes the place of the line.
- **To turn it all off**, use `$test->run(printResult: false)`. Do that in:
  - a script whose output another program reads, such as JSON
  - a cron job, because cron mails what is printed, the line on stderr too
  - a tool that treats any text on stderr as a failure, such as a CI step with "fail on stderr"
  - a worker that runs for a long time and writes its own messages
  - a request in Octane with Swoole or RoadRunner, which PHP runs as a command line script
- **The text is for people**, and its words can change in any version. In code, read `$result`: `summary` has the numbers, `failures()` and `errors` say what went wrong, and `toJson()` gives all of it.
- **Nothing is printed** in a web request under PHP-FPM, Apache or FrankenPHP. In a PHPUnit or Pest test there is no line. When `run()` throws because the engine could not run the test, there is no result to print.
- **Secrets:** an address is printed without its user name and password, and without what follows `?` or `#`. The message of an exception shows it the same way. When it isn't clear where a password ends, only `https://...` is printed. In a user name or password, write `/`, `?` and `#` as `%2F`, `%3F` and `%23`: an address with a raw one doesn't work anyway. Two things can still show: a secret in the path, such as `/reset/abc123`, and the value that a check without a `name:` expects. So write a secret as `${env.NAME}` and pass its value with `run(env: ['NAME' => ...])`: then `${env.NAME}` is printed and not its value, except the host of an address, which some connection errors name. A secret never belongs in the host.
- **Per second** is the number of all requests divided by the whole time of the test. A limit such as `rps > 100` counts only the requests of the load that finish within its duration, and divides them by that duration. When the app is slow, the two numbers can be far apart. For a load without a duration, both use the whole time.

## Scenarios as classes

A scenario can be a class, so several tests can use it. `configure()` holds its settings, and `steps()` its steps:

```php
<?php
// BuyerScenario.php, with a users.csv next to it that has the column email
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
<?php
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

`${email}` is the column of `users.csv`, and `${env.SHOP_PASSWORD}` is the value passed as `env:` below. Each iteration, one pass through the steps, starts logged out, so this login runs every time. With `->oncePerVu()` on the step, each virtual user logs in once.

`run()` runs one class on its own:

```php
<?php
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/LoginSteps.php';
require __DIR__ . '/BuyerScenario.php';

use VoltTest\Load\Load;

$result = BuyerScenario::run(
    target: 'https://shop.example.com',
    load: Load::constant(virtualUsers: 10, duration: '1m'),
    thresholds: ['p95 < 500ms'],
    env: ['SHOP_PASSWORD' => getenv('SHOP_PASSWORD')],
);

exit($result->passed() ? 0 : 1);
```

`scenarios()` puts classes into a test, next to inline scenarios. Give every scenario a weight, or none:

```php
<?php
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/LoginSteps.php';
require __DIR__ . '/BuyerScenario.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Shop')
    ->target('https://shop.example.com')
    ->load(Load::constant(virtualUsers: 20, duration: '1m'))
    ->scenarios([BuyerScenario::class => 30]);
$test->scenario('Visitor', weight: 70)->thinkTime('1s-3s')->step('Home')->get('/')->checkStatus(200);

$result = $test->run(env: ['SHOP_PASSWORD' => getenv('SHOP_PASSWORD')]);

echo $result->scenario(BuyerScenario::class)->step('Auth: Login')->p95, "\n";
exit($result->passed() ? 0 : 1);
```

To run one class in the cloud, pass it to `scenarios()` and start the run with `dispatch()`, as [Cloud runs](#cloud-runs) describes:

```php
<?php
require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/LoginSteps.php';
require __DIR__ . '/BuyerScenario.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$cloud = VoltTest::create('Buyer')
    ->target('https://shop.example.com')
    ->load(Load::constant(virtualUsers: 500, duration: '5m'))
    ->scenarios([BuyerScenario::class])
    ->cloud(env: ['SHOP_PASSWORD' => getenv('SHOP_PASSWORD')]);
```

- **`run()`** needs `load:` unless `configure()` calls `load()`, and leaves the class's weight out. It also takes `http:`, such as `['followRedirects' => false]`, `tls:`, `onProgress:` and `printResult:`. A class that calls `runOnce()` (it runs once, before the load) or `teardown()` (once, after it) can't run alone. An error limit in `configure()` belongs to the scenario and doesn't replace the added `failed < 1`, so pass it in `thresholds:` ([When the result is Failed](#when-the-result-is-failed)).
- **Constructor arguments:** pass an object to `scenarios()`, such as `new RegionScenario('de')`. `run()` only takes a class that needs none.
- **Files:** a relative path in a class is read from the folder of the class's own file. For a cloud run that uploads files, start PHP in your project's folder.
- **JSON:** `toJson()` writes the same JSON for a class as for the inline form. `fromJson()` reads the scenarios back, but not their classes, so look up their results by name.

## When the result is Failed

Unless you set an error limit of your own, one failed request makes the result Failed. The test still runs to its end, so you get all the numbers:

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Shop')
    ->target('https://shop.example.com')
    ->http(timeout: '5s')
    ->load(Load::constant(virtualUsers: 20, duration: '1m'));
$test->scenario('Buyer')->thinkTime('1s-3s')->step('Cart')->get('/cart')->checkStatus(200);

$result = $test->run(); // prints a line such as: Why  failed < 1 (actual 16 failed requests)

exit($result->passed() ? 0 : 1);
```

- **The added limit:** a test without an `error_rate` or `failed` threshold gets `failed < 1`. A request fails when no answer comes back before its timeout, when its status is not expected (200 to 399, unless you set others), or when a check with `OnFail::Fail` or `OnFail::Abort` fails on it; status checks have `OnFail::Fail` by default. A test read by `fromJson()` keeps the thresholds in its JSON, and none is added.
- **Your own limit** in the test's `thresholds()` replaces it, such as `$test->thresholds(['error_rate < 1%'])`. One on a scenario or a step doesn't. A failed `checkStatus()` or a missing value with `required: true` still makes the result Failed. To allow a few wrong answers, use neither on those steps, and set `$test->expectedStatuses([200])`. A step where another status is right keeps its own check, such as `checkStatus(302)`.
- **A stress test** that accepts errors needs two lines, one for the requests and one for the check, and no `required: true`:

  ```php
  $test->thresholds(['error_rate <= 100%']);
  $step->checkStatus(200, onFail: OnFail::Record); // use VoltTest\OnFail;
  ```

- **A request still waiting when the test ends** isn't counted as failed. Virtual users get up to 30 seconds after the test's duration to finish, so a test can pass when a page that never answers is first requested in those seconds. A short request timeout, as above, catches that, and so does the threshold `interrupted_iterations < 1`.
- **In code**, `$result->failures()` lists the thresholds and checks that failed, and `$result->errors` says why requests failed, with a `message` and a `count` for each error. The list from `failures()` can be empty when the result is Failed, for example when you allow every error and no request got an answer, so decide with `passed()`.

## Cloud runs

`cloud()` runs the same test on VoltTest Cloud's load nodes instead of on your machine.

> An engine from `VOLTTEST_BINARY` or `PATH` is used before the one the SDK installs. When it is too old for cloud runs, `dispatch()` throws an `UnsupportedByEngineException`.

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Checkout')
    ->target('https://shop.example.com')
    ->load(Load::constant(virtualUsers: 500, duration: '5m'))
    ->thresholds(['p95 < 500ms']);
$test->scenario('Browse')->thinkTime('1s-3s')->step('Home')->get('/')->header('X-Token', '${env.TOKEN}');

$run = $test->cloud(env: ['TOKEN' => getenv('SHOP_TOKEN')])->dispatch();

echo $run->dashboardUrl(), "\n"; // to watch the run while it goes on

$result = $run->wait('15m')->result();
exit($result->passed() ? 0 : 1);
```

When the run ends, `wait()` prints the result, with the link to the run in the last line (example numbers):

```
Checkout: Passed
  Requests       71650 in 5m 02s (237.3 per second), 0 failed
  Response time  p50 84ms, p95 231ms, max 912ms
  Iterations     71650 finished
  Details        https://volt-test.com/runs/7f3c2a9e-4b1d-4e8a-9c2f-1a2b3c4d5e6f
```

- **API key:** set `VOLTTEST_API_KEY`, or pass `apiKey:`. Create a key at <https://volt-test.com/settings?tab=api_keys>.
- **`dispatch()`** returns as soon as the run has started. `$run->status()` asks for its status now, and `$run->wait()` waits for its end, 30 minutes unless you pass another timeout.
- **The printed result** is the same text `run()` prints, and [What run() prints](#what-run-prints) applies to it too. While `wait()` waits, its line says whether servers are starting or the run is going, without users or requests. `$run->wait(printResult: false)` turns both off; `wait()` has no `onProgress`, so it can't turn off only the line. `dispatch()`, `status()` and `result()` print nothing, and a `wait()` that throws prints no result, unless Ctrl-C stopped it and there are results. When the cloud has no numbers for a run, the text says so.
- **`regions:`** is a list of region codes, which share the users evenly, or a map of region code to percent that adds up to 100, such as `regions: ['us-east-1' => 70, 'eu-west-1' => 30]`. Your plan says how many regions a test can have, and how many users each region needs at least. Without `regions:`, the run uses the default region.
- **`env:`** holds the values of `${env.NAME}` in the test. They are sent with the run and not stored with the test. A local run takes them too: `$test->run(env: [...])`.
- **The result** is the same `Result` a local run returns. Its verdict covers all load nodes together. `p75` and `p999` can be null for a run on several nodes.

A run that ends without passing doesn't throw, and neither does one stopped from the dashboard once it has results: check `passed()` and `status`. What does throw:

| Exception | When | What to do |
|---|---|---|
| `AuthenticationException` | the cloud refused the API key | check the key |
| `PlanLimitException` | your plan doesn't allow the run now | wait for another run to end, lower the load or change the plan |
| `CloudConnectionException` | the cloud could not be reached | check the network; a run that had started keeps going |
| `CloudTimeoutException` | `wait()` ran out of time, or a request did | after `wait()`, the run keeps going: call `wait()` again |
| `RunFailedException` | the run failed before it had a verdict | see `result()` and the dashboard |
| `RunStoppedException` | a signal such as Ctrl-C stopped the call, or the run was stopped before it had any result | the message says whether the run was stopped or is still going |
| `CloudException` | any other refusal or failure; the parent of the first five | see `errorCode()` |

`CloudException` also has `runId()`, `testId()` and `dashboardUrl()`. When its `errorCode()` is `START_IN_PROGRESS`, another run of your organization was just starting and none was started for you, so you can call `dispatch()` again.

With `ext-pcntl` on Linux and macOS, Ctrl-C during `dispatch()` or `wait()` stops the cloud run. During `dispatch()` that can take up to two minutes, because the engine first has to learn whether the run started.

## Documentation

<https://docs.volt-test.com> documents version 1.x. For 2.0, use this README and the comments on the methods in `src/`.

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
