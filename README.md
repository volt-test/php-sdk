# VoltTest PHP SDK

[![Latest version](https://img.shields.io/packagist/v/volt-test/php-sdk?include_prereleases&label=version)](https://packagist.org/packages/volt-test/php-sdk)
[![CI](https://github.com/volt-test/php-sdk/actions/workflows/ci.yml/badge.svg?branch=2.x)](https://github.com/volt-test/php-sdk/actions/workflows/ci.yml?query=branch%3A2.x)
[![PHP version](https://img.shields.io/packagist/dependency-v/volt-test/php-sdk/php?version=2.x-dev)](composer.json)
[![License](https://img.shields.io/packagist/l/volt-test/php-sdk)](LICENSE.md)

Write a load test for your site or API in a PHP file and run it with `php`. It opens your pages as many visitors at the same time, measures how fast your app answers, and ends with Passed or Failed and the reasons.

This page is for 2.0, a beta: names can still change before 2.0.0. The stable version is 1.x: `composer require volt-test/php-sdk` ([1.x docs](https://docs.volt-test.com)). Coming from 1.x? Read [UPGRADE.md](UPGRADE.md).

## Install

```bash
composer require "volt-test/php-sdk:^2.0@beta"
```

## A first test

Five virtual users, which are simulated visitors, open two pages of a shop and wait a second after each one. Save this as `shop-test.php`:

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Shop')
    ->target('http://127.0.0.1:8000') // the address of your app
    ->load(Load::constant(virtualUsers: 5, duration: '10s', rampUp: '1s'))
    ->thresholds(['p95 < 300ms']);

$visitor = $test->scenario('Visitor')->thinkTime('1s');
$visitor->step('Bestsellers')->get('/bestsellers')->checkStatus(200);
$visitor->step('Offers')->get('/offers')->checkStatus(200);

$result = $test->run();

exit($result->passed() ? 0 : 1);
```

For your own app, change the address and the two paths. Only test a site you own or have permission to test.

**No app to try it on?** Our [practice app](Examples/practice-app.php) is a small shop in one PHP file. Start it in the folder of the test and leave it running; it prints a few lines for each request:

```bash
curl -O https://raw.githubusercontent.com/volt-test/php-sdk/2.x/Examples/practice-app.php
php -S 127.0.0.1:8000 practice-app.php
```

Run the test in a second terminal:

```bash
php shop-test.php
```

### What run() prints

The result comes after about 11 seconds. The first run takes longer: it downloads the engine, the program that sends the requests, and checks its SHA-256.

```
Shop: Passed
  Requests       50 in 11.2s (4.5 per second), 0 failed
  Response time  p50 2.1ms, p95 80ms, max 154ms
  Iterations     25 finished
```

p95 is 80 ms: 95 of 100 requests were answered within that time, and the limit was 300 ms. An iteration is one visit: both pages once. Five visitors are easy. Change `virtualUsers: 5` to `virtualUsers: 100`.

Run it again:

```bash
php shop-test.php
```

Now the test fails, and `Why` has the reasons:

```
Shop: Failed
  Why            p95 < 300ms (actual 645.631ms)
                 failed < 1 (actual 2 failed requests)
                 Visitor/Offers: check "status in [200]" failed 2 of 400 (99.5% passed)
  Errors         2x [Offers] GET http://127.0.0.1:8000/offers: http_500: check failed: status in [200]
  Requests       800 in 11.6s (68.9 per second), 2 failed (0.25%)
  Response time  p50 290ms, p95 646ms, max 721ms
  Iterations     400 finished
```

The practice app has both problems on purpose, also with five visitors. Every 10th request for the bestsellers is slow: that was the max of 154 ms, but p95 stayed under the limit. Every 200th request for the offers gets a 500, and five visitors sent only 25. PHP's built-in server answers one request at a time, so with 100 visitors a slow one holds up many others.

- **In CI:** the last line of the test ends the script with 0 or 1, so a Failed test stops the job.
- **To allow a few failed requests,** use `$test->expectedStatuses([200])->thresholds(['error_rate < 1%', 'p95 < 300ms'])`, and no `checkStatus()` on the steps that may fail. Without an error limit of your own, one failed request makes the result Failed.
- **A 200 can be the wrong page.** Redirects are followed, so a page that sends visitors to a login form passes `checkStatus(200)`. Add `->checkBodyContains('Your orders', onFail: OnFail::Fail)` with a text that only the right page has (`OnFail` is `VoltTest\OnFail`). Without `onFail:`, that check is only counted.

## What else a test can do

**Log in once per virtual user and use the token.** `${email}` and `${password}` are columns of `users.csv`, and `${token}` comes from the answer to the login. The complete file is [account-api.php](Examples/log-in-once-per-user/account-api.php):

```php
$customer = $test->scenario('Customer')->data(Csv::file(__DIR__ . '/users.csv'))->thinkTime('1s');

$customer->step('Log in')->post('/api/login')
    ->json(['email' => '${email}', 'password' => '${password}'])
    ->checkStatus(200)->extractJson('token', 'token', required: true)->oncePerVu();
$customer->step('Account')->get('/api/account')->bearer('${token}')->checkStatus(200);
```

**Choose how visitors arrive.** With `Load::constant()` and `Load::stages()`, a virtual user starts its next visit only when the last one ends, so a slow app gets fewer requests. This `Load::rate()` starts 20 visits every second, also when the app is slow, as long as a virtual user is free:

```php
Load::stages()->rampTo(200, over: '2m')->hold('10m')->rampTo(0, over: '1m');
Load::rate(rps: 20, duration: '5m', preallocatedVirtualUsers: 50, maxVirtualUsers: 200);
```

## Run it in the cloud

To send more requests than your machine can, or to send them from other regions, use [VoltTest Cloud](https://volt-test.com). In the test, replace `$test->run()` with `$test->cloud()->dispatch()->wait()->result()`. You need an account, an [API key](https://volt-test.com/settings?tab=api_keys) in the environment variable `VOLTTEST_API_KEY`, and an app with a public address. VoltTest Cloud refuses `runOnce()` and `teardown()` scenarios. When the run ends, the test prints the same kind of result, with a link to the run.

## Requirements

- PHP 8.3 or higher with ext-json, ext-curl and ext-filter, on Linux or macOS (x86-64 or ARM64) or Windows (x86-64)
- ext-pcntl is optional: on Linux and macOS it lets Ctrl-C stop the engine cleanly

## More

- **Docs:** the [guide](docs/guide.md) helps when Composer stops, and has the details about results, scenarios as classes and cloud runs. [Examples](Examples) has complete tests for forms, test data and limits. The comments in [src/](src) describe every method.
- **Help:** ask in the [discussions](https://github.com/volt-test/php-sdk/discussions), or [report a bug](https://github.com/volt-test/php-sdk/issues). Please report a security problem privately, as [SECURITY.md](SECURITY.md) says. To contribute, start with [CONTRIBUTING.md](CONTRIBUTING.md).
- **License:** the SDK is open source under the [MIT license](LICENSE.md). The [engine](https://github.com/volt-test/binaries/releases) it downloads is not open source.
