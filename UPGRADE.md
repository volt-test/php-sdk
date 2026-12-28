# Upgrading from 1.x to 2.0

This lists the 1.x calls that changed in 2.0 so far; the full table comes before 2.0.0.

| 1.x | 2.0 |
|---|---|
| `->validateStatus('ok', 200)` | `->checkStatus(200, name: 'ok')` |
| `->extractFromJson('token', 'data.token')` | `->extractJson('token', 'data.token')` |
| `->extractFromHeader('sid', 'X-Session-Id')` | `->extractHeader('sid', 'X-Session-Id')` |
| `->extractFromCookie('session', 'PHPSESSID')` | `->extractCookie('session', 'PHPSESSID')` |
| `->extractFromRegex('csrf', 'name="_token" value="([^"]+)"')` | `->extractRegex('csrf', 'name="_token" value="([^"]+)"')`, an RE2 pattern without `/…/` delimiters |
| `->extractFromHtml('id', 'a.product', 'data-id')` | `->extractHtml('id', 'a.product', attribute: 'data-id')` |
| `VoltTest\Scenario` as a type, or `new Scenario('Buyer')` | `VoltTest\ScenarioBuilder`, which `$test->scenario('Buyer')` returns |

When a test has no error limit of its own, the SDK adds the threshold `failed < 1`: one failed request makes the result Failed. The test still runs to its end. A request fails when no answer comes back before its timeout (a refused or dropped connection too), when its status is not expected, or when a check with `OnFail::Fail` or `OnFail::Abort` fails on it. A value missed by an extractor with `required: true` counts as such a check, unless it has `onFail: OnFail::Record`. A step without a status check expects 200 to 399, or the list in `expectedStatuses()`. 1.x counted 200 to 499 as success, so a test that gets a 404 or a 429 can now end as Failed: where that answer is right, use `checkStatus(404)` on the step. Requests in a `teardown()` scenario count too.

An error limit of your own replaces the added one: any `error_rate` or `failed` threshold in the test's `thresholds()`. A limit on a scenario or a step does not. `thresholds(['error_rate < 1%'])` allows a few failed requests. `error_rate <= 100%` allows all of them, but a test where no request got any answer is still Failed. The added limit is in `toArray()`, `toJson()` and `$result->thresholds`. A test read by `fromJson()` keeps what its JSON says, and none is added.

A failed `checkStatus()` makes the result Failed, also when the test has its own error limit. With `onFail: OnFail::Record` it is only counted, but a request with a status outside 200 to 399 (or outside your `expectedStatuses()`) still counts as failed. A stress test that accepts errors needs both `thresholds(['error_rate <= 100%'])` and `checkStatus(200, onFail: OnFail::Record)`.

A request that is still waiting when the test ends is not counted as failed. It counts only when its timeout runs out before the stop grace does, and both are 30 seconds by default. So a short test of a page that never answers can pass. Set a request timeout well below the length of the test, and look at `$result->summary->interruptedIterations`. The threshold `interrupted_iterations < 1` makes the result Failed when an iteration was cut off at the end. Leave it out when one iteration normally takes longer than the stop grace.

In `extractJson()` the `$.` in front of the path is optional, so `'data.token'` and `'$.data.token'` are the same path, and `'[0].id'` reads the first element of a response that is a list.

A JSON path with chained indexes such as `'rows[0][1]'`, which 1.x accepted, is now refused, as the definition format requires.

Requests now follow redirects by default, at most 10 per request, and checks and extractors see the final response. 1.x never followed them, so they saw the 3xx. A 1.x step with `validateStatus('moved', 302)` becomes `followRedirects(false)->checkStatus(302, name: 'moved')`, or should check the final page instead. `followRedirects(false)` turns following off for one step and `$test->http(followRedirects: false)` for the whole test; the step's setting wins. To follow fewer, use `followRedirects(true, max: 3)` on a step or `$test->http(maxRedirects: 3)`; a request that needs more fails with `too_many_redirects`.

