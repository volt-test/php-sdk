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
 * runs against its own app, which has to give Passed, and against the same app broken in each way the
 * example is about, which has to give Failed.
 *
 * An example runs from a copy of its folder. Only the address, the duration and what breaks the app
 * are changed there. For a new example, add a test method named after its folder.
 */
#[Group('engine-smoke')]
class EngineExamplesSmokeTest extends TestCase
{
    private const EXAMPLES = __DIR__ . '/../Examples';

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

    public function testFirstTest(): void
    {
        $visit = static fn (Visitor $visitor): string => $visitor->get('/') . ', ' . $visitor->get('/broken');
        $sees = '200 <h1>Welcome to the shop</h1>, 500 Something went wrong';

        $this->runExample(
            'first-test/first-test.php',
            new ExampleApp($visit, $sees, prints: ', 0 failed'),
            ['the page answers 500' => new ExampleApp(
                $visit,
                $sees,
                prints: 'http_500: check failed: status in [200]',
                change: ['first-test.php', "->get('/')", "->get('/broken')"],
            )],
        );
    }

    public function testLogInOncePerUser(): void
    {
        $logIn = static fn (Visitor $visitor): string => $visitor->post('/api/login', '{"email":"user1@example.com","password":"password1"}');
        $openAccount = static function (Visitor $visitor) use ($logIn): string {
            $login = $logIn($visitor);
            preg_match('/^200 {"token":"(.+)"}$/', $login, $match);

            return isset($match[1]) ? $visitor->get('/api/account', ['Authorization: Bearer ' . $match[1]]) : $login;
        };

        $this->runExample(
            'log-in-once-per-user/account-page.php',
            // Long enough for a second iteration, which uses the token of the first.
            new ExampleApp($openAccount, '200 {"email":"user1@example.com"}', prints: ', 0 failed', duration: '3s'),
            [
                'the login answers 500' => new ExampleApp(
                    $logIn,
                    '500 Something went wrong',
                    prints: 'Customer/Log in: check "status in [200]" failed',
                    change: ['app.php', "if (\$path === '/api/login') {", "if (\$path === '/api/login') { http_response_code(500); exit('Something went wrong');"],
                ),
                'the app rejects the token' => new ExampleApp(
                    $openAccount,
                    '401 {"error":"Please log in"}',
                    prints: 'Customer/Account: check "status in [200]" failed',
                    change: ['app.php', 'base64_encode($email)', "'expired'"],
                ),
            ],
        );

        // This app takes each login once. The visit can't show it without using up a login.
        $this->runExample(
            'log-in-once-per-user/account-page.php',
            new ExampleApp(
                static fn (Visitor $visitor): string => $visitor->get('/api/account'),
                '401 {"error":"Please log in"}',
                prints: ', 0 failed',
                change: ['app.php', '=== $password) {', '=== $password && ! is_file($email) && touch($email)) {'],
                duration: '3s',
            ),
            [],
        );
    }

    public function testCsrfForm(): void
    {
        $sendForm = static function (Visitor $visitor): string {
            preg_match('/name="_token" value="(\w+)"/', $visitor->get('/contact'), $match);

            return $visitor->post('/contact', ['_token' => $match[1] ?? '', 'message' => 'Hello']);
        };

        $this->runExample(
            'csrf-form/contact-form.php',
            new ExampleApp($sendForm, '200 <h1>Thank you for your message</h1>', prints: ', 0 failed'),
            [
                'the app refuses the token' => new ExampleApp(
                    $sendForm,
                    '419 Page expired',
                    prints: 'Visitor/Send the form: check "status in [200]" failed',
                    change: ['app.php', "hash_equals(\$_SESSION['token'],", "hash_equals('another token',"],
                ),
                'the app sends the visitor back to the form' => new ExampleApp(
                    $sendForm,
                    '200 <form method="post">',
                    prints: 'Visitor/Send the form: check "body contains "Thank you"" failed',
                    change: ['app.php', 'Location: /thank-you', 'Location: /contact'],
                ),
            ],
        );
    }

    public function testTestData(): void
    {
        $openSecond = static fn (Visitor $visitor): string => $visitor->get('/api/products/2');

        $this->runExample(
            'test-data/products.php',
            new ExampleApp($openSecond, '200 {"title":"Office chair"}', prints: ', 0 failed'),
            ['every answer is the first product' => new ExampleApp(
                $openSecond,
                '200 {"title":"Desk lamp"}',
                prints: 'Visitor/Product: check "is the right product" failed',
                change: ['app.php', "['title' => \$titles[\$path]]", "['title' => 'Desk lamp']"],
            )],
        );
    }

    public function testBuiltInVariables(): void
    {
        // Two orders with ids of their own, then the first one again.
        $order = static fn (Visitor $visitor): string => implode(' ', array_map(
            static fn (string $id): string => substr($visitor->post('/orders', "{\"id\":\"{$id}\"}"), 0, 3),
            ['order-1', 'order-2', 'order-1'],
        ));

        $this->runExample(
            'built-in-variables/orders-test.php',
            new ExampleApp($order, '201 201 409', prints: ', 0 failed'),
            ['the app reads the same empty id from every order' => new ExampleApp(
                $order,
                '201 409 409',
                prints: 'http_409: check failed: status in [201]',
                change: ['app.php', "\$order['id']", "\$order['number']"],
            )],
        );
    }

