# Examples

Small load tests, one in each folder. A folder is complete: it has the test and `app.php`, a tiny app to run the test against.

| Folder | Script | The test |
|---|---|---|
| [first-test](first-test) | `first-test.php` | opens one page |
| [log-in-once-per-user](log-in-once-per-user) | `account-page.php` | logs each virtual user in once and sends the token with every request |
| [csrf-form](csrf-form) | `contact-form.php` | opens a form, reads its CSRF token and sends the form |
| [test-data](test-data) | `products.php` | takes a row of a CSV file for each request and checks that the answer belongs to it |
| [built-in-variables](built-in-variables) | `orders-test.php` | sends a new id, an invented email address and a random quantity with each order |
| [pass-fail-limits](pass-fail-limits) | `search.php` | allows a few failed requests and limits the response time |
| [limits-in-three-places](limits-in-three-places) | `limits.php` | sets limits on the test, on a scenario and on a step |

## Run one

Copy the folder to your machine. In it, install the SDK and start the app:

```bash
composer require "volt-test/php-sdk:^2.0"
php -S 127.0.0.1:8000 app.php
```

In a second terminal, run the script of the example from the same folder. For `first-test`:

```bash
php first-test.php
```

A test takes about 10 seconds and prints nothing until it ends. The first one takes longer, because it downloads the engine.

Only test a site you own or have permission to test.

To run an example in a clone of this repository instead, run `composer install` in the clone. Then make a folder `vendor` in the folder of the example, and in it a file `autoload.php` with this one line:

```php
<?php return require __DIR__ . '/../../../vendor/autoload.php';
```

## Add one

**An example must fail when its app is broken.** A load test that passes while the app shows errors is worse than no test.

1. Make a folder with the test, an `app.php` and any data file. Keep them short: everything in them should be needed to understand the example.
2. Use the address `http://127.0.0.1:8000` and one `duration: '10s'`. The test replaces both.
3. Add a test method to [EngineExamplesSmokeTest.php](../tests/EngineExamplesSmokeTest.php). It runs your example against the working app, which has to give Passed, and against the app broken in the way your example is about, which has to give Failed.
4. Run `vendor/bin/phpunit tests/EngineExamplesSmokeTest.php`, `composer cs-check` and `composer analyze`.
5. Add the folder to the table above.
