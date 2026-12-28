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

In 2.0 a failed status check fails the run unless you pass `onFail: OnFail::Record`.

In `extractJson()` the `$.` in front of the path is optional, so `'data.token'` and `'$.data.token'` are the same path, and `'[0].id'` reads the first element of a response that is a list.

A JSON path with chained indexes such as `'rows[0][1]'`, which 1.x accepted, is now refused, as the definition format requires.

Requests now follow redirects by default, at most 10 per request, and checks and extractors see the final response. 1.x never followed them, so they saw the 3xx. A 1.x step with `validateStatus('moved', 302)` becomes `followRedirects(false)->checkStatus(302, name: 'moved')`, or should check the final page instead. `followRedirects(false)` turns following off for one step and `$test->http(followRedirects: false)` for the whole test; the step's setting wins. To follow fewer, use `followRedirects(true, max: 3)` on a step or `$test->http(maxRedirects: 3)`; a request that needs more fails with `too_many_redirects`.

Each virtual user now keeps the cookies its responses set and sends them back, by default; `$scenario->cookies(false)` turns that off. 1.x kept none unless you called `autoHandleCookies()`, which is gone. `cookies(['locale' => 'en-GB'])` on the test, a scenario or a step sets cookies to send, and a step's `clearCookies()` drops the kept ones.

`header()` replaces an earlier header of the same name in any case, so `header('accept', ...)` after `header('Accept', ...)` sends one Accept header; 1.x wrote both into the test. To send a header more than once, pass a list: `header('Accept', ['application/json', 'text/plain'])`. `host('shop.example.com')` sets the Host header.

Extractor errors are now `ConfigException` (a `VoltTestException`), thrown when you call the method; `InvalidJsonPathException` and `InvalidRegexException` are gone.

Without `engine()`, `run()` now looks for the engine in this order: the `VOLTTEST_BINARY` environment variable, then the first `volt-test` (`volt-test.exe` on Windows) on `PATH` outside Composer's bin directory, then the engine the SDK installs in Composer's bin directory. 1.x used only the last one. An engine from `VOLTTEST_BINARY` or `PATH` that can't run 2.0 definitions fails the run with an `UnsupportedByEngineException` (a `ConfigException`) that says where it was found and names the oldest engine version that works.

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
- `cloud()` needs an engine with `protocol_version` 3 or higher. The engine the SDK installs has it; an engine from `VOLTTEST_BINARY` or `PATH`, which is used first, needs it too, or `dispatch()` throws an `UnsupportedByEngineException` (a `ConfigException`).
