<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\RawServer;
use VoltTest\Engine;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\Result\ErrorDetail;
use VoltTest\Result\Failure;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * Real runs of the engine Composer installed in vendor/bin, against a local server that logs each
 * request's headers: every iteration starts as a new visitor, a scenario with a oncePerVu() login
 * keeps it, and scenarios never share cookies or extracted values.
 *
 * Every login gets a new ID, which is both its session cookie and its token. Virtual users pick a
 * scenario at random in each iteration, so the tests first check that enough of them ran.
 *
 * @phpstan-type Visit array{path: string, id: string, iteration: string, scenario: string, cookies: list<string>, token: string, cart: string}
 */
#[Group('engine-smoke')]
class EngineNewVisitorSmokeTest extends TestCase
{
    /** What an unset ${token} looks like in a request. */
    private const UNSET = '${token}';

    private RawServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = new RawServer();
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testALoginInEveryIterationIsARealLogin(): void
    {
        $test = $this->shop();
        $buyer = $test->scenario('Buyer');
        $this->login($buyer);
        $this->page($buyer, '/home');

        foreach ($this->visitsByVu($test) as $vu => $visits) {
            $logins = self::to('/login', $visits);
            $this->assertGreaterThanOrEqual(3, count($logins), "Virtual user {$vu} ran too few iterations");
            $this->assertCount(count($logins), array_unique(array_column($logins, 'iteration')));
            foreach ($visits as $i => $visit) {
                if ($visit['path'] === '/login') {
                    $this->assertSame([[], self::UNSET], [$visit['cookies'], $visit['token']], 'A login came from a visitor who was here before');
                } else {
                    $this->assertSame(self::loggedInAs($visits[$i - 1]), [$visit['cookies'], $visit['token']]);
                }
            }
        }
    }

    public function testAOncePerVuLoginStaysAndOtherValuesStartUnset(): void
    {
        $test = $this->shop();
        $member = $test->scenario('Member');
        $this->login($member)->oncePerVu();
        $this->page($member, '/start')->header('X-Cart', '${cart}');
        $this->page($member, '/set-cookie?echo=${uuid}')->extractJson('cart', 'echo', required: true);
        $this->page($member, '/cart')->header('X-Cart', '${cart}');

        $ids = [];
        foreach ($this->visitsByVu($test) as $vu => $visits) {
            $logins = self::to('/login', $visits);
            $this->assertCount(1, $logins, "Virtual user {$vu} did not log in exactly once");
            [[$session], $token] = self::loggedInAs($logins[0]);
            $ids[] = $token;
            $starts = self::to('/start', $visits);
            $this->assertGreaterThanOrEqual(3, count($starts), "Virtual user {$vu} ran too few iterations");
            foreach ($starts as $i => $start) {
                // A cookie from a step that is not oncePerVu() is kept too, unlike its value.
                $this->assertSame($i === 0 ? [$session] : ['jar=from-response', $session], $start['cookies']);
                $this->assertSame([$token, '${cart}'], [$start['token'], $start['cart']]);
            }
            foreach (self::to('/cart', $visits) as $cart) {
                $this->assertMatchesRegularExpression('/\A[0-9a-f-]{36}\z/', $cart['cart']);
            }
        }
        $this->assertCount(2, array_unique($ids), 'Two virtual users share one login');
    }

    public function testScenariosThatExtractTheSameNameDoNotMix(): void
    {
        $test = $this->shop();
        foreach (['Buyer', 'Seller'] as $name) {
            $scenario = $test->scenario($name);
            $this->login($scenario)->oncePerVu();
            $this->page($scenario, '/home');
        }

        foreach ($this->visitsByVu($test) as $vu => $visits) {
            $logins = array_column(self::to('/login', $visits), null, 'scenario');
            $this->assertCount(2, $logins, "Virtual user {$vu} did not run both scenarios");
            // Before the second login there is nothing to mix.
            $secondLogin = array_keys(array_column($visits, 'path'), '/login', true)[1];
            $pages = array_count_values(array_column(self::to('/home', array_slice($visits, $secondLogin)), 'scenario'));
            foreach (['Buyer', 'Seller'] as $name) {
                $this->assertGreaterThanOrEqual(2, $pages[$name] ?? 0, "Virtual user {$vu} ran {$name} too rarely after both logins");
            }
            foreach (self::to('/home', $visits) as $home) {
                $this->assertSame(self::loggedInAs($logins[$home['scenario']]), [$home['cookies'], $home['token']], "{$home['scenario']} has another scenario's login");
            }
        }
    }

    public function testVisitorsNeverCarryTheMembersSession(): void
    {
        $test = $this->shop();
        $member = $test->scenario('Member');
        $this->login($member)->oncePerVu();
        $this->page($member, '/account');
        $this->page($test->scenario('Visitor'), '/browse');

        foreach ($this->visitsByVu($test) as $vu => $visits) {
            $this->assertMemberStaysLoggedIn($vu, $visits);
            foreach (self::to('/browse', $visits) as $browse) {
                $this->assertSame([[], self::UNSET], [$browse['cookies'], $browse['token']], 'A visitor carries the login of a member');
            }
        }
    }

    public function testClearCookiesLeavesOtherScenariosAlone(): void
    {
        $test = $this->shop();
        $member = $test->scenario('Member');
        $this->login($member)->oncePerVu();
        $this->page($member, '/account');
        $this->page($test->scenario('Visitor'), '/browse')->clearCookies();

        foreach ($this->visitsByVu($test) as $vu => $visits) {
            $this->assertMemberStaysLoggedIn($vu, $visits);
        }
    }

