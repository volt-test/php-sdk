# Upgrading from 1.x to 2.0

2.0 needs PHP 8.3 or higher. Almost every method has a new name, so PHP stops an old test at `new VoltTest()`:

```
Call to private VoltTest\VoltTest::__construct() from global scope
```

Other old names give an error such as `Call to undefined method VoltTest\VoltTest::setVirtualUsers()`. Most old arguments give an error too: `post($url, $body)` gives `step 'Login': post() takes only a URL in 2.0; pass the body with json(), form() or body()`, and `run(true)` and `scenario('Buyer', 'Buys a lamp')` give a `TypeError`. To upgrade a test:

1. Run `composer require "volt-test/php-sdk:^2.0@beta"`. Once 2.0.0 is out, leave `@beta` out. A `^1.2` in your `composer.json` never updates to 2.0. 2.0 also needs the package `symfony/process`: if Composer stops because your project has an older version, add `-W`. `volt-test/laravel-performance-testing` 1.x needs SDK 1.x, so Composer can't install it together with SDK 2.0. If you use that package, stay on SDK 1.x.
2. Put `->http(followRedirects: false)` on the test. 2.0 follows redirects and 1.x did not. With this line your old status checks keep their meaning.
3. Replace the old names with the tables in [New names](#new-names), [TestResult is now Result](#testresult-is-now-result) and, for cloud tests, [Cloud runs](#cloud-runs).
4. End the script with `exit($result->passed() ? 0 : 1);`. `run()` prints Passed or Failed, but without this line the script ends with 0 also when the result is Failed.
5. Read [What behaves differently](#what-behaves-differently). A test with the new names can still give another result.

## The same test in 1.x and 2.0

Both read a `users.csv` with the columns `email` and `password`. To try them without an app of your own, start the small [practice app](https://volt-test.com/docs/php/practice-app). Its accounts are `user1@example.com` with `password1`, `user2@example.com` with `password2`, and so on.

```php
<?php
// 1.x
require __DIR__ . '/vendor/autoload.php';

use VoltTest\DataSourceConfiguration;
use VoltTest\VoltTest;

$test = new VoltTest('Orders');
$test->setVirtualUsers(3)->setDuration('10s');

$buyer = $test->scenario('Buyer');
$buyer->autoHandleCookies()->setThinkTime('1s');
$buyer->setDataSourceConfiguration(new DataSourceConfiguration('users.csv', 'sequential', true));

$buyer->step('Login')
    ->post('http://127.0.0.1:8000/api/login', '{"email":"${email}","password":"${password}"}')
    ->header('Content-Type', 'application/json')
    ->validateStatus('logged in', 200)
    ->extractFromJson('token', 'token');

$buyer->step('Orders')
    ->get('http://127.0.0.1:8000/orders')
    ->header('Authorization', 'Bearer ${token}')
    ->validateStatus('orders', 200);

$result = $test->run(true);

echo $result->getP95ResponseTime(), "\n";
exit($result->getFailedRequests() === 0 ? 0 : 1);
```

```php
<?php
// 2.0
require __DIR__ . '/vendor/autoload.php';

use VoltTest\Data\Csv;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

$test = VoltTest::create('Orders')
    ->target('http://127.0.0.1:8000') // the address of your app
    ->http(followRedirects: false)
    ->load(Load::constant(virtualUsers: 3, duration: '10s'));

$buyer = $test->scenario('Buyer')
    ->thinkTime('1s')
    ->data(Csv::file('users.csv', mode: 'sequential', header: true));

$buyer->step('Login')
    ->post('/api/login')
    ->json(['email' => '${email}', 'password' => '${password}'])
    ->checkStatus(200, name: 'logged in')
    ->extractJson('token', 'token', required: true);

$buyer->step('Orders')
    ->get('/orders')
    ->header('Authorization', 'Bearer ${token}')
    ->checkStatus(200, name: 'orders');

$result = $test->run();

exit($result->passed() ? 0 : 1);
```

## Old habits that give no error

PHP does not stop these lines. The test runs, but it does something else.

| You write | What 2.0 does | Write this |
|---|---|---|
| `->checkStatus(200)` for a page that redirects | follows the redirect, so a login page that answers 200 passes | `->http(followRedirects: false)` on the test |
| `->target($url, '60s')` | ignores `'60s'` | `->target($url)->http(idleTimeout: '60s')` |
| `->scenario('Buyer', '12')` | uses a description that is a number as the weight, unless the file has `strict_types=1` | `->scenario('Buyer', description: '12')` |
| a scenario without `->autoHandleCookies()` | sends cookies back inside an iteration | `->cookies(false)` on the scenario |
| an extractor without `required: true` | lets the request pass when the value is missing, and the next step sends an empty one | `required: true` on the extractor |
| `$result instanceof TestResult` | is always false, because this class is gone, so an `exit(1)` that depends on it never runs | `$result->passed()`, without the `instanceof` |
| `$scenario instanceof Scenario` | is always false, because `scenario()` returns a `ScenarioBuilder` | `$scenario instanceof ScenarioBuilder` |
| `catch (InvalidJsonPathException $e)` or `catch (InvalidRegexException $e)` | never catches anything, because these classes are gone | `catch (VoltTestException $e)` |
| `$test->run();` as the last line | prints the result, but ends with 0, also when the result is Failed | `$result = $test->run();` and `exit($result->passed() ? 0 : 1);` |

## New names

`VoltTest`, `Step` and `Platform` are `final`: you can't extend them, or replace them with a mock in your tests.

### Test

| 1.x | 2.0 |
|---|---|
| `new VoltTest('Orders', 'Peak hour')` | `VoltTest::create('Orders', 'Peak hour')` |
| `->setName('Orders')`, `->setDescription('Peak hour')` | no change |
| `->target($url)` | no change, but a URL with a query string or a `#fragment` is refused; a step can now use a path, such as `->get('/orders')` |
| `->target($url, '60s')` | `->target($url)->http(idleTimeout: '60s')` |
| `->setIdleTimeout('60s')`, `->setTarget('60s')` | `->http(idleTimeout: '60s')` |
| `->setHttpTimeout('10s')` | `->http(timeout: '10s')` |
| `->setHttpDebug(true)` | `->http(debug: true)`; `run()` does not show the details that 1.x printed with `run(true)`, but `$result->errors` says why requests failed |
| `->scenario('Buyer', 'Buys a lamp')` | `->scenario('Buyer', description: 'Buys a lamp')` |
| `->run(true)` | `->run()`, which shows one line of progress and then prints a short result; for the numbers in code `->run(fn (Progress $p) => ...)`, see [What run() prints](#what-run-prints) |
| `->run()`, `->run(false)` | `->run(printResult: false)`; `->run()` alone now shows progress and prints a short result |
| `->cloud($apiKey)`, `->regions([...])`, `->setCloudTimeout(900)`, `->setOnConflictPrompt(...)` | see [Cloud runs](#cloud-runs) |

### Load

| 1.x | 2.0 |
|---|---|
| `->setVirtualUsers(10)`, `->setDuration('1m')`, `->setRampUp('10s')` | `->load(Load::constant(virtualUsers: 10, duration: '1m', rampUp: '10s'))` |
| `->stage('5m', 100)` | `->load(Load::stages()->rampTo(100, over: '5m'))`: users first, then time |
| `->stage('10m', 100)` after 100 users | `->hold('10m')`, or another `->rampTo(100, over: '10m')` |
| `->hasStages()` | gone |

- `Load` is `VoltTest\Load\Load`. Without `duration:`, each virtual user still runs its scenario once.
- `rampTo()` and `hold()` return a new object. In a loop, keep it: `$load = $load->rampTo($users, over: '1m');`.

### Scenario

| 1.x | 2.0 |
|---|---|
| `->setWeight(70)` | `->scenario('Buyer', weight: 70)` |
| `->setThinkTime('2s')` | `->thinkTime('2s')`; `'150ms'` and a random `'1s-3s'` work too |
| `->autoHandleCookies()` | remove it, see [Every iteration is a new visitor](#every-iteration-is-a-new-visitor) |
| a scenario without `->autoHandleCookies()` | `->cookies(false)`; without it, cookies are sent back |
| `->setDataSourceConfiguration(new DataSourceConfiguration($file, 'unique', true))` | `->data(Csv::file($file, mode: 'unique', header: true))`; `Csv` is `VoltTest\Data\Csv` |
| `->step('Login')`, `->getWeight()` | no change; `getWeight()` is null when you gave no weight |
| `->toArray()` | same name, but the array has the 2.0 keys |
| `VoltTest\Scenario` as a type, or `new Scenario('Buyer')` | `VoltTest\ScenarioBuilder`, which `$test->scenario('Buyer')` returns |

- Give every scenario a weight, or none. In 1.x a scenario without a weight had 100.
- In a test with several scenarios, 1.x never ran the last scenario when its weight was 1, for example with the weights 3 and 1. 2.0 runs it, so your app can get requests it did not get before.
- With small weights, the mix changes too: 1.x ran the first scenario too often and the last one too rarely. The weights 1 and 3 gave about half and half, and 3 and 2 about 4 to 1. 2.0 follows the weights. With weights such as 70 and 30, the difference is too small to see.
- Two scenarios in a test, two steps in a scenario and two checks in a step can no longer have the same name.

### Step

| 1.x | 2.0 |
|---|---|
| `->get($url)`, `->delete($url)`, `->head($url)`, `->options($url)` | no change |
| `->post($url, $body)`, `->put($url, $body)`, `->patch($url, $body)` | `->post($url)->json($body)` for JSON, and the same for `put()` and `patch()`; for a form, see below |
| `->header('Accept', 'text/html')` | no change, but see [Headers and large responses](#headers-and-large-responses) |
| `->validateStatus('ok', 200)` | `->checkStatus(200, name: 'ok')` |
| `->extractFromJson('token', 'data.token')` | `->extractJson('token', 'data.token', required: true)` |
| `->extractFromHeader('sid', 'X-Session-Id')` | `->extractHeader('sid', 'X-Session-Id', required: true)` |
| `->extractFromCookie('session', 'PHPSESSID')` | `->extractCookie('session', 'PHPSESSID', required: true)` |
| `->extractFromRegex('csrf', 'name="_token" value="([^"]+)"')` | `->extractRegex('csrf', 'name="_token" value="([^"]+)"', required: true)` |
| `->extractFromHtml('id', 'a.product', 'data-id')` | `->extractHtml('id', 'a.product', attribute: 'data-id', required: true)` |
| `->setThinkTime('1s')` | `->thinkTime('1s')` |
| `->toArray()` | same name, but the array has the 2.0 keys |

- **Missing values:** in 1.x a request failed when an extractor found nothing, and `required: true` keeps that. It also ends the iteration there; in 1.x the next step still ran. Leave it out when the value may be missing; an empty value is then sent. A JSON `null` now counts as missing; 1.x sent the text `<nil>`.
- **JSON bodies:** `json()` sends your old string exactly as written. It also takes an array, but that can send something else: in `json(['id' => '${id}'])` a number from a CSV file becomes the text `"7"`, and `json([])` sends `[]`, not `{}`.
- **Form bodies:** `body($body, contentType: 'application/x-www-form-urlencoded')` sends your old string. `form(['q' => 'desk lamp'])` takes plain values and URL-encodes them. All three methods set the `Content-Type`, so you can remove your own `header()` line when it has the same value. Keep any other value, such as `application/vnd.api+json`: your own header wins.
- **JSON paths:** `'data.token'` and `'$.data.token'` are the same, and `'[0].id'` reads the first element of a list. A path with two indexes in a row, such as `'rows[0][1]'`, is refused.
- **Fixed text:** a `${...}` in a JSON path, a CSS selector or an attribute is refused, because the engine would look for that text as written.
- **Exceptions:** a wrong JSON path throws `ConfigException`, a `VoltTestException`, and a wrong regular expression makes `run()` throw `EngineException`. `InvalidJsonPathException` and `InvalidRegexException` are gone.

## TestResult is now Result

`run()` returns a `VoltTest\Result\Result`. In the table, `->summary` is `$result->summary`.

| 1.x getter | 2.0 replacement |
|---|---|
| `getDuration()` | `$result->duration` |
| `getTotalRequests()` | `->summary->requests` |
| `getSuccessRate()` | `100 - $result->summary->errorRate` |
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

- **Times** are `VoltTest\Duration` objects. When no request finished, `max` and the percentiles are null, and `min` and `avg` are 0. `(string)` gives text such as `51.679ms` or `1s502ms`. Compare with `toMilliseconds()`, which gives a number, never with the text.
- **The success rate:** decide with `$result->passed()`, not with an old line such as `if ($result->getSuccessRate() < 99) { exit(1); }`. When no request finished, `errorRate` is 0, so the new code gives 100 where 1.x gave 0, and the script no longer ends with 1. `passed()` is false there. This happens when an app never answers and the [stop grace](#start-and-end-of-a-test) is shorter than the request timeout.
- **`$result->duration`** is the time from start to end, so it includes any stop grace. `->summary->rps` divides by that whole time.
- **`toArray()` is the engine's result document**, with keys such as `summary.p95_latency_ms`. The 1.x keys, such as `responseTime.p95`, are gone.
- **A Failed test** returns a `Result` with `passed()` false; `run()` does not throw for it. `failures()` lists the limits and checks that failed. It can be empty, so decide with `passed()`.
- **`$result->errors`** says why requests failed. `run()` prints the most frequent errors, such as `1x [Orders] GET http://127.0.0.1:8000/orders: http_500`. The `message` of an error has the whole address, so it can hold a password or a token that `run()` does not print.

### What run() prints

`run(true)` is gone. When the test ends, `run()` prints a short result: Passed or Failed, why, and the main numbers. Nothing is printed in a web request under PHP-FPM, Apache or FrankenPHP. While the test runs, one line on stderr says how it is going, such as `Shop: 12s of 1m, 20 users, 35 requests per second, 0 failed`. It is gone before the result is printed, and it is never part of stdout. In a CI log or a file, a test of 30 seconds or more gets one such line a minute instead. In a PHPUnit or Pest test there is no line.

`run(printResult: false)` turns both off. Use that in:

- a script whose output another program reads, such as JSON
- a cron job, because cron mails what is printed, the line on stderr too
- a tool that treats any text on stderr as a failure, such as a CI step with "fail on stderr"
- a worker that runs for a long time and writes its own messages
- a request in Octane with Swoole or RoadRunner, which PHP runs as a command line script

The text is for people, and its words can change in any version, so don't read it in code as you may have done with `getRawOutput()`: use `$result`. An address is printed without its user name and password, and without what follows `?` or `#`. The message of an exception shows it the same way. When it isn't clear where a password ends, only `https://...` is printed. In a user name or password, write `/`, `?` and `#` as `%2F`, `%3F` and `%23`: an address with a raw one doesn't work anyway. A secret in the path, such as `/reset/abc123`, does show, and so can the value that a check without a `name:` expects. Write a secret as `${env.NAME}` and pass it with `run(env: [...])`: then `${env.NAME}` is printed and not its value, except the host of an address, which some connection errors name. A secret never belongs in the host.

For the numbers in code, pass a function. It gets a `Progress` about once a second and takes the place of the line:

```php
use VoltTest\Result\Progress;

$result = $test->run(fn (Progress $p) => printf("%s  users: %d\n", $p->elapsed, $p->activeVirtualUsers));
```

To print only the result, without the line, use `run(onProgress: fn () => null)`.

## What behaves differently

### One failed request makes the result Failed

In 1.x a failed request was only counted, and your script decided. 2.0 adds a pass/fail limit, called a threshold, to every test without an error limit of its own: `failed < 1`. With one failed request, the test still runs to its end, and then `$result->passed()` is false.

A request fails when:

- its status is not expected. Without a status check, 200 to 399 is expected; 1.x accepted 200 to 499. So **a 404, 419 or 429 is now a failed request**. Where that answer is right, use `checkStatus(404)` on the step, or a list such as `checkStatus([201, 409])`. `checkStatus(503)` makes a 503 a success; 1.x failed it even with `validateStatus('down', 503)`. For the whole test, use `$test->expectedStatuses([200, 404])`.
- no answer comes back before its timeout, or the connection is refused or dropped.
- a check with `onFail: OnFail::Fail` or `OnFail::Abort` fails on it, or a value with `required: true` is missing.

To allow failed requests, set your own `error_rate` or `failed` limit on the test. A limit on a scenario or a step is checked too, but the added `failed < 1` stays.

- **To allow a few**, use `$test->thresholds(['error_rate < 1%'])` with `$test->expectedStatuses([200])`. Leave `checkStatus()` and `required: true` out of the steps that may fail: one failure of either makes the result Failed, whatever your limit. A step where another status is right keeps its own check, such as `checkStatus(302)` for a login.
- **To allow all**, for a stress test, use `error_rate <= 100%`, and write status checks as `checkStatus(200, onFail: OnFail::Record)`; `OnFail` is `VoltTest\OnFail`. Leave `required: true` out there too. A test where no request got any answer is still Failed.

### Other checks are only counted

2.0 can also check the body, headers and more. When such a check fails, the result can still pass. There are two ways to make it matter:

- `$step->checkBodyContains('Order 1001', onFail: OnFail::Fail)`: one failure makes the result Failed.
- `$test->thresholds(['check_rate > 95%'])`: more than 95% of all checks must pass.

### Redirects are followed

1.x never followed a redirect, so a step saw the 302. 2.0 follows it, and checks and extractors see the last page. When a logged-out visitor is sent to a login page, that page answers 200 and `checkStatus(200)` passes. `$test->http(followRedirects: false)` keeps the 1.x behaviour, and `validateStatus('moved', 302)` is then `checkStatus(302, name: 'moved')`.

Remove that line when you want the final page, or put `followRedirects()` on one step. Then also check a text that only the right page has: `checkBodyContains('Your orders', onFail: OnFail::Fail)`. If you know no such text, check the whole address with `checkFinalUrl()`. `checkFinalUrlContains('/orders')` isn't enough: it also accepts a login page at `/login?next=/orders`.

### Every iteration is a new visitor

An iteration is one pass of a virtual user through the steps of a scenario.

- **Cookies** are sent back inside an iteration, and the next one starts without them. 1.x sent none, or, with `autoHandleCookies()`, kept one session per virtual user for the whole test. With `$scenario->cookies(false)`, 2.0 sends none back. A cookie goes only to the host and path it was set for, until it expires or is deleted. 1.x sent it to every address, also after the app deleted it.
- **Extracted values** are gone in the next iteration, and other scenarios only see those of a `runOnce()` scenario. 1.x kept them for the whole test, in every scenario.
- **You can remove** a logout step that only ended the session, and a `Cookie` header you built from `extractFromCookie()`.

**To log in once per virtual user**, put `oncePerVu()` on the login step:

```php
$buyer->step('Login')->post('/api/login')->json(['email' => '${email}', 'password' => '${password}'])
    ->checkStatus(200)->extractJson('token', 'token', required: true)->oncePerVu();
```

Its scenario then keeps all cookies, and the values that `oncePerVu()` steps extract, for each virtual user. A condition can't replace it, and no error tells you why: with `onlyIf('iteration == 0')` later iterations are logged out, and with `skipIf('token != ""')` the login runs in every iteration.

**To share one login between scenarios**, log in from a `runOnce()` scenario:

```php
$test->scenario('Login')->runOnce()->step('Login')->post('/login')
    ->json(['email' => 'ann@example.com', 'password' => 'secret1'])
    ->checkStatus(200)->extractCookie('sid', 'sid', required: true);

$buyer = $test->scenario('Buyer')->cookies(['sid' => '${sid}']);
```

Put `cookies()` on each of the other scenarios, not on the test: the login itself would then send the text `sid=${sid}`. When this login fails, the load does not start and `run()` throws an `EngineException`. VoltTest Cloud refuses `runOnce()` scenarios. There, give each scenario its own `oncePerVu()` login.

**To read several pages**, repeat the step inside one iteration, because the next iteration starts from page one again:

```php
use VoltTest\OnFail;

$test->vars(['next' => '1']);
$buyer->step('Orders')->get('/orders?page=${next}')
    ->checkJsonExists('orders', onFail: OnFail::Fail)
    ->extractJson('next', 'next') // not required: the last page has none
    ->repeat(until: 'next == ""', max: 20);
```

### Values that are missing

When no step has set `${name}` in this iteration, 2.0 sends the text `${name}` as written; 1.x sent nothing. In a URL path it arrives as `$%7Bname%7D`, in a `form()` field as `%24%7Bname%7D`. `$test->vars(['name' => 'lamp'])` sets a default for this case. When an extractor without `required: true` found nothing, an empty value is sent.

### What the app gets

With the same test, your app can get other data than from 1.x:

- **Numbers from JSON:** 1.x sent `1234567` as `1.234567e+06` and `19.90` as `19.9`. 2.0 sends them as they came.
- **Cookie values:** `extractCookie()` decodes `a%20b` to `a b`; 1.x did not.
- **A `$` without a `{`:** 1.x dropped it and the text after it, up to and with the next `}`, or to the end when there was none. The body `{"price":"$5"}` was sent as `{"price":"`, and the address `/orders?$top=5` as `/orders?`. 2.0 sends them as written.

### Start and end of a test

- **Start:** a test with stages starts with 1 virtual user; 1.x started with 0, as `Load::stages(initialVirtualUsers: 0)` does.
- **End:** 1.x stopped at once and did not count requests that were still waiting. 2.0 gives each virtual user up to 30 seconds, the stop grace, to finish its iteration, so a test can take longer than its duration. `Load::constant(virtualUsers: 10, duration: '1m', stopGrace: '0s')` stops at once.
- **Cut off:** a request that is still waiting after that does not count as failed. So a test can pass when a page that never answers is first requested after the test's duration, or when the stop grace is short. Set a request timeout well below the stop grace, such as `$test->http(timeout: '5s')`; the default is 30 seconds. `$result->summary->interruptedIterations` is the number of iterations that were cut off. The limit `interrupted_iterations < 1` makes the result Failed when there is one. Leave it out when an iteration normally takes longer than the stop grace.

### Errors and exit codes

- **A test that the engine can't run**, for example with a wrong regular expression: `run()` throws an `EngineException`. 1.x printed the error and returned a result with 0 requests and 0 failed, so a script could end with 0.
- **Ctrl-C:** a script no longer ends with 0, as it did in 1.x. On Linux and macOS with `ext-pcntl`, `run()` prints the result so far and throws a `RunStoppedException`.

### Response times

A response time now includes the download of the answer. 1.x stopped the clock when the answer started, so a page with a large or slow body shows higher times in 2.0. Look again at limits you took from 1.x results, such as `p95 < 500ms`. To limit only the wait until the answer starts, use `$test->thresholds(['ttfb_p95 < 200ms'])`.

### Headers and large responses

- `header()` replaces an earlier header of the same name, also when upper and lower case differ. In 1.x, two spellings of one name could send either value.
- `header('Host', 'shop.example.com')` is now sent; 1.x ignored it.
- When a response is larger than 1 MiB, about one million bytes, every check of its content fails and every extractor finds nothing, also for text at the start. 1.x read all of it. For such a page, use `$test->http(maxBodySize: '5MB')`.

### PHP warnings no longer stop the script

The SDK no longer changes PHP's error handling. In 1.x a PHP warning after `new VoltTest()`, such as a missing file in `file_get_contents()`, stopped the script. In 2.0 PHP prints the warning and goes on. So when `order.json` is missing, `->json(file_get_contents('order.json'))` now sends an empty body, unless your PHP file has `strict_types=1`.

### The engine

The engine is the program that sends the requests. 1.x installed it in `new VoltTest()`. 2.0 looks for it at the first `run()`, in this order:

1. the path in the environment variable `VOLTTEST_BINARY`
2. the first `volt-test` (`volt-test.exe` on Windows) on `PATH`, outside `vendor/bin`
3. `vendor/bin`, where `run()` downloads it when it is missing or has another version

- An engine from `VOLTTEST_BINARY` or `PATH` that is too old gives an `UnsupportedByEngineException`, which names the oldest version that works.
- A failed install is now a `VoltTest\Exceptions\EngineInstallException`, not a `\RuntimeException`. Catch it around `run()`, not around the line that creates the test.
- The PHP extension `ext-filter` and the package `symfony/process` are now required, and `ext-pcntl` is optional: on Linux and macOS it lets Ctrl-C stop the engine cleanly.

## Cloud runs

In 1.x, `run()` after `cloud($apiKey)` started a cloud run and waited for it. In 2.0, `run()` is always local, and `cloud()` returns a client that starts the run. `wait()` prints the result when the run ends:

```php
// cloud() reads the key from the environment variable VOLTTEST_API_KEY
$run = $test->cloud()->dispatch();
echo $run->dashboardUrl(), "\n";
$result = $run->wait('15m')->result(); // VoltTest\Result\Result
exit($result->passed() ? 0 : 1);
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
| `$run->isSuccessful()` | `$run->wait()->result()->passed()` |

- `dispatch()` does not wait for the end of the run. `wait()` does, for up to 30 minutes unless you pass a time. Then it prints the same short result as `run()`, with the link to the run in the last line. While it waits, a line on stderr says whether servers are starting or the run is going. `wait(printResult: false)` turns both off. `result()` throws until `wait()` has returned.
- Don't run one test with both versions. Once 2.0 has run it in the cloud, 1.x can't update it any more. Give the 1.x test another name.
- If the stored test has regions, from `regions()` in 1.x or from the dashboard, name them in `cloud()` too. Without them, `dispatch()` refuses the test.
- The cloud exceptions, such as `PlanLimitException`, keep their names. `dispatch()` and `wait()` throw them now.
- A run stopped from the dashboard no longer throws. `wait()` returns, and the result has status `stopped` and `passed()` false. When the run had no result yet, `wait()` throws a `RunStoppedException`.
- `cloud()` no longer changes what `run()` does. If you call `cloud()`, don't keep what it returns, and then call `run()`, you get a `ConfigException`.

## Scenarios as classes

New in 2.0, and optional: a scenario can be a class, so several tests can use it.

```php
use VoltTest\Scenario;
use VoltTest\Steps;

final class VisitorScenario extends Scenario
{
    public function steps(Steps $s): void
    {
        $s->step('Home')->get('/')->checkStatus(200);
    }
}
```

Add it to a test with `$test->scenarios([VisitorScenario::class])`. The [README](README.md#scenarios-as-classes) shows how to share steps and run one class alone.
