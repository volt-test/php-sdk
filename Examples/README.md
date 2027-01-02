# Examples

Small load tests, one topic in each folder, and the practice app: a small shop in one PHP file, without a database. All tests pass on it as they are.

| Folder | Script | The test |
|---|---|---|
| this one | [shop-test.php](shop-test.php) | opens two pages; it is the first test in the [README](../README.md) of the SDK |
| [first-test](first-test) | `first-test.php` | opens one page |
| [log-in-once-per-user](log-in-once-per-user) | `account-page.php` | logs each virtual user in once, with a form that has a CSRF token, and opens the account page |
| | `account-api.php` | logs each virtual user in once at an API and sends the token with every request |
| [csrf-form](csrf-form) | `contact-form.php` | opens a form, reads its CSRF token and sends the form |
| [test-data](test-data) | `products.php` | takes a row of a CSV file for each request and checks that the answer belongs to it |
| [built-in-variables](built-in-variables) | `variables-test.php` | sends a new id, an invented email address and a random quantity with each order |
| [pass-fail-limits](pass-fail-limits) | `offers.php` | allows a few failed requests and limits the response time |
| [limits-in-three-places](limits-in-three-places) | `limits.php` | sets limits on the test, on a scenario and on a step |

## Run one

Save [practice-app.php](practice-app.php) and the files of one example in a folder of your own. In this folder, install the SDK:

```bash
composer require "volt-test/php-sdk:^2.0@beta"
```

Start the practice app and leave it running:

```bash
php -S 127.0.0.1:8000 practice-app.php
```

Run the test in a second terminal, in the same folder. For `first-test`:

```bash
php first-test.php
```

The test runs for 10 seconds. One line says how it is going, and when the test ends, the result takes its place. The first run takes longer: it also downloads the engine, the program that sends the requests, so it needs internet access.

To test your own app instead, put its address in `target()`. Only test a site you own or have permission to test.

To run an example in a clone of this repository, run `composer install` in the clone and start the practice app in `Examples`. Then make a folder `vendor` in the folder of the example, and in it a file `autoload.php` with this one line:

```php
<?php return require __DIR__ . '/../../../vendor/autoload.php';
```

For `shop-test.php`, make the folder `vendor` in `Examples` itself, and leave out one `../`.

## Add one

**An example must fail when the app is broken.** A load test that passes while the app shows errors is worse than no test.

1. Make a folder with the test and any data file. Keep them short: everything in them should be needed to understand the example. Give the script a name that no other example has.
2. Use the address `http://127.0.0.1:8000` and one `duration: '10s'`. The test suite replaces both. Write time limits as in the other examples, such as `'p95 < 500ms'`: where your example has to pass, the test suite loosens them, so that a slow machine doesn't fail it.
3. Add a test method named after the script to [EngineExamplesSmokeTest.php](../tests/EngineExamplesSmokeTest.php). It runs your example on the practice app, which has to give Passed, and on the practice app broken in the way your example is about, which has to give Failed. What breaks it goes into [changed-practice-app.php](../tests/fixtures/changed-practice-app.php), not into this folder.
4. Run `vendor/bin/phpunit tests/EngineExamplesSmokeTest.php`, `composer cs-check` and `composer analyze`.
5. Add the script to the table above.