    public function testEveryIterationStartsWithTheRunOnceValuesOnly(): void
    {
        $test = $this->shop();
        $this->login($test->scenario('Seed')->runOnce());
        $buyer = $test->scenario('Buyer');
        $this->page($buyer, '/start')->header('X-Cart', '${cart}');
        $this->page($buyer, '/set-cookie?echo=${uuid}')->extractJson('cart', 'echo', required: true);

        $byVu = $this->visitsByVu($test, 3);
        $seed = $byVu[0] ?? [];
        unset($byVu[0]);
        $this->assertCount(1, $seed);
        foreach ($byVu as $vu => $visits) {
            $starts = self::to('/start', $visits);
            $this->assertGreaterThanOrEqual(3, count($starts), "Virtual user {$vu} ran too few iterations");
            foreach ($starts as $start) {
                // The value is shared, the session cookie of that login is not.
                $this->assertSame([[], $seed[0]['id'], '${cart}'], [$start['cookies'], $start['token'], $start['cart']]);
            }
        }
    }

    // --- helpers ---

    private function shop(): VoltTest
    {
        return VoltTest::create('Shop')->engine(self::engine())->target($this->server->url())
            ->load(Load::constant(virtualUsers: 2, duration: '3s'));
    }

    private function login(ScenarioBuilder $scenario): Step
    {
        return $this->page($scenario, '/login?session=${uuid}&echo=${uuid}')->extractJson('token', 'echo', required: true);
    }

    private function page(ScenarioBuilder $scenario, string $url): Step
    {
        return $scenario->step($url)->get($url)->thinkTime('10ms')->header('X-Vu', '${vu_id}')
            ->header('X-Iteration', '${iteration}')->header('X-Scenario', '${scenario}')->header('X-Token', '${token}');
    }

    /**
     * Runs the test and returns what each virtual user sent, by its number, in order.
     *
     * @return array<int, non-empty-list<Visit>>
     */
    private function visitsByVu(VoltTest $test, int $vus = 2): array
    {
        $result = $test->run();
        $this->assertTrue($result->passed(), 'The run did not pass: ' . implode('; ', [
            ...array_map(static fn (Failure $failure): string => $failure->describe(), $result->failures()),
            ...array_map(static fn (ErrorDetail $error): string => "{$error->count}x {$error->message}", $result->errors),
        ]));
        $byVu = [];
        foreach ($this->server->requests() as $request) {
            $target = explode(' ', $request['request'])[1] ?? '';
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
            $cookies = array_filter(explode('; ', self::header($request['headers'], 'Cookie')), static fn (string $cookie): bool => $cookie !== '');
            sort($cookies);
            $byVu[(int) self::header($request['headers'], 'X-Vu')][] = [
                'path' => (string) parse_url($target, PHP_URL_PATH),
                'id' => is_string($query['session'] ?? null) ? $query['session'] : '',
                'iteration' => self::header($request['headers'], 'X-Iteration'),
                'scenario' => self::header($request['headers'], 'X-Scenario'),
                'cookies' => $cookies,
                'token' => self::header($request['headers'], 'X-Token'),
                'cart' => self::header($request['headers'], 'X-Cart'),
            ];
        }
        $this->assertCount($vus, $byVu, 'Not every virtual user sent a request');

        return $byVu;
    }

    /**
     * Only a member page that follows a visitor of the same virtual user, after the login, can show
     * that the visitor took the session away or carried it.
     *
     * @param list<Visit> $visits
     */
    private function assertMemberStaysLoggedIn(int $vu, array $visits): void
    {
        $logins = self::to('/login', $visits);
        $this->assertCount(1, $logins, "Virtual user {$vu} did not log in exactly once");
        $paths = array_column($visits, 'path');
        $afterLogin = array_slice($paths, (int) array_search('/login', $paths, true));
        $visitor = array_search('/browse', $afterLogin, true);
        $this->assertIsInt($visitor, "Virtual user {$vu} was no visitor after its login");
        $this->assertContains('/account', array_slice($afterLogin, $visitor), "Virtual user {$vu} was no member after a visitor");
        foreach (self::to('/account', $visits) as $account) {
            $this->assertSame(self::loggedInAs($logins[0]), [$account['cookies'], $account['token']], 'The member is not logged in');
        }
    }

    /**
     * @template T of array{path: string}
     *
     * @param list<T> $visits
     *
     * @return list<T>
     */
    private static function to(string $path, array $visits): array
    {
        return array_values(array_filter($visits, static fn (array $visit): bool => $visit['path'] === $path));
    }

    /**
     * The cookies and the token of a request sent after this login.
     *
     * @param array{id: string} $login
     *
     * @return array{array{string}, string}
     */
    private static function loggedInAs(array $login): array
    {
        return [['sid=' . $login['id']], $login['id']];
    }

    /**
     * The value of the header line named $name, or '' without one.
     *
     * @param list<string> $headers
     */
    private static function header(array $headers, string $name): string
    {
        foreach ($headers as $line) {
            [$header, $value] = array_pad(explode(':', $line, 2), 2, '');
            if (strcasecmp($header, $name) === 0) {
                return trim($value);
            }
        }

        return '';
    }

    /**
     * The engine Composer installed. Fails rather than skips, so a CI job without it can't pass.
     */
    private static function engine(): Engine
    {
        $path = dirname(__DIR__) . '/vendor/bin/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test');
        if (! is_file($path)) {
            self::fail("No engine at {$path}: run composer install to download the engine");
        }

        return Engine::at($path);
    }
}