Every iteration now starts as a new visitor: no cookies, and no extracted values except those of a `runOnce()` scenario. Within an iteration, the cookies that responses set are sent back by default; `$scenario->cookies(false)` turns that off. Scenarios never share cookies or extracted values. In 1.x each virtual user kept its extracted values for the whole test, in every scenario, and its cookies too when you called `autoHandleCookies()`, which is gone. A `${name}` with no value is sent as written, unless `vars()` has that name; 1.x sent nothing in its place. `cookies(['locale' => 'en-GB'])` on the test, a scenario or a step sets cookies to send, and a step's `clearCookies()` drops the ones its own scenario kept.

To log in once per virtual user, put `oncePerVu()` on the login step. Its scenario then keeps, for each virtual user, all its cookies and the values its `oncePerVu()` steps extract; its other values still start unset in every iteration. A condition on the login can't replace it, and no error names the cause: with `onlyIf('iteration == 0')` the later iterations are logged out, and with `skipIf('token != ""')` the login runs in every iteration.

A step or a `repeat()` loop that extracts the next page starts from page one in every iteration; to read more pages, use `repeat()` with a higher `max:`. To share one login between scenarios, log in from a `runOnce()` scenario with `extractCookie('sid', 'sid')`, and put `cookies(['sid' => '${sid}'])` on each of the other scenarios. Don't put it on the whole test: the login itself would then send the text `sid=${sid}`. VoltTest Cloud refuses `runOnce()` scenarios for now; there, give each scenario its own `oncePerVu()` login.

`header()` replaces an earlier header of the same name in any case, so `header('accept', ...)` after `header('Accept', ...)` sends one Accept header; 1.x wrote both into the test. To send a header more than once, pass a list: `header('Accept', ['application/json', 'text/plain'])`. `host('shop.example.com')` sets the Host header.

Extractor errors are now `ConfigException` (a `VoltTestException`), thrown when you call the method; `InvalidJsonPathException` and `InvalidRegexException` are gone.

Without `engine()`, `run()` now looks for the engine in this order: the `VOLTTEST_BINARY` environment variable, then the first `volt-test` (`volt-test.exe` on Windows) on `PATH` outside Composer's bin directory, then the engine the SDK installs in Composer's bin directory. 1.x used only the last one. With an engine from `VOLTTEST_BINARY` or `PATH` that can't run 2.0 definitions, or is a 2.0 preview too old for this SDK, `run()` throws an `UnsupportedByEngineException` (a `ConfigException`) that says where it was found and names the oldest engine version that works.

