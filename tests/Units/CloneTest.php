<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Scenarios\BuyerScenario;
use Tests\Scenarios\ClosureScenario;
use Tests\Scenarios\VisitorScenario;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\Steps;
use VoltTest\VoltTest;

/**
 * clone $test gives an independent test: a change to one of the two never shows in the JSON of the
 * other.
 */
class CloneTest extends TestCase
{
    private const IMPORTED = '{"schema_version":"2.0","name":"T","virtual_users":3,"duration":"1m","scenarios":[{"name":"S","vars":{},'
        . '"steps":[{"name":"A","request":{"method":"POST","url":"https://example.com/","body_json":{"price":19.90,"empty":{}}}}]}]}';

    private VoltTest $test;

    // Kept by the script, so they belong to $test and not to a copy.
    private ScenarioBuilder $scenario;

    private Step $step;

    private Step $stepInGroup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->test = VoltTest::create('T')->target('https://shop.example.com')
            ->load(Load::constant(virtualUsers: 5, duration: '1m'))
            ->http(maxRedirects: 3)
            ->thresholds(['p95 < 800ms'])
            ->vars(['currency' => 'EUR'])
            ->cookies(['locale' => 'de-DE']);
        $this->scenario = $this->test->scenario('Shop')->vars(['size' => 'M'])->cookies(['theme' => 'dark']);
        $this->step = $this->scenario->step('Order')->post('/order')
            ->json(['price' => 19.123456789012345, 'lines' => [['customer' => (object) ['name' => 'Ada']]]]);
        $this->scenario->steps(function (Steps $s): void {
            $s->repeat('Wait', until: 'status == 200', max: 3, steps: function (Steps $group): void {
                $this->stepInGroup = $group->step('Poll')->get('/poll');
            });
        });
    }

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- a change to one ---

    public function testTwoCopiesOfABaseTestRunTheirOwnLoad(): void
    {
        $before = $this->test->toJson();
        $small = (clone $this->test)->load(Load::constant(virtualUsers: 10, duration: '1m'));
        $large = (clone $this->test)->load(Load::constant(virtualUsers: 1000, duration: '1m'));

        $this->assertSame(10, $small->toArray()['virtual_users']);
        $this->assertSame(1000, $large->toArray()['virtual_users']);
        $this->assertSame($before, $this->test->toJson());
    }

    /**
     * @return array<string, array{\Closure(VoltTest): mixed}>
     */
    public static function changes(): array
    {
        return [
            'name' => [static fn (VoltTest $t) => $t->setName('Other')],
            'description' => [static fn (VoltTest $t) => $t->setDescription('Other')],
            'target' => [static fn (VoltTest $t) => $t->target('https://staging.example.com')],
            'load' => [static fn (VoltTest $t) => $t->load(Load::constant(virtualUsers: 10, duration: '1m'))],
            'http' => [static fn (VoltTest $t) => $t->http(maxRedirects: 5)],
            'tls' => [static fn (VoltTest $t) => $t->tls(insecureSkipVerify: true)],
            'expected statuses' => [static fn (VoltTest $t) => $t->expectedStatuses([404])],
            'thresholds' => [static fn (VoltTest $t) => $t->thresholds(['p99 < 2s'])],
            'vars' => [static fn (VoltTest $t) => $t->vars(['currency' => 'CHF'])],
            'cookies' => [static fn (VoltTest $t) => $t->cookies(['locale' => 'en-GB'])],
            'a new scenario' => [static fn (VoltTest $t) => $t->scenario('New')->step('Home')->get('/')],
            'a new scenario class' => [static fn (VoltTest $t) => $t->scenarios([BuyerScenario::class])],
        ];
    }

    /**
     * @param \Closure(VoltTest): mixed $change
     */
    #[DataProvider('changes')]
    public function testAChangeStaysInTheTestItIsMadeOn(\Closure $change): void
    {
        $this->assertStaysInOne($this->test, $change);
    }

    /**
     * @return array<string, array{\Closure(self): mixed}>
     */
    public static function keptChanges(): array
    {
        return [
            'scenario: think time' => [static fn (self $case) => $case->scenario->thinkTime('1s')],
            'scenario: vars' => [static fn (self $case) => $case->scenario->vars(['size' => 'L'])],
            'scenario: cookies' => [static fn (self $case) => $case->scenario->cookies(['theme' => 'light'])],
            'scenario: thresholds' => [static fn (self $case) => $case->scenario->thresholds(['p99 < 2s'])],
            'scenario: a new step' => [static fn (self $case) => $case->scenario->step('New')->get('/new')],
            'step: request' => [static fn (self $case) => $case->step->header('X-Shop', '1')],
            'step: a new json() body' => [static fn (self $case) => $case->step->json(['price' => 1])],
            'step: think time' => [static fn (self $case) => $case->step->thinkTime('1s')],
            'step: a check' => [static fn (self $case) => $case->step->checkStatus(200)],
            'step: an extractor' => [static fn (self $case) => $case->step->extractJson('id', 'id')],
            'step in a group: request' => [static fn (self $case) => $case->stepInGroup->header('X-Shop', '1')],
            'step in a group: a check' => [static fn (self $case) => $case->stepInGroup->checkStatus(200)],
        ];
    }

    /**
     * @param \Closure(self): mixed $change
     */
    #[DataProvider('keptChanges')]
    public function testAKeptScenarioOrStepBelongsToTheOriginal(\Closure $change): void
    {
        $before = $this->test->toJson();
        $copy = clone $this->test;

        $change($this);

        $this->assertNotSame($before, $this->test->toJson(), 'The row changes nothing');
        $this->assertSame($before, $copy->toJson());
    }

    public function testACopyOfACopyIsIndependentToo(): void
    {
        $this->assertStaysInOne(clone $this->test, static fn (VoltTest $t) => $t->vars(['currency' => 'CHF']));
    }

    // --- a test read by fromJson() ---

    /**
     * @return array<string, array{\Closure(VoltTest): mixed}>
     */
    public static function importedChanges(): array
    {
        return array_intersect_key(self::changes(), ['name' => 1, 'load' => 1]) + [
            'a new scenario' => [static fn (VoltTest $t) => $t->scenario('New')->step('Home')->get('https://example.com/')],
        ];
    }

    /**
     * @param \Closure(VoltTest): mixed $change
     */
    #[DataProvider('importedChanges')]
    public function testAChangeStaysInTheImportedTestItIsMadeOn(\Closure $change): void
    {
        $this->assertStaysInOne(VoltTest::fromJson(self::IMPORTED), $change);
    }

    // --- a copy made while a closure adds steps ---

    public function testACopyMadeWhileStepsAreAddedKeepsTheStepsOfThatMoment(): void
    {
        $test = VoltTest::create('T')->target('https://shop.example.com');
        /** @var list<array{string, VoltTest}> $copies The JSON of the original, and the copy. */
        $copies = [];
        $copy = static function () use ($test, &$copies): void {
            $copies[] = [$test->toJson(), clone $test];
        };
        $test->scenario('Shop')->steps(static function (Steps $s) use ($copy): void {
            $s->step('Home')->get('/');
            $copy();
            $s->repeat('Wait', until: 'status == 200', max: 3, steps: static function (Steps $group) use ($copy): void {
                // An empty group, which the engine refuses with the path of the group.
                $copy();
                $group->step('Poll')->get('/poll');
                $copy();
                $group->step('Events')->get('/events');
            });
            $copy();
            $s->step('Done')->get('/done');
        });

        $steps = [];
        foreach ($copies as [$then, $copied]) {
            $this->assertSame($then, $copied->toJson());
            $steps[] = self::stepNames($copied);
        }
        $this->assertSame([
            ['Home'],
            ['Home', ['Wait']],
            ['Home', ['Wait', 'Poll']],
            ['Home', ['Wait', 'Poll', 'Events']],
        ], $steps);
        $this->assertSame(['Home', ['Wait', 'Poll', 'Events'], 'Done'], self::stepNames($test));
    }

    public function testACopyMadeInAScenarioClassDoesNotHaveItsScenario(): void
    {
        $copy = null;
        $this->test->scenarios([new ClosureScenario(function (Steps $s) use (&$copy): void {
            $s->step('Home')->get('/');
            $copy = clone $this->test;
        }, 'Class')]);

        $this->assertInstanceOf(VoltTest::class, $copy);
        $this->assertSame(['Shop'], array_column((array) $copy->toArray()['scenarios'], 'name'));
        $this->assertSame(['Shop', 'Class'], array_column((array) $this->test->toArray()['scenarios'], 'name'));
    }

    public function testACopyMadeInAGroupHasNoOpenGroup(): void
    {
        $copy = null;
        $this->scenario->steps(function (Steps $s) use (&$copy): void {
            $s->repeat('Again', until: 'status == 200', max: 3, steps: function (Steps $group) use (&$copy): void {
                $group->step('First')->get('/first');
                $copy = clone $this->test;
            });
        });
        $this->assertInstanceOf(VoltTest::class, $copy);
        // Only reachable this way: scenario() never returns a scenario the copy already has.
        $scenarios = (new \ReflectionProperty(VoltTest::class, 'scenarios'))->getValue($copy);
        $this->assertIsArray($scenarios);
        $this->assertInstanceOf(ScenarioBuilder::class, $scenarios[0]);

        $scenarios[0]->steps(static fn (Steps $s) => $s->repeat('Third', 'status == 200', 3, static fn (Steps $group) => $group->step('Last')->get('/last')));

        $this->assertSame(['Order', ['Wait', 'Poll'], ['Again', 'First'], ['Third', 'Last']], self::stepNames($copy));
    }

    // --- runs and dumps ---

    public function testTheResultOfACopyFindsScenariosByClass(): void
    {
        $manager = new TestableProcessManager();
        $test = VoltTest::create('T')->target('https://shop.example.com')->scenarios([BuyerScenario::class]);
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);
        $copy = (clone $test)->scenarios([VisitorScenario::class]);
        $manager->setMockOutput('{"passed":true,"status":"completed","scenario_stats":[{"scenario_name":"Buyer"},{"scenario_name":"Visitor"}]}' . "\n");

        $result = $copy->run();
        $this->assertSame('Buyer', $result->scenario(BuyerScenario::class)->name);
        $this->assertSame('Visitor', $result->scenario(VisitorScenario::class)->name);

        $result = $test->run();
        $this->assertSame('Buyer', $result->scenario(BuyerScenario::class)->name);
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage("The result has no scenario named '" . VisitorScenario::class . "'");
        $result->scenario(VisitorScenario::class);
    }

    public function testADumpOfACopyShowsWhatTheOriginalShows(): void
    {
        $test = $this->test->tls(clientCert: '/certs/client.pem', clientKey: '/certs/client.key');

        // Not assertSame(), which would print both.
        $this->assertTrue(print_r($test, true) === print_r(clone $test, true));
    }

    // --- helpers ---

    /**
     * Makes the change on a copy, and then on the original, and checks that the other of the two
     * writes the same JSON as before.
     *
     * @param \Closure(VoltTest): mixed $change
     */
    private function assertStaysInOne(VoltTest $test, \Closure $change): void
    {
        $before = $test->toJson();
        $copy = clone $test;
        $this->assertSame($before, $copy->toJson());

        $change($copy);
        $this->assertNotSame($before, $copy->toJson(), 'The row changes nothing');
        $this->assertSame($before, $test->toJson(), 'A change to the copy shows in the original');

        $copy = clone $test;
        $change($test);
        $this->assertNotSame($before, $test->toJson(), 'The row changes nothing');
        $this->assertSame($before, $copy->toJson(), 'A change to the original shows in the copy');
    }

    /**
     * The names of the first scenario's steps; a step group is a list of its name and its steps' names.
     *
     * @return list<mixed>
     */
    private static function stepNames(VoltTest $test): array
    {
        $names = [];
        /** @var array{scenarios: list<array{steps: list<array{name: string, steps?: list<array{name: string}>}>}>} $array */
        $array = $test->toArray();
        foreach ($array['scenarios'][0]['steps'] as $step) {
            $names[] = isset($step['steps']) ? [$step['name'], ...array_column($step['steps'], 'name')] : $step['name'];
        }

        return $names;
    }
}
