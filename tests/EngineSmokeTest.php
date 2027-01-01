<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\LocalServer;
use Tests\Support\PhpHandlers;
use VoltTest\Engine;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\Result\CheckResult;
use VoltTest\Result\Progress;
use VoltTest\Result\Result;
use VoltTest\VoltTest;

/**
 * Real runs of the engine Composer installed in vendor/bin, against a local `php -S` server.
 */
#[Group('engine-smoke')]
class EngineSmokeTest extends TestCase
{
    private LocalServer $server;

    protected function setUp(): void
    {
        parent::setUp();

        $this->server = new LocalServer();
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testPassingRun(): void
    {
        $test = $this->test('2s');

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertTrue($result->passed());
        $this->assertSame('completed', $result->status);
        $summary = $result->toArray()['summary'] ?? null;
        $this->assertIsArray($summary);
        $this->assertGreaterThan(0, $summary['total_requests'], 'The engine ran no requests');
        $this->assertSame(0, $summary['failed_requests']);
    }

    public function testRunKeepsPhpsErrorHandling(): void
    {
        $handlers = PhpHandlers::current();

        $this->test('1s')->run();

        $this->assertSame($handlers, PhpHandlers::current());
    }

    public function testRunWithFailingThresholdsReturnsAResult(): void
    {
        $test = $this->test('1s')->thresholds(['p95 < 1us']);

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertFalse($result->passed());
        $this->assertSame('completed', $result->status);
    }

    public function testOnProgressGetsLiveWindows(): void
    {
        // The engine writes each window about a second after it ends, so a 3 s run returns only
        // about 1 s after its first window; 5 s leaves room.
        $test = $this->test('5s');
        /** @var list<array{Progress, float}> $calls */
        $calls = [];

        $test->run(function (Progress $p) use (&$calls): void {
            $calls[] = [$p, microtime(true)];
        });
        $returned = microtime(true);

        $this->assertGreaterThanOrEqual(2, count($calls));
        // Windows read only after the engine exited would all arrive at the end.
        $this->assertGreaterThanOrEqual(1.0, $returned - $calls[0][1], 'The first window arrived less than 1 s before run() returned');
        // Windows end on whole seconds, so the first and last can be a few ms long. >= allows two
        // windows that end on the same microsecond.
        $elapsed = array_map(fn (array $call) => $call[0]->elapsed->toMilliseconds(), $calls);
        for ($i = 1; $i < count($elapsed); $i++) {
            $this->assertGreaterThanOrEqual($elapsed[$i - 1], $elapsed[$i]);
        }
        $this->assertNotSame([], array_filter($calls, fn (array $call) => $call[0]->activeVirtualUsers > 0), 'No window had an active virtual user');
    }

    public function testStopGraceCountsInterruptedIterationsAndNoErrors(): void
    {
        // php -S answers one request at a time, so at 2s + 100ms both users still wait on a
        // 1.5 s request and the grace runs out.
        $test = VoltTest::create('Interrupted')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 2, duration: '2s', stopGrace: '100ms'));
        $test->scenario('Slow')->step('Slow page')->get($this->server->url() . '/slow?ms=1500');

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertGreaterThanOrEqual(1, $result->summary->interruptedIterations);
        $this->assertGreaterThanOrEqual(1, $result->scenario('Slow')->interruptedIterations);
        $this->assertGreaterThanOrEqual(1, $result->summary->requests, 'No request finished, so the error checks below prove nothing');
        $this->assertSame(0, $result->summary->failedRequests);
        $this->assertSame(0.0, $result->summary->errorRate);
        $this->assertSame([], $result->errors);
        $this->assertTrue($result->passed(), 'Interrupted iterations failed the run');
    }

    public function testRateLoadStartsAboutRateTimesDurationIterations(): void
    {
        // 10 a second for 2 s is about 20 iterations started or dropped (a constant-VU run of the
        // same scenario would do thousands). Drops count when every virtual user is busy, as a
        // slow php -S can make them, so the sum is what holds on every OS.
        $test = VoltTest::create('Rate')->engine(self::engine());
        $test->load(Load::rate(rate: 10, duration: '2s', preallocatedVirtualUsers: 2, maxVirtualUsers: 10));
        $test->scenario('Browse')->step('Home')->get($this->server->url() . '/');
        $this->assertSame('2.0', $test->toArray()['schema_version']);

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame('completed', $result->status);
        $started = $result->summary->iterations + $result->summary->droppedIterations;
        $this->assertGreaterThanOrEqual(15, $started, 'iterations + dropped iterations');
        $this->assertLessThanOrEqual(25, $started, 'iterations + dropped iterations');
        $this->assertGreaterThanOrEqual(1, $result->summary->iterations, 'No iteration ran');
    }

    public function testRampingRateLoadFollowsItsSchedule(): void
    {
        // 0 to 20 a second over 1 s, then 20 for 1 s: the area under the schedule is 10 + 20 = 30.
        $test = VoltTest::create('Ramping rate')->engine(self::engine());
        $test->load(Load::rampingRate(preallocatedVirtualUsers: 2, maxVirtualUsers: 10)->rampTo(20, over: '1s')->hold('1s'));
        $test->scenario('Browse')->step('Home')->get($this->server->url() . '/');
        $this->assertSame('2.0', $test->toArray()['schema_version']);

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame('completed', $result->status);
        $started = $result->summary->iterations + $result->summary->droppedIterations;
        $this->assertGreaterThanOrEqual(20, $started, 'iterations + dropped iterations');
        $this->assertLessThanOrEqual(40, $started, 'iterations + dropped iterations');
        $this->assertGreaterThanOrEqual(1, $result->summary->iterations, 'No iteration ran');
    }

    public function testImportedRunReportsSkippedStepNoDataThresholdAndChecks(): void
    {
        // Steps go through fromJson() because no builder method writes only_if. The skipped step
        // comes first, so a failing check later in the iteration can't keep it from being reached.
        $url = $this->server->url();
        $test = VoltTest::fromJson(json_encode([
            'schema_version' => '2.0',
            'name' => 'Verdicts',
            'virtual_users' => 1,
            'duration' => '1s',
            'scenarios' => [[
                'name' => 'Shop',
                'steps' => [
                    ['name' => 'Never', 'only_if' => '1 == 2', 'request' => ['method' => 'GET', 'url' => $url . '/'], 'thresholds' => ['p95 < 1s']],
                    ['name' => 'Recorded', 'request' => ['method' => 'GET', 'url' => $url . '/'], 'think_time' => '50ms', 'checks' => [['name' => 'is 404', 'type' => 'status', 'in' => [404], 'on_fail' => 'record']]],
                    ['name' => 'Created', 'request' => ['method' => 'GET', 'url' => $url . '/'], 'think_time' => '50ms', 'checks' => [['name' => 'is 201', 'type' => 'status', 'in' => [201], 'on_fail' => 'fail']]],
                ],
            ]],
        ], JSON_THROW_ON_ERROR))->engine(self::engine());

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertFalse($result->passed());
        $this->assertSame('completed', $result->status);

        $never = $result->scenario('Shop')->step('Never');
        $this->assertGreaterThanOrEqual(1, $never->skipped);
        $this->assertSame(0, $never->requests);
        $this->assertNull($never->p95);

        $this->assertCount(1, $result->thresholds);
        $threshold = $result->thresholds[0];
        $this->assertSame(['step', 'Shop', 'Never'], [$threshold->scope, $threshold->scenario, $threshold->step]);
        $this->assertTrue($threshold->noData());
        $this->assertFalse($threshold->passed);
        $this->assertStringContainsString('no data', $threshold->describe());

        $checks = [];
        foreach ($result->checks as $check) {
            $checks[$check->name] = $check;
        }
        $this->assertSame(['is 404', 'is 201'], array_keys($checks));
        $recorded = $checks['is 404'];
        $this->assertSame(['record', 'Recorded'], [$recorded->onFail, $recorded->step]);
        $this->assertGreaterThanOrEqual(1, $recorded->fails);
        $this->assertFalse($recorded->failed());
        $created = $checks['is 201'];
        $this->assertSame(['fail', 'Created'], [$created->onFail, $created->step]);
        $this->assertGreaterThanOrEqual(1, $created->fails);
        $this->assertTrue($created->failed());

        // The record check is not among them.
        $this->assertSame([$threshold, $created], $result->failures());
    }

    public function testInvalidImportedStepThrowsTheEngineError(): void
    {
        $test = VoltTest::fromJson(json_encode([
            'schema_version' => '2.0',
            'name' => 'Imported',
            'virtual_users' => 1,
            'duration' => '1s',
            'scenarios' => [[
                'name' => 'S',
                'steps' => [['name' => 'Home', 'bogus' => 1, 'request' => ['method' => 'GET', 'url' => $this->server->url() . '/']]],
            ]],
        ], JSON_THROW_ON_ERROR))->engine(self::engine());

        try {
            $test->run();
            $this->fail('run() returned for a definition the engine refuses');
        } catch (EngineException $e) {
            $this->assertStringStartsWith('The engine could not run the test: Error: test definition: ', $e->getMessage());
            $this->assertStringContainsString('scenarios[0].steps[0].bogus', $e->getMessage());
            $this->assertSame(2, $e->exitCode());
        }
    }

    public function testRunOnceRunsBeforeTheLoadAndTeardownAfterIt(): void
    {
        $token = 'seed-' . bin2hex(random_bytes(4));
        $url = $this->server->url();
        $test = VoltTest::create('Lifecycle')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 2, duration: '2s'));
        $test->scenario('Seed')->runOnce()
            ->step('Seed')->get($url . '/seed?echo=' . $token)->extractJson('seeded', 'echo', required: true);
        $test->scenario('Buyer')
            ->step('Buy')->get($url . '/buy?x=${seeded}')->thinkTime('20ms')->checkStatus(200);
        $test->scenario('Cleanup')->teardown()
            ->step('Cleanup')->get($url . '/cleanup');

        $result = $test->run();

        $this->assertTrue($result->passed());
        $paths = $this->requestPaths();
        $seeds = array_keys(array_filter($paths, static fn (string $p): bool => str_starts_with($p, '/seed')));
        $buys = array_keys(array_filter($paths, static fn (string $p): bool => str_starts_with($p, '/buy')));
        $cleanups = array_keys(array_filter($paths, static fn (string $p): bool => str_starts_with($p, '/cleanup')));
        $this->assertCount(1, $seeds, 'the run_once scenario ran once');
        $this->assertCount(1, $cleanups, 'the teardown scenario ran once');
        $this->assertGreaterThan(2, count($buys), 'the load scenario ran');
        // array_keys() keeps the log order, so the first and last are the earliest and latest.
        $this->assertLessThan($buys[0], $seeds[0], 'the run_once scenario ran before the load');
        $this->assertGreaterThan($buys[count($buys) - 1], $cleanups[0], 'the teardown scenario ran after the load');
        $this->assertSame([], array_values(array_filter(
            array_map(static fn (int $i): string => $paths[$i], $buys),
            static fn (string $p): bool => $p !== '/buy?x=' . $token
        )), 'every load request carries the value the run_once scenario extracted');
    }

    public function testFailedRunOnceShowsNoSecretOfItsAddress(): void
    {
        $base = str_replace('http://', 'http://bob:PW9@', $this->server->url());
        $shown = $this->server->url();
        $env = ['PASS' => 'PW9env', 'BASE' => str_replace('PW9', 'PW9env', $base)];
        foreach ([
            $base . '/status/500?token=TOK9' => $shown . '/status/500?...: http_500',
            str_replace('PW9', '${env.PASS}', $base) . '/status/500?token=TOK9' => $shown . '/status/500?...: http_500',
            '${env.BASE}/status/500?token=TOK9' => '${env.BASE}/status/500?...: http_500',
            str_replace('PW9', "PW9a\nPW9b", $base) . '/x?token=TOK9' => $shown . '/x?...: invalid control character in URL',
        ] as $address => $text) {
            $test = $this->test('1s');
            $test->scenario('Login')->runOnce()->step('Sign in')->get($address);

            $error = $this->engineError(static fn () => $test->run(env: $env));

            $this->assertStringContainsString('GET ' . $text, $error->getMessage());
            $this->assertDoesNotMatchRegularExpression('/bob|PW9|TOK9/', (string) $error);
        }
    }

    public function testTeardownReadsAValueTheRunOnceScenarioExtracted(): void
    {
        $token = 'sale-' . bin2hex(random_bytes(8));
        $url = $this->server->url();
        $test = VoltTest::create('Teardown reads')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 2, duration: '1s'));
        $test->scenario('Create sale')->runOnce()
            ->step('New sale')->get($url . '/new-sale?echo=' . $token)->extractJson('sale_id', 'echo', required: true);
        $test->scenario('Buyer')
            ->step('Home')->get($url . '/home')->thinkTime('20ms');
        $test->scenario('Clean up')->teardown()
            ->step('Delete sale')->delete($url . '/delete-sale?id=${sale_id}');

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertTrue($result->passed());
        $this->assertNotSame([], $this->queriesTo('/home'), 'the load scenario sent no request');
        $this->assertSame([['id' => $token]], $this->queriesTo('/delete-sale'), 'the teardown request does not carry the extracted value');
    }

    public function testScenarioPoolsRunTheirOwnLoadAndAStartAtDelaysOne(): void
    {
        $url = $this->server->url();
        $test = VoltTest::create('Pools')->engine(self::engine());
        $test->scenario('Seed')->runOnce()->step('Seed')->get($url . '/seed');
        $test->scenario('Constant')->load(Load::constant(virtualUsers: 2, duration: '2s', stopGrace: '1s'))
            ->step('Constant')->get($url . '/constant')->thinkTime('20ms');
        $test->scenario('Stages')->load(Load::stages(initialVirtualUsers: 0, rampDownGrace: '1s', stopGrace: '1s')->rampTo(2, over: '1s')->hold('1s'))
            ->step('Stages')->get($url . '/stages')->thinkTime('20ms');
        $test->scenario('Rate')->load(Load::rate(rps: 5, duration: '2s', preallocatedVirtualUsers: 2, maxVirtualUsers: 4, stopGrace: '1s'))->startAt('2s')
            ->step('Rate')->get($url . '/rate');
        $test->scenario('Ramping rate')->load(Load::rampingRate(preallocatedVirtualUsers: 2, stopGrace: '1s')->rampTo(5, over: '1s')->hold('1s'))
            ->step('Ramping rate')->get($url . '/ramping');
        $definition = $test->toArray();
        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertArrayNotHasKey('virtual_users', $definition, 'every load scenario has its own load');

        $started = microtime(true);
        $result = $test->run();
        $wall = microtime(true) - $started;

        $this->assertSame('completed', $result->status);
        $this->assertTrue($result->passed());
        foreach (['Constant', 'Stages', 'Rate', 'Ramping rate'] as $name) {
            $this->assertGreaterThan(0, $result->scenario($name)->step($name)->requests, "{$name} sent no request");
        }
        $this->assertSame(1, $result->scenario('Seed')->step('Seed')->requests);
        // php -S answers one request at a time, so only lower bounds hold.
        $this->assertGreaterThanOrEqual(4.0, $wall, 'the run ended before start_at plus the Rate pool duration');
    }

    public function testOncePerVuStepRunsOncePerVirtualUser(): void
    {
        $url = $this->server->url();
        $test = VoltTest::create('Once per VU')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 2, duration: '2s'));
        $shop = $test->scenario('Shop');
        // A failed once step runs again on the next iteration, so it must succeed.
        $shop->step('Login')->get($url . '/login')->checkStatus(200)->oncePerVu();
        $shop->step('Home')->get($url . '/home')->thinkTime('20ms')->checkStatus(200);

        $result = $test->run();

        $this->assertTrue($result->passed());
        $paths = $this->requestPaths();
        $this->assertCount(2, array_filter($paths, static fn (string $p): bool => $p === '/login'), 'one login per virtual user');
        $this->assertGreaterThan(10, count(array_filter($paths, static fn (string $p): bool => $p === '/home')));
    }

    public function testOncePerVuValuesStayWithTheirVirtualUserOnLaterIterations(): void
    {
        $url = $this->server->url();
        $test = VoltTest::create('Once per VU values')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 2, duration: '2s'));
        $shop = $test->scenario('Shop');
        // Each login gets a new token, so one that ran again would change the token of its user.
        $shop->step('Login')->get($url . '/login?vu=${vu_id}&echo=${uuid}')->extractJson('token', 'echo', required: true)->oncePerVu();
        $shop->step('Home')->get($url . '/home?vu=${vu_id}&token=${token}')->thinkTime('20ms');

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertTrue($result->passed());
        $logins = $this->queriesTo('/login');
        $this->assertCount(2, $logins, 'one login per virtual user');
        $tokens = [];
        foreach ($logins as ['vu' => $vu, 'echo' => $token]) {
            $this->assertIsString($vu);
            $this->assertIsString($token);
            $tokens[$vu] = $token;
        }
        $this->assertCount(2, $tokens, 'both logins are of one virtual user');
        $this->assertCount(2, array_unique($tokens), 'both virtual users got the same token');
        $homes = array_fill_keys(array_keys($tokens), 0);
        foreach ($this->queriesTo('/home') as $query) {
            $vu = $query['vu'] ?? null;
            $this->assertIsString($vu);
            $this->assertArrayHasKey($vu, $tokens);
            $this->assertSame($tokens[$vu], $query['token'] ?? null, "virtual user {$vu} sent another token than its login's");
            $homes[$vu]++;
        }
        foreach ($homes as $vu => $count) {
            $this->assertGreaterThan(1, $count, "virtual user {$vu} ran one iteration only");
        }
    }

    public function testScenarioThinkTimeRangePausesAfterEachStep(): void
    {
        // A 1-2 s pause after every request leaves room for 2 or 3 requests in 3 s; 4 allows for timing.
        $test = VoltTest::create('Think time')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 1, duration: '3s'));
        $test->scenario('Slow reader')->thinkTime('1s-2s')
            ->step('Read')->get($this->server->url() . '/read');

        $test->run();

        $reads = count(array_filter($this->requestPaths(), static fn (string $p): bool => $p === '/read'));
        $this->assertGreaterThanOrEqual(2, $reads);
        $this->assertLessThanOrEqual(4, $reads);
    }

    public function testStepThinkTimeRangePausesAfterTheStep(): void
    {
        $test = VoltTest::create('Think time')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 1, duration: '3s'));
        $test->scenario('Slow reader')
            ->step('Read')->get($this->server->url() . '/read')->thinkTime('1s', '2s');

        $test->run();

        $reads = count(array_filter($this->requestPaths(), static fn (string $p): bool => $p === '/read'));
        $this->assertGreaterThanOrEqual(2, $reads);
        $this->assertLessThanOrEqual(4, $reads);
    }

    public function testStepFollowRedirectsFalseSeesTheRedirect(): void
    {
        // No duration: the one virtual user runs the scenario once, so the counts are exact.
        $url = $this->server->url();
        $test = VoltTest::create('Step redirects')->engine(self::engine());
        $scenario = $test->scenario('Redirects');
        $scenario->step('Not followed')->get($url . '/redirect')->followRedirects(false)->checkStatus(302, name: 'found');
        $scenario->step('Followed')->get($url . '/redirect')->checkStatus(200, name: 'ok');

        $result = $test->run();

        $this->assertTrue($result->passed());
        $this->assertCheckPassed($result, 'found');
        $this->assertCheckPassed($result, 'ok');
        $steps = $result->scenario('Redirects');
        $this->assertSame([1, 0], [$steps->step('Not followed')->requests, $steps->step('Not followed')->redirects]);
        $this->assertSame([1, 1], [$steps->step('Followed')->requests, $steps->step('Followed')->redirects]);
        $this->assertSame(['/redirect', '/redirect', '/ok'], $this->redirectPaths());
    }

    public function testTestLevelFollowRedirectsFalseReachesStepsWithoutTheirOwn(): void
    {
        $url = $this->server->url();
        $test = VoltTest::create('Test-level redirects')->engine(self::engine())->http(followRedirects: false);
        $scenario = $test->scenario('Redirects');
        $scenario->step('No override')->get($url . '/redirect')->checkStatus(302, name: 'found');
        $scenario->step('Follows')->get($url . '/redirect')->followRedirects(true, max: 3)->checkStatus(200, name: 'ok');

        $result = $test->run();

        $this->assertTrue($result->passed());
        $this->assertCheckPassed($result, 'found');
        $this->assertCheckPassed($result, 'ok');
        $steps = $result->scenario('Redirects');
        $this->assertSame([1, 0], [$steps->step('No override')->requests, $steps->step('No override')->redirects]);
        $this->assertSame([1, 1], [$steps->step('Follows')->requests, $steps->step('Follows')->redirects]);
        $this->assertSame(['/redirect', '/redirect', '/ok'], $this->redirectPaths());
    }

    public function testMaxRedirectsFailsAChainLongerThanIt(): void
    {
        // /hops/3 needs 3 redirects; the engine follows 2 and fails the request on the third.
        $test = VoltTest::create('Max redirects')->engine(self::engine())->http(maxRedirects: 2);
        $test->scenario('Chain')->step('Hops')->get($this->server->url() . '/hops/3');

        $result = $test->run();

        $hops = $result->scenario('Chain')->step('Hops');
        $this->assertSame(1, $hops->requests);
        $this->assertSame(1, $hops->failedRequests);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('too_many_redirects', $result->errors[0]->type);
        $this->assertSame(1, $result->errors[0]->count);
        $this->assertSame(['/hops/3', '/hops/2', '/hops/1'], $this->redirectPaths());
    }

    public function testDefaultMaxRedirectsFollowsTheSameChain(): void
    {
        $test = VoltTest::create('Default max redirects')->engine(self::engine());
        $test->scenario('Chain')->step('Hops')->get($this->server->url() . '/hops/3');

        $result = $test->run();

        $hops = $result->scenario('Chain')->step('Hops');
        $this->assertSame(1, $hops->requests);
        $this->assertSame(0, $hops->failedRequests);
        $this->assertSame(3, $hops->redirects);
        $this->assertSame([], $result->errors);
        $this->assertSame(['/hops/3', '/hops/2', '/hops/1', '/hops/0'], $this->redirectPaths());
    }

    public function testDefaultFollowsTenRedirectsAndAStepMaxFewer(): void
    {
        // /hops/<n> needs n redirects, so each failing chain needs one more than its step allows.
        $url = $this->server->url();
        $test = VoltTest::create('Redirect limits')->engine(self::engine());
        $scenario = $test->scenario('Chains');
        $scenario->step('Default, 10 hops')->get($url . '/hops/10');
        $scenario->step('Default, 11 hops')->get($url . '/hops/11');
        $scenario->step('Max 3, 4 hops')->get($url . '/hops/4')->followRedirects(true, max: 3);

        $result = $test->run();

        $steps = $result->scenario('Chains');
        $ten = $steps->step('Default, 10 hops');
        $this->assertSame([1, 0, 10], [$ten->requests, $ten->failedRequests, $ten->redirects]);
        $eleven = $steps->step('Default, 11 hops');
        $this->assertSame([1, 1, 10], [$eleven->requests, $eleven->failedRequests, $eleven->redirects]);
        $four = $steps->step('Max 3, 4 hops');
        $this->assertSame([1, 1, 3], [$four->requests, $four->failedRequests, $four->redirects]);
        $this->assertCount(2, $result->errors);
        foreach (['[Default, 11 hops]', '[Max 3, 4 hops]'] as $step) {
            $errors = array_values(array_filter($result->errors, static fn ($error): bool => str_contains($error->type, $step)));
            $this->assertCount(1, $errors, $step);
            $this->assertStringContainsString('too_many_redirects', $errors[0]->type);
            $this->assertSame(1, $errors[0]->count);
        }
        $this->assertSame([
            ...array_map(static fn (int $n): string => "/hops/{$n}", range(10, 0)),
            ...array_map(static fn (int $n): string => "/hops/{$n}", range(11, 1)),
            '/hops/4', '/hops/3', '/hops/2', '/hops/1',
        ], $this->redirectPaths());
    }

    public function testStepTimeoutFailsTheSlowStepAndASiblingWithoutOnePasses(): void
    {
        // The local server answers one request at a time, so the step that waits goes first.
        $url = $this->server->url();
        $test = VoltTest::create('Step timeout')->engine(self::engine());
        $scenario = $test->scenario('Slow');
        $scenario->step('Waits')->get($url . '/slow?ms=1000')->checkStatus(200, name: 'ok');
        $scenario->step('Times out')->get($url . '/slow?ms=1000')->timeout('200ms');

        $result = $test->run();

        $steps = $result->scenario('Slow');
        $this->assertSame([1, 0], [$steps->step('Waits')->requests, $steps->step('Waits')->failedRequests]);
        $this->assertCheckPassed($result, 'ok');
        $this->assertSame([1, 1], [$steps->step('Times out')->requests, $steps->step('Times out')->failedRequests]);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('[Times out]', $result->errors[0]->type);
        $this->assertStringContainsString('request.timeout', $result->errors[0]->type);
    }

    public function testResponseHeaderTimeoutFailsTheSlowRoute(): void
    {
        $test = VoltTest::create('Response header timeout')->engine(self::engine())->http(responseHeaderTimeout: '200ms');
        $test->scenario('Slow')->step('Slow')->get($this->server->url() . '/slow?ms=1000');

        $result = $test->run();

        $slow = $result->scenario('Slow')->step('Slow');
        $this->assertSame([1, 1], [$slow->requests, $slow->failedRequests]);
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('http.response_header_timeout', $result->errors[0]->type);
    }

    public function testDiscardBodiesKeepsTheBodyOfAStepThatChecksIt(): void
    {
        $url = $this->server->url();
        $test = VoltTest::create('Discard bodies')->engine(self::engine())->http(discardBodies: true, maxBodySize: '1mb');
        $scenario = $test->scenario('Bodies');
        $scenario->step('Reads')->get($url . '/')->checkBodyContains('"status":"ok"', name: 'body ok');
        $scenario->step('Drops')->get($url . '/')->checkBodySize(above: 0, name: 'has a body');

        $result = $test->run();

        $this->assertTrue($result->passed());
        $this->assertCheckPassed($result, 'body ok');
        $this->assertCheckPassed($result, 'has a body');
        $this->assertSame([], $result->errors);
    }

    public function testTlsOptionsReachTheEngineAndAnHttpTargetStillPasses(): void
    {
        // TLS options apply to https URLs only; the engine still has to read and accept them.
        $test = $this->test('1s')->tls(insecureSkipVerify: true, minVersion: '1.3');

        $result = $test->run();

        $this->assertTrue($result->passed());
        $this->assertGreaterThan(0, $result->summary->requests, 'The engine ran no requests');
        $this->assertSame(0, $result->summary->failedRequests);
    }

    public function testEngineReadsTheTlsObject(): void
    {
        // The SDK leaves PEM checks to the engine, so this certificate reaches it.
        $test = $this->test('1s')->tls(caCert: "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n");

        $this->expectException(EngineException::class);
        $this->expectExceptionMessage('tls.ca_cert');

        $test->run();
    }

    public function testHistogramsFillEveryStepOnlyWhenOn(): void
    {
        // No duration: the one virtual user runs the scenario once, so both steps have requests.
        $test = VoltTest::create('Histograms')->engine(self::engine());
        $scenario = $test->scenario('Browse');
        $scenario->step('Home')->get($this->server->url() . '/');
        $scenario->step('Other')->get($this->server->url() . '/ok');

        $steps = static fn (Result $result): array => array_merge(...array_map(
            static fn ($scenario): array => $scenario->steps,
            $result->scenarios
        ));

        $with = $steps($test->histograms()->run());
        $this->assertCount(2, $with);
        foreach ($with as $step) {
            $histogram = $step->histogram();
            $this->assertIsString($histogram, $step->name);
            $decoded = base64_decode($histogram, true);
            $this->assertIsString($decoded, $step->name);
            $this->assertNotSame('', $decoded, $step->name);
        }

        $without = $steps($test->histograms(false)->run());
        $this->assertCount(2, $without);
        foreach ($without as $step) {
            $this->assertNull($step->histogram(), $step->name);
        }
    }

    public function testRunPrintsEachResultOnceAndNothingElse(): void
    {
        $process = new Process([
            PHP_BINARY,
            __DIR__ . '/fixtures/two-runs.php',
            dirname(__DIR__) . '/vendor/autoload.php',
            self::engine()->binaryPath(),
            $this->server->url() . '/',
        ]);
        $process->setTimeout(60);

        $process->run();

        $this->assertSame('', $process->getErrorOutput());
        $this->assertMatchesRegularExpression(
            '~\A' . self::printed('Shop: Passed')
                . self::printed('Shop: Failed', '  Why            p95 < 1us \(actual [\d.]+m?s\)\n') . '\z~',
            $process->getOutput()
        );
        $this->assertSame(0, $process->getExitCode());
    }

    public function testRunWithoutEngineSaysThatItDownloadsTheEngineFirst(): void
    {
        $root = sys_get_temp_dir() . '/volt-test-locate-run-' . bin2hex(random_bytes(6));
        mkdir($root . '/vendor', 0755, true);
        mkdir($root . '/empty');
        $engine = self::engine()->binaryPath();
        $engineHash = hash_file('sha256', $engine);
        $installed = $root . '/vendor/bin/' . basename($engine);

        try {
            $process = new Process(
                [
                    PHP_BINARY,
                    __DIR__ . '/fixtures/locate-run.php',
                    dirname(__DIR__) . '/vendor/autoload.php',
                    $engine,
                    $root . '/downloads.log',
                    $this->server->url() . '/',
                ],
                null,
                ['COMPOSER_VENDOR_DIR' => $root . '/vendor', 'VOLTTEST_BINARY' => false] + self::pathEnv($root . '/empty')
            );
            $process->setTimeout(60);

            $process->run();

            $this->assertMatchesRegularExpression('~\ADownloading the VoltTest engine v[\w.-]+ for [a-z]+-[a-z0-9]+\n\z~', $process->getErrorOutput());
            $this->assertMatchesRegularExpression('~\A' . self::printed('Located: Passed') . '\z~', $process->getOutput());
            $this->assertSame(0, $process->getExitCode());
            $this->assertSame(1, count(file($root . '/downloads.log') ?: []), 'run() did not download the engine exactly once');
            $this->assertSame($engineHash, hash_file('sha256', $installed));
            $this->assertSame($engineHash, hash_file('sha256', $engine), 'The installed engine was replaced');
        } finally {
            foreach ([$installed, $root . '/vendor/bin/.volt-test-version', $root . '/vendor/bin/.volt-test.lock', $root . '/downloads.log'] as $file) {
                @unlink($file);
            }
            @rmdir($root . '/vendor/bin');
            @rmdir($root . '/vendor');
            @rmdir($root . '/empty');
            @rmdir($root);
        }
    }

    public function testRunWithoutEngineUsesTheEngineOnPathAndPrintsOnlyTheResult(): void
    {
        $root = sys_get_temp_dir() . '/volt-test-path-run-' . bin2hex(random_bytes(6));
        mkdir($root . '/vendor', 0755, true);
        mkdir($root . '/path');
        $engine = self::engine()->binaryPath();
        $onPath = $root . '/path/' . basename($engine);
        copy($engine, $onPath);
        chmod($onPath, 0755);

        try {
            $process = new Process(
                [
                    PHP_BINARY,
                    __DIR__ . '/fixtures/locate-run.php',
                    dirname(__DIR__) . '/vendor/autoload.php',
                    $engine,
                    $root . '/downloads.log',
                    $this->server->url() . '/',
                ],
                null,
                // An empty vendor dir: falling through to Composer's bin directory would log a download.
                ['COMPOSER_VENDOR_DIR' => $root . '/vendor', 'VOLTTEST_BINARY' => false] + self::pathEnv($root . '/path')
            );
            $process->setTimeout(60);

            $process->run();

            $this->assertSame('', $process->getErrorOutput());
            $this->assertMatchesRegularExpression('~\A' . self::printed('Located: Passed') . '\z~', $process->getOutput());
            $this->assertSame(0, $process->getExitCode());
            $this->assertFileDoesNotExist($root . '/downloads.log', 'run() installed an engine instead of using the one on PATH');
            $this->assertFileDoesNotExist($root . '/vendor/bin');
        } finally {
            self::removeTree($root);
        }
    }

    /**
     * A pattern for the text of a run without a failed request. The numbers differ in every run.
     */
    private static function printed(string $verdict, string $why = ''): string
    {
        $time = '[\d.]+m?s';

        return "\\n{$verdict}\\n{$why}  Requests       \\d+ in {$time} \\([\\d.]+ per second\\), 0 failed\\n"
            . "  Response time  p50 {$time}, p95 {$time}, max {$time}\\n  Iterations     \\d+ finished\\n\\n";
    }

    /**
     * The request target of each request the local server got, in order: it handles one at a time.
     *
     * @return list<string>
     */
    private function requestPaths(): array
    {
        $log = $this->server->logFile();
        $this->assertNotNull($log);
        clearstatcache(true, $log);
        preg_match_all('/^request: [A-Z]+ (\S+?)\r?$/m', (string) file_get_contents($log), $matches);

        return $matches[1];
    }

    /**
     * The decoded query of each request to $path, in order.
     *
     * @return list<array<array-key, mixed>>
     */
    private function queriesTo(string $path): array
    {
        $queries = [];
        foreach ($this->requestPaths() as $target) {
            if (parse_url($target, PHP_URL_PATH) === $path) {
                parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
                $queries[] = $query;
            }
        }

        return $queries;
    }

    private function assertCheckPassed(Result $result, string $name): void
    {
        $checks = array_values(array_filter($result->checks, static fn (CheckResult $c): bool => $c->name === $name));
        $this->assertCount(1, $checks, "check '{$name}'");
        $this->assertSame([1, 0], [$checks[0]->passes, $checks[0]->fails], "check '{$name}' passes and fails");
    }

    /**
     * The requests to /redirect, /ok and /hops/<n>, in order.
     *
     * @return list<string>
     */
    private function redirectPaths(): array
    {
        return array_values(array_filter(
            $this->requestPaths(),
            static fn (string $p): bool => in_array($p, ['/redirect', '/ok'], true) || str_starts_with($p, '/hops/')
        ));
    }

    /**
     * What $run throws, with the whole arguments in its trace, whatever php.ini says.
     *
     * @param \Closure(): mixed $run
     */
    private function engineError(\Closure $run): EngineException
    {
        $ignore = ini_set('zend.exception_ignore_args', '0');
        $length = ini_set('zend.exception_string_param_max_len', '1000000');

        try {
            $run();
        } catch (EngineException $e) {
            return $e;
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignore);
            ini_set('zend.exception_string_param_max_len', (string) $length);
        }

        $this->fail('run() did not throw');
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                self::removeTree($path . '/' . $entry);
            }
        }
        rmdir($path);
    }

    /**
     * PATH for a child process, holding only $dir.
     *
     * @return array<string, string>
     */
    private static function pathEnv(string $dir): array
    {
        // Windows names it Path, and the child must not inherit both.
        return PHP_OS_FAMILY === 'Windows' ? ['PATH' => $dir, 'Path' => $dir] : ['PATH' => $dir];
    }

    private function test(string $duration): VoltTest
    {
        $test = VoltTest::create('Smoke')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 2, duration: $duration));
        $test->scenario('Browse')
            ->step('Home')
            ->get($this->server->url() . '/')
            ->thinkTime('20ms')
            ->checkStatus(200, name: 'ok');

        return $test;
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