Engine install failures (unsupported platform, failed download, SHA-256 mismatch, a binary that can't be written) are now `EngineInstallException`, a `VoltTestException`, instead of `\RuntimeException`:

```php
// 1.x: new VoltTest() installed the engine
try { $test = new VoltTest('Checkout'); } catch (\RuntimeException $e) { /* the engine could not be installed */ }

// 2.0: the first run() installs it, when it comes from Composer's bin directory
use VoltTest\Exceptions\EngineInstallException;

try { $result = $test->run(); } catch (EngineInstallException $e) { /* the engine could not be installed */ }
```

## TestResult is now Result

`run()` returns a `VoltTest\Result\Result`, read from the engine's JSON result document; `TestResult` is gone. Each 1.x getter maps to:

| 1.x getter | 2.0 replacement |
|---|---|
| `getDuration()` | `$result->duration` |
| `getTotalRequests()` | `->summary->requests` |
| `getSuccessRate()` | `100 - ->summary->errorRate` |
| `getRequestsPerSecond()` | `->summary->rps` |
| `getSuccessRequests()` | `->summary->successfulRequests` |
| `getFailedRequests()` | `->summary->failedRequests` |
| `getMinResponseTime()` | `->summary->min` (whole ms) |
| `getAvgResponseTime()` | `->summary->avg` (whole ms) |
| `getMaxResponseTime()` | `->summary->max` |
| `getMedianResponseTime()` | `->summary->p50` |
| `getP95ResponseTime()` | `->summary->p95` |
| `getP99ResponseTime()` | `->summary->p99` |
| `getRawOutput()` | `->toJson()` (the document, not text) |
| `getAllMetrics()` | `->toArray()` |

`getDuration()` returned a `string` and the six response-time getters a `?string`. Their replacements are `VoltTest\Duration` values, or null when the engine left the value out: cast one with `(string)` for text such as `51.679ms`, or call `toMilliseconds()` for a number. `min` and `avg` are whole milliseconds, truncated by the engine.

`toArray()` is the engine's result document, so its keys are the engine's (`summary.total_requests`, `summary.p95_latency_ms`), not 1.x's `totalRequests` or `responseTime.p95`. Prefer the typed properties.

`$result->duration` is worked out from the run's start and end timestamps in the result, so it includes any stop grace. 1.x returned the duration text the engine printed.

Durations print their part under a millisecond too, e.g. `0.416ms`.

`run(true)` is now `run(fn (Progress $p) => ...)`: the callback gets each progress window as a `VoltTest\Result\Progress`, and the SDK prints nothing.

A run whose thresholds or checks fail returns a `Result` with `passed()` false; `run()` does not throw for it, so check `passed()` and list `failures()`:

```php
// 1.x
$result = $test->run(true);
echo $result->getP95ResponseTime();

// 2.0
use VoltTest\Result\Progress;

$result = $test->run(fn (Progress $p) => printf("%s  users: %d\n", $p->elapsed, $p->activeVirtualUsers));
echo $result->summary->p95, "\n";
if (! $result->passed()) {
    foreach ($result->failures() as $failure) {
        echo $failure->describe(), "\n";
    }
    exit(1);
}
```

## Cloud runs

`run()` runs the test locally and always returns a `Result`, so `$result->summary->p95` needs no null or type check. In 1.x, `run()` after `cloud($apiKey)` returned a `CloudRun` or null. In 2.0, `cloud()` returns a client that starts the run:

```php
// 1.x
$test->regions(['us-east-1' => 60, 'eu-west-1' => 40])->cloud('vt_...')->setCloudTimeout(900);
$run = $test->run(); // CloudRun or null
echo $run->getStatus(), ' ', $run->getDashboardUrl();

// 2.0: the key comes from VOLTTEST_API_KEY, or cloud(apiKey: ...)
$run = $test->cloud(regions: ['us-east-1' => 60, 'eu-west-1' => 40])->dispatch();
$result = $run->wait('15m')->result(); // VoltTest\Result\Result
echo $result->status, ' ', $run->dashboardUrl();
```

| 1.x | 2.0 |
|---|---|
| `->cloud($apiKey)`, then `->run()` | `->cloud($apiKey)->dispatch()->wait()` |
| `->regions([...])` | `->cloud(regions: [...])`, with region codes such as `us-east-1` |
| `->setCloudTimeout($seconds)` | `$run->wait($seconds)` |
| `->setOnConflictPrompt(...)` | gone: a stored test with the same name is updated |
| `VoltTest\CloudRun` | `VoltTest\Cloud\CloudRun` |
| `$run->getRunId()`, `getTestId()`, `getDashboardUrl()` | `$run->id`, `$run->testId`, `$run->dashboardUrl()` |
| `$run->getStatus()` | `$run->status()`, which asks the cloud |
| `$run->isSuccessful()` | `$run->result()->passed()` |

- `dispatch()` does not wait for the run to end; 1.x's `run()` did.
- The API key is no longer part of the definition, nor are the 1.x keys `cloud`, `api_key`, `cloud_timeout`, `existing_test_id` and `skip_lookup`.
- Values for `${env.NAME}` go to `cloud(env: ['NAME' => '...'])`. They are sent with each run and never stored with the test. A local run takes them as `run(env: [...])`.
- A run stopped from the dashboard no longer throws: `wait()` returns, and the result has status `stopped` and `passed()` false. A run that aborted on a threshold has status `aborted`.
- `cloud()` needs an engine with `protocol_version` 3 or higher. The engine the SDK installs has it; an engine from `VOLTTEST_BINARY` or `PATH`, which is used first, needs it too. Otherwise, or with a 2.0 preview too old for this SDK, `dispatch()` throws an `UnsupportedByEngineException` (a `ConfigException`).