    public function testPassFailLimits(): void
    {
        $search = static fn (int $times): \Closure => static function (Visitor $visitor) use ($times): string {
            $statuses = [];
            for ($i = 0; $i < $times; $i++) {
                $statuses[] = substr($visitor->get('/search?q=lamp'), 0, 3);
            }

            return json_encode(array_count_values($statuses), JSON_THROW_ON_ERROR);
        };

        $this->runExample(
            'pass-fail-limits/search.php',
            // Request 200 fails here, so the next to fail is number 101 of the run: at least one request
            // fails, and always fewer than 1%. That needs 101 requests; 3 seconds give almost 300.
            new ExampleApp($search(299), '{"200":298,"500":1}', prints: ' failed (0.', duration: '3s'),
            [
                '5% of the answers are a 500' => new ExampleApp(
                    $search(20),
                    '{"200":19,"500":1}',
                    prints: 'error_rate < 1% (actual ',
                    change: ['app.php', '% 200', '% 20'],
                ),
                'the app is too slow' => new ExampleApp(
                    self::timed('/search?q=lamp'),
                    '200 <h1>3 lamps found</h1> after more than 500 ms',
                    prints: 'p95 < 500ms (actual ',
                    change: ['app.php', "echo '<h1>3 lamps", "usleep(600000); echo '<h1>3 lamps"],
                ),
            ],
        );
    }

    public function testLimitsInThreePlaces(): void
    {
        $this->runExample(
            'limits-in-three-places/limits.php',
            // One second, so that rps >= 4 holds on a slow machine too: each of the 5 users has a whole
            // second for one request. In a longer test, a slow answer also delays the requests after it.
            new ExampleApp(static fn (Visitor $visitor): string => $visitor->get('/'), '200 <h1>Welcome to the shop</h1>', prints: ', 0 failed'),
            ['every page needs 700 ms' => new ExampleApp(
                self::timed('/'),
                '200 <h1>Welcome to the shop</h1> after more than 500 ms',
                // The app answers one request at a time, so a user waits for the others too. An iteration
                // takes 3.2 seconds on average then.
                prints: ['p95 < 500ms (actual ', 'rps >= 4 (actual ', 'Visitor: iteration_duration < 3s (actual ', 'Visitor/Home page: p99 < 1s (actual '],
                change: ['app.php', "echo '<h1>Welcome", "usleep(700000); echo '<h1>Welcome"],
                duration: '3s',
            )],
        );
    }

    public function testEveryExampleHasATest(): void
    {
        $folders = array_map(basename(...), self::foldersIn(self::EXAMPLES));

        $this->assertNotSame([], $folders);
        foreach ($folders as $folder) {
            $test = 'test' . str_replace('-', '', ucwords($folder, '-'));
            $this->assertTrue(method_exists($this, $test), "Examples/{$folder} needs a {$test}() here");
        }
    }

    // --- helpers ---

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
     * Runs the example against its working app and all broken ones at the same time.
     *
     * @param array<string, ExampleApp> $broken by what is broken
     */
    private function runExample(string $example, ExampleApp $working, array $broken): void
    {
        $apps = ['the app works' => $working] + $broken;
        $scripts = [];
        foreach ($apps as $name => $app) {
            $scripts[$name] = $this->prepare($example, $app, $name);
        }
        foreach ($scripts as $name => $script) {
            $this->runs[$name] = new Process([PHP_BINARY, $script], dirname($script), ['VOLTTEST_BINARY' => self::engine()], timeout: 60);
            $this->runs[$name]->start();
        }
        foreach ($apps as $name => $app) {
            $run = $this->runs[$name];
            $run->wait();
            $output = $run->getOutput() . $run->getErrorOutput();
            [$verdict, $exitCode] = $app === $working ? ['Passed', 0] : ['Failed', 1];

            $this->assertMatchesRegularExpression('/\A\R.+: ' . $verdict . '\R/', $output, "{$example} must give {$verdict} when {$name}");
            foreach ((array) $app->prints as $text) {
                $this->assertStringContainsString($text, $output, "{$example} gives another reason or other numbers when {$name}");
            }
            $this->assertSame($exitCode, $run->getExitCode(), "The exit code of {$example} when {$name}");
        }
    }

    /**
     * Copies the example, starts its app there, and checks that the app is in the expected state.
     *
     * @return string the script to run
     */
    private function prepare(string $example, ExampleApp $app, string $name): string
    {
        $folder = $this->dir . '/' . count($this->servers);
        mkdir($folder);
        mkdir($folder . '/vendor');
        mkdir($folder . '/sessions');
        // Files that .gitignore names are left from running the example in place.
        $ignored = file(self::EXAMPLES . '/.gitignore', FILE_IGNORE_NEW_LINES) ?: [];
        foreach (self::filesIn(self::EXAMPLES . '/' . dirname($example)) as $file) {
            if (! in_array(basename($file), $ignored, true)) {
                copy($file, $folder . '/' . basename($file));
            }
        }
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($folder . '/vendor/autoload.php', "<?php\n\nreturn require {$autoload};\n");
        if ($app->change !== null) {
            [$file, $from, $to] = $app->change;
            self::replaceOnce($folder . '/' . $file, $from, $to);
        }

        $server = new LocalServer($folder . '/app.php', readyBody: null, ini: ['session.save_path' => 'sessions']);
        $this->servers[] = $server;
        $server->start();
        $this->assertStringStartsWith($app->sees, ($app->visit)(new Visitor($server->url())), "The app of {$example} is not in the state: {$name}");

        $script = $folder . '/' . basename($example);
        self::replaceOnce($script, "duration: '10s'", "duration: '{$app->duration}'");
        $code = str_replace('http://127.0.0.1:8000', $server->url(), (string) file_get_contents($script), $addresses);
        $this->assertGreaterThan(0, $addresses, "{$example} must use the address http://127.0.0.1:8000");
        $this->assertStringNotContainsString(':8000', $code, "{$example} has another address than http://127.0.0.1:8000");
        file_put_contents($script, $code);

        return $script;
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
