<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\ExampleApp;
use Tests\Support\LocalServer;
use Tests\Support\Visitor;

/**
 * Real runs of the examples in Examples/, on the engine Composer installed in vendor/bin. Each example
 * runs on the practice app, which has to give Passed, and on the practice app broken in each way the
 * example is about, which has to give Failed. fixtures/changed-practice-app.php breaks it.
 *
 * An example runs from a copy of its folder with another address and duration, and in one test with
 * more virtual users. Where it has to pass, the copy also has looser time limits. For a new example,
 * add a test method named after its script.
 */
#[Group('engine-smoke')]
class EngineExamplesSmokeTest extends TestCase
{
    private const EXAMPLES = __DIR__ . '/../Examples';

    private const PRACTICE_APP = self::EXAMPLES . '/practice-app.php';

    private const UNCHANGED = 'the practice app is unchanged';

    private string $dir;

    /** @var list<LocalServer> */
    private array $servers = [];

    /** @var array<string, Process> */
    private array $runs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/volt-test-examples-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach ($this->runs as $run) {
            $run->stop();
        }
        foreach ($this->servers as $server) {
            $server->stop();
        }
        self::remove($this->dir);
        parent::tearDown();
    }

    public function testShopTest(): void
    {
        $this->runExample(
            'shop-test.php',
            passes: [self::UNCHANGED => new ExampleApp(
                self::visitShop(...),
                '200 <h1>Bestsellers</h1>, 200 <h1>Offers of the day</h1>',
                // All users start within the ramp-up of 1 second, and each one finishes one iteration.
                duration: '1.5s',
            )],
            fails: [
                'the bestsellers answer 500' => new ExampleApp(
                    self::visitShop(...),
                    '500 Something went wrong, 200 ',
                    prints: 'Visitor/Bestsellers: check "status in [200]" failed',
                ),
                'the offers answer 500' => new ExampleApp(
                    self::visitShop(...),
                    '200 <h1>Bestsellers</h1>, 500 Something went wrong',
                    prints: 'Visitor/Offers: check "status in [200]" failed',
                ),
            ],
        );
    }

    /**
     * The README changes 5 virtual users to 100, and then the test fails on the unchanged app.
     */
    public function testShopTestFailsWith100VirtualUsers(): void
    {
        $this->runExample(
            'shop-test.php',
            passes: [],
            // No reason is checked, as it depends on the machine. A slow one is over the limit of 300 ms.
            // On a fast one, each user opens the offers twice, and request 200 gets a 500.
            fails: [self::UNCHANGED => new ExampleApp(
                self::visitShop(...),
                '200 <h1>Bestsellers</h1>, 200 <h1>Offers of the day</h1>',
                prints: [],
                duration: '5s',
                virtualUsers: 100,
            )],
        );
    }

    public function testFirstTest(): void
    {
        $visit = static fn (Visitor $visitor): string => $visitor->get('/');

        $this->runExample(
            'first-test/first-test.php',
            passes: [self::UNCHANGED => new ExampleApp($visit, '200 <h1>Welcome to the shop</h1>')],
            fails: ['the home page answers 500' => new ExampleApp(
                $visit,
                '500 Something went wrong',
                prints: 'http_500: check failed: status in [200]',
            )],
        );
    }

    public function testAccountPage(): void
    {
        $logIn = static fn (Visitor $visitor, int $user = 1): string => self::sendForm($visitor, '/login', [
            'email' => "user{$user}@example.com",
            'password' => "password{$user}",
        ]);
        $openAccount = static fn (Visitor $visitor): string => $logIn($visitor) . ', ' . $visitor->get('/account');
        $account = '200 <h1>Your account</h1><p>user1@example.com</p>';

        $this->runExample(
            'log-in-once-per-user/account-page.php',
            // Long enough for a second iteration, which uses the session of the first.
            passes: [
                self::UNCHANGED => new ExampleApp($openAccount, "{$account}, {$account}", duration: '3.5s'),
                'each account can log in only once' => new ExampleApp(
                    // Users 1 to 5 have to stay unused for the run.
                    static fn (Visitor $visitor): string => substr($logIn($visitor, 9), 0, 25) . ', ' . $logIn($visitor, 9),
                    '200 <h1>Your account</h1>, 200 <form method="post">',
                    duration: '3.5s',
                ),
            ],
            fails: [
                'the login leads back to the form' => new ExampleApp(
                    $logIn,
                    '200 <form method="post">',
                    prints: 'Customer/Log in: check "url equals "http',
                ),
                'the app forgets who is logged in' => new ExampleApp(
                    $openAccount,
                    $account . ', 200 <form method="post">',
                    prints: 'Customer/Account: check "url equals "http',
                ),
            ],
        );
    }

    public function testAccountApi(): void
    {
        $logIn = static fn (Visitor $visitor, int $user = 1): string => $visitor->post(
            '/api/login',
            "{\"email\":\"user{$user}@example.com\",\"password\":\"password{$user}\"}",
        );
        $openAccount = static function (Visitor $visitor) use ($logIn): string {
            preg_match('/^200 {"token":"(.+)"}$/', $logIn($visitor), $match);

            return $visitor->get('/api/account', ['Authorization: Bearer ' . ($match[1] ?? '')]);
        };

        $this->runExample(
            'log-in-once-per-user/account-api.php',
            // Long enough for a second iteration, which uses the token of the first.
            passes: [
                self::UNCHANGED => new ExampleApp($openAccount, '200 {"email":"user1@example.com"}', duration: '2.5s'),
                'each account can log in only once' => new ExampleApp(
                    // Users 1 to 5 have to stay unused for the run.
                    static fn (Visitor $visitor): string => $logIn($visitor, 9) . ', ' . $logIn($visitor, 9),
                    '200 {"token":"token-9"}, 401 ',
                    duration: '2.5s',
                ),
            ],
            fails: [
                'the login answers 500' => new ExampleApp(
                    $logIn,
                    '500 Something went wrong',
                    prints: 'Customer/Log in: check "status in [200]" failed',
                ),
                'the app refuses the token' => new ExampleApp(
                    $openAccount,
                    '401 {"error":"Please log in"}',
                    prints: 'Customer/Account: check "status in [200]" failed',
                ),
            ],
        );
    }

    public function testContactForm(): void
    {
        $sendForm = static fn (Visitor $visitor): string => self::sendForm($visitor, '/contact', ['message' => 'Hello']);

        $this->runExample(
            'csrf-form/contact-form.php',
            passes: [self::UNCHANGED => new ExampleApp($sendForm, '200 <h1>Thank you for your message</h1>')],
            fails: [
                'the app keeps no sessions' => new ExampleApp(
                    $sendForm,
                    '419 Page expired',
                    prints: 'Visitor/Send the form: check "status in [200]" failed',
                ),
                'the app sends the visitor back to the form' => new ExampleApp(
                    $sendForm,
                    '200 <form method="post">',
                    prints: 'Visitor/Send the form: check "body contains "Thank you"" failed',
                ),
            ],
        );
    }

    public function testProducts(): void
    {
        $openSecond = static fn (Visitor $visitor): string => $visitor->get('/api/products/2');

        $this->runExample(
            'test-data/products.php',
            passes: [self::UNCHANGED => new ExampleApp($openSecond, '200 {"id":2,"title":"Office chair"}')],
            fails: ['every answer is the first product' => new ExampleApp(
                $openSecond,
                '200 {"id":1,"title":"Desk lamp"}',
                prints: 'Visitor/Product: check "is the right product" failed',
            )],
        );
    }

    public function testVariablesTest(): void
    {
        // Two orders with ids of their own, then the first one again.
        $order = static fn (Visitor $visitor): string => implode(' ', array_map(
            static fn (string $id): string => substr($visitor->post('/api/orders', "{\"id\":\"{$id}\"}"), 0, 3),
            ['order-1', 'order-2', 'order-1'],
        ));

        $this->runExample(
            'built-in-variables/variables-test.php',
            passes: [self::UNCHANGED => new ExampleApp($order, '201 201 409')],
            fails: ['the app reads the same id from every order' => new ExampleApp(
                $order,
                '201 409 409',
                prints: 'http_409: check failed: status in [201]',
            )],
        );
    }

    public function testOffers(): void
    {
        $open = static fn (int $times): \Closure => static function (Visitor $visitor) use ($times): string {
            $statuses = [];
            for ($i = 0; $i < $times; $i++) {
                $statuses[] = substr($visitor->get('/offers'), 0, 3);
            }

            return json_encode(array_count_values($statuses), JSON_THROW_ON_ERROR);
        };

        $this->runExample(
            'pass-fail-limits/offers.php',
            // The app fails request 200 here, and then number 101 of the run, or number 200 when the run
            // starts more than 2 seconds later. 4 seconds give almost 400 requests, and half of them are
            // enough. So one or two fail, and always less than 1%.
            passes: [self::UNCHANGED => new ExampleApp($open(299), '{"200":298,"500":1}', prints: ' failed (0.', duration: '4s')],
            fails: [
                '5% of the answers are a 500' => new ExampleApp(
                    // Request 40 fails too. It is the first of the run, so a slow machine also gets there.
                    $open(39),
                    '{"200":38,"500":1}',
                    prints: 'error_rate < 1% (actual ',
                ),
                'every answer needs 600 ms' => new ExampleApp(
                    self::timed('/offers'),
                    '200 <h1>Offers of the day</h1> after more than 500 ms',
                    prints: 'p95 < 500ms (actual ',
                ),
            ],
        );
    }

    public function testLimits(): void
    {
        $this->runExample(
            'limits-in-three-places/limits.php',
            // rps counts only the requests that end within the duration, so a slow answer has to fit in.
            passes: [self::UNCHANGED => new ExampleApp(self::timed('/'), '200 <h1>Welcome to the shop</h1>', duration: '3s')],
            fails: ['the home page needs 800 ms' => new ExampleApp(
                self::timed('/'),
                '200 <h1>Welcome to the shop</h1> after more than 500 ms',
                // The app answers one request at a time, so the 5 users wait 0.8 to 4 seconds. With the
                // pause, an iteration takes 3.4 seconds on average.
                prints: ['p95 < 500ms (actual ', 'rps >= 4 (actual ', 'Visitor: iteration_duration < 3s (actual ', 'Visitor/Home page: p99 < 1s (actual '],
            )],
        );
    }

    public function testEveryExampleHasATest(): void
    {
        $tested = [];
        foreach ([self::EXAMPLES, ...self::foldersIn(self::EXAMPLES)] as $folder) {
            $scripts = array_diff(glob($folder . '/*.php') ?: [], [self::PRACTICE_APP]);
            $this->assertNotSame([], $scripts, basename($folder) . ' has no script');
            foreach ($scripts as $script) {
                $example = 'Examples' . substr($script, strlen(self::EXAMPLES));
                $test = 'test' . str_replace('-', '', ucwords(basename($script, '.php'), '-'));
                $this->assertTrue(method_exists($this, $test), "{$example} needs a {$test}() here");
                $this->assertArrayNotHasKey($test, $tested, "{$example} needs a name that no other example has");
                $tested[$test] = $example;
            }
        }

        $this->assertNotSame([], $tested);
    }

    public function testThePracticeAppRunsOnlyOnPhpsBuiltInServer(): void
    {
        $run = new Process(
            [PHP_BINARY, '-r', 'register_shutdown_function(static fn () => print http_response_code()); require $argv[1];', self::PRACTICE_APP],
            env: self::tempFolder($this->dir),
        );
        $run->mustRun();

        $this->assertSame("Start it with: php -S 127.0.0.1:8000 practice-app.php\n404", $run->getOutput());
        $this->assertSame([], self::foldersIn($this->dir), 'The practice app must not make its folder');
    }

    // --- helpers ---

    private static function visitShop(Visitor $visitor): string
    {
        return $visitor->get('/bestsellers') . ', ' . $visitor->get('/offers');
    }

    /**
     * @return \Closure(Visitor): string a visit to $path: the answer, and whether it came in time
     */
    private static function timed(string $path): \Closure
    {
        return static function (Visitor $visitor) use ($path): string {
            $start = hrtime(true);
            $answer = $visitor->get($path);

            return $answer . (hrtime(true) - $start > 500e6 ? ' after more than 500 ms' : ' in time');
        };
    }

    /**
     * Opens the form at $path and sends it with its CSRF token.
     *
     * @param array<string, string> $fields
     */
    private static function sendForm(Visitor $visitor, string $path, array $fields): string
    {
        preg_match('/name="_token" value="(\w+)"/', $visitor->get($path), $match);

        return $visitor->post($path, ['_token' => $match[1] ?? ''] + $fields);
    }

    /**
     * Runs the example on all apps at the same time. The name of an app is its change in
     * fixtures/changed-practice-app.php, or self::UNCHANGED.
     *
     * @param array<string, ExampleApp> $passes
     * @param non-empty-array<string, ExampleApp> $fails
     */
    private function runExample(string $example, array $passes, array $fails): void
    {
        $scripts = [];
        // The unchanged app comes last: it forgets its counts after 2 seconds without a request.
        foreach (array_reverse($passes + $fails) as $name => $app) {
            $scripts[$name] = $this->prepare($example, $app, $name, isset($passes[$name]));
        }
        foreach ($scripts as $name => $script) {
            $this->runs[$name] = new Process([PHP_BINARY, $script], dirname($script), ['VOLTTEST_BINARY' => self::engine()], timeout: 60);
            $this->runs[$name]->start();
        }
        foreach ($passes + $fails as $name => $app) {
            $run = $this->runs[$name];
            $run->wait();
            $output = $run->getOutput() . $run->getErrorOutput();
            [$verdict, $exitCode] = isset($passes[$name]) ? ['Passed', 0] : ['Failed', 1];

            $this->assertMatchesRegularExpression('/\A\R.+: ' . $verdict . '\R/', $output, "{$example} must give {$verdict} when {$name}");
            foreach ((array) $app->prints as $text) {
                $this->assertStringContainsString($text, $output, "{$example} gives another reason or other numbers when {$name}");
            }
            $this->assertSame($exitCode, $run->getExitCode(), "The exit code of {$example} when {$name}");
        }
    }

    /**
     * Copies the example, starts an app for it, and checks that the app is in the expected state.
     *
     * @return string the script to run
     */
    private function prepare(string $example, ExampleApp $app, string $name, bool $mustPass): string
    {
        $folder = $this->dir . '/' . count($this->servers);
        mkdir($folder);
        mkdir($folder . '/vendor');
        mkdir($folder . '/app');
        foreach (self::filesIn(self::EXAMPLES . '/' . dirname($example)) as $file) {
            copy($file, $folder . '/' . basename($file));
        }
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($folder . '/vendor/autoload.php', "<?php\n\nreturn require {$autoload};\n");

        // The app counts requests and keeps sessions in the temp folder, so each one gets its own.
        $server = new LocalServer(
            $name === self::UNCHANGED ? self::PRACTICE_APP : __DIR__ . '/fixtures/changed-practice-app.php',
            readyBody: null,
            env: self::tempFolder($folder . '/app') + ['PRACTICE_APP_CHANGE' => $name],
        );
        $this->servers[] = $server;
        $server->start();
        $this->assertSame('404 Not found', (new Visitor($server->url()))->get('/no-such-page'), "No practice app when {$name}");
        $this->assertDirectoryExists($folder . '/app/volttest-practice-app', 'The app uses a temp folder that it shares with others');
        $this->assertStringStartsWith($app->sees, ($app->visit)(new Visitor($server->url())), "The app of {$example} is not in the state: {$name}");

        $script = $folder . '/' . basename($example);
        self::replaceOnce($script, "duration: '10s'", "duration: '{$app->duration}'");
        if ($app->virtualUsers !== null) {
            self::replaceOnce($script, 'virtualUsers: 5,', "virtualUsers: {$app->virtualUsers},");
        }
        $code = str_replace('http://127.0.0.1:8000', $server->url(), (string) file_get_contents($script), $addresses);
        $this->assertGreaterThan(0, $addresses, "{$example} must use the address http://127.0.0.1:8000");
        $this->assertStringNotContainsString(':8000', $code, "{$example} has another address than http://127.0.0.1:8000");
        if ($mustPass) {
            // One slow request of 10 is already the p95, and a busy machine has one now and then.
            $code = (string) preg_replace(["/ < \d+m?s'/", '/rps\(atLeast: \d+\)/'], [" < 60s'", 'rps(atLeast: 0.01)'], $code);
        }
        file_put_contents($script, $code);

        return $script;
    }

    /**
     * @return array<string, string> the variables that set PHP's temp folder: TMP is for Windows
     */
    private static function tempFolder(string $folder): array
    {
        return ['TMPDIR' => $folder, 'TMP' => $folder];
    }

    private static function replaceOnce(string $file, string $from, string $to): void
    {
        $code = (string) file_get_contents($file);
        self::assertSame(1, substr_count($code, $from), basename($file) . " must have this text once: {$from}");
        file_put_contents($file, str_replace($from, $to, $code));
    }

    private static function remove(string $folder): void
    {
        array_map(self::remove(...), self::foldersIn($folder));
        array_map(unlink(...), self::filesIn($folder));
        rmdir($folder);
    }

    /**
     * @return list<string>
     */
    private static function filesIn(string $folder): array
    {
        return array_values(array_filter(self::in($folder), is_file(...)));
    }

    /**
     * @return list<string>
     */
    private static function foldersIn(string $folder): array
    {
        return array_values(array_filter(self::in($folder), is_dir(...)));
    }

    /**
     * @return list<string>
     */
    private static function in(string $folder): array
    {
        $names = array_diff(scandir($folder) ?: [], ['.', '..']);

        return array_map(static fn (string $name): string => $folder . '/' . $name, array_values($names));
    }

    /**
     * The engine Composer installed. Fails rather than skips, so a CI job without it can't pass.
     */
    private static function engine(): string
    {
        $path = dirname(__DIR__) . '/vendor/bin/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test');
        if (! is_file($path)) {
            self::fail("No engine at {$path}: run composer install to download the engine");
        }

        return $path;
    }
}
