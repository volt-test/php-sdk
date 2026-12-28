<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudClient;
use VoltTest\Data\Csv;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\ScenarioBuilder;
use VoltTest\VoltTest;

/**
 * ScenarioBuilder::load() and ScenarioBuilder::startAt(), and the test-level load when every load scenario has its own.
 */
class ScenarioLoadTest extends TestCase
{
    private const URL = 'https://shop.example.com/';

    private const API_KEY = 'vt_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const UNUSED_TEST_LOAD = 'the test-level load (load(), or virtual_users, stages or load read by fromJson()) '
        . 'applies to no scenario: every load scenario has its own load; leave it out';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    /**
     * @return array<string, array{\Closure(): Load, array<string, mixed>}>
     */
    public static function loads(): array
    {
        return [
            'constant' => [
                static fn (): Load => Load::constant(virtualUsers: 5, duration: '4m', stopGrace: '10s'),
                ['type' => 'constant', 'duration' => '4m', 'virtual_users' => 5, 'stop_grace' => '10s'],
            ],
            'stages' => [
                static fn (): Load => Load::stages(initialVirtualUsers: 0, rampDownGrace: '15s', stopGrace: '5s')->rampTo(10, over: '1m')->hold('2m'),
                [
                    'type' => 'stages',
                    'stages' => [['duration' => '1m', 'target' => 10], ['duration' => '2m', 'target' => 10]],
                    'initial_virtual_users' => 0,
                    'stop_grace' => '5s',
                    'ramp_down_grace' => '15s',
                ],
            ],
            'rate' => [
                static fn (): Load => Load::rate(rate: 30, duration: Duration::minutes(3), preallocatedVirtualUsers: 5, maxVirtualUsers: 20, timeUnit: '1m', stopGrace: '0s'),
                ['type' => 'rate', 'rate' => 30, 'time_unit' => '1m', 'duration' => '3m', 'preallocated_virtual_users' => 5, 'max_virtual_users' => 20, 'stop_grace' => '0s'],
            ],
            'ramping rate' => [
                static fn (): Load => Load::rampingRate(preallocatedVirtualUsers: 2, maxVirtualUsers: 8, timeUnit: '1s', stopGrace: '20s')->rampTo(20, over: '1m')->rampTo(0, over: '30s'),
                [
                    'type' => 'ramping_rate',
                    'time_unit' => '1s',
                    'stages' => [['duration' => '1m', 'target' => 20], ['duration' => '30s', 'target' => 0]],
                    'preallocated_virtual_users' => 2,
                    'max_virtual_users' => 8,
                    'stop_grace' => '20s',
                ],
            ],
            'rate without its optional keys' => [
                static fn (): Load => Load::rate(rps: 5, duration: '1m', preallocatedVirtualUsers: 1),
                ['type' => 'rate', 'rate' => 5, 'time_unit' => '1s', 'duration' => '1m', 'preallocated_virtual_users' => 1],
            ],
            'stages without its optional keys' => [
                static fn (): Load => Load::stages()->rampTo(3, over: '10s'),
                ['type' => 'stages', 'stages' => [['duration' => '10s', 'target' => 3]]],
            ],
        ];
    }

    /**
     * @param \Closure(): Load $load
     * @param array<string, mixed> $expected
     */
    #[DataProvider('loads')]
    public function testEachLoadTypeIsWrittenInsideTheScenarioInTheDefinitionsKeyOrder(\Closure $load, array $expected): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Plain')->step('Home')->get(self::URL);
        $test->scenario('Pool')->load($load())->startAt('1m')->step('Home')->get(self::URL);

        $definition = $test->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $scenario = self::scenarioAt($definition, 1);
        $this->assertSame($expected, $scenario['load']);
        $this->assertIsArray($scenario['load']);
        $this->assertSame(array_keys($expected), array_keys($scenario['load']));
        $this->assertSame(['name', 'description', 'steps', 'load', 'start_at'], array_keys($scenario));
        $this->assertSame('1m', $scenario['start_at']);
        self::assertNoVusKey($definition);
    }

    public function testLoadAndStartAtComeAfterEveryOtherScenarioKey(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('Pool', description: 'Own pool')
            ->thinkTime('1s')
            ->cookies(false)
            ->data(Csv::file('users.csv'))
            ->thresholds(['p95 < 500ms'])
            ->startAt(Duration::seconds(30))
            ->load(Load::constant(virtualUsers: 2, duration: '1m'));
        $scenario->step('Home')->get(self::URL);

        $definition = $test->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame(
            ['name', 'description', 'think_time', 'auto_handle_cookies', 'steps', 'data_config', 'thresholds', 'load', 'start_at'],
            array_keys(self::scenarioAt($definition, 0))
        );
        $this->assertSame('30s', self::scenarioAt($definition, 0)['start_at']);
    }

    public function testTheMethodsReturnTheScenario(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');

        $this->assertSame($scenario, $scenario->load(Load::constant(virtualUsers: 1, duration: '1s')));
        $this->assertSame($scenario, $scenario->startAt('1s'));
        $scenario->step('Home')->get(self::URL);
        $this->assertSame('2.0', $test->toArray()['schema_version']);
    }

    public function testALaterLoadReplacesTheEarlierOneAndARefusedOneKeepsIt(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('Pool')
            ->load(Load::constant(virtualUsers: 2, duration: '1m'))
            ->load(Load::rate(rps: 5, duration: '1m', preallocatedVirtualUsers: 1));
        $scenario->step('Home')->get(self::URL);

        try {
            $scenario->load(Load::constant(virtualUsers: 2));
            $this->fail('a constant load without duration was taken');
        } catch (ConfigException) {
        }

        $definition = $test->toArray();
        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame('rate', self::loadAt($definition, 0)['type'] ?? null);
    }

    public function testTestLevelConstantAndStagesStayFlatBesideAScenarioLoad(): void
    {
        $constant = VoltTest::create('T')->load(Load::constant(virtualUsers: 10, duration: '5m', rampUp: '30s', stopGrace: '1s'));
        $stages = VoltTest::create('T')->load(Load::stages(initialVirtualUsers: 2, rampDownGrace: '3s', stopGrace: '4s')->rampTo(5, over: '1m'));
        foreach ([$constant, $stages] as $test) {
            $test->scenario('Plain')->step('Home')->get(self::URL);
            $test->scenario('Pool')->load(Load::constant(virtualUsers: 1, duration: '1m', stopGrace: '9s'))->step('Home')->get(self::URL);
        }

        $flat = $constant->toArray();
        $this->assertSame('2.0', $flat['schema_version']);
        $this->assertSame(['schema_version', 'name', 'virtual_users', 'duration', 'ramp_up', 'stop_grace', 'thresholds', 'scenarios'], array_keys($flat));
        $this->assertSame([10, '5m', '30s', '1s'], [$flat['virtual_users'], $flat['duration'], $flat['ramp_up'], $flat['stop_grace']]);
        $this->assertSame('9s', self::loadAt($flat, 1)['stop_grace'] ?? null);

        $flat = $stages->toArray();
        $this->assertSame('2.0', $flat['schema_version']);
        $this->assertSame(['schema_version', 'name', 'stages', 'initial_virtual_users', 'ramp_down_grace', 'stop_grace', 'thresholds', 'scenarios'], array_keys($flat));
        $this->assertSame([2, '3s', '4s'], [$flat['initial_virtual_users'], $flat['ramp_down_grace'], $flat['stop_grace']]);
        $this->assertSame('9s', self::loadAt($flat, 1)['stop_grace'] ?? null);
    }

    public function testATestLevelRateKeepsStopGraceFlatAndAScenarioRateKeepsItInside(): void
    {
        $test = VoltTest::create('T')->load(Load::rate(rps: 5, duration: '1m', preallocatedVirtualUsers: 1, stopGrace: '1s'));
        $test->scenario('Plain')->step('Home')->get(self::URL);
        $test->scenario('Pool')->load(Load::rate(rps: 5, duration: '1m', preallocatedVirtualUsers: 1, stopGrace: '2s'))->step('Home')->get(self::URL);

        $definition = $test->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame('1s', $definition['stop_grace']);
        $this->assertIsArray($definition['load']);
        $this->assertArrayNotHasKey('stop_grace', $definition['load']);
        $this->assertSame('2s', self::loadAt($definition, 1)['stop_grace'] ?? null);
    }

    // --- refusals ---

    /**
     * @return array<string, array{\Closure(VoltTest): mixed, string}>
     */
    public static function refusals(): array
    {
        $constant = static fn (): Load => Load::constant(virtualUsers: 1, duration: '1m');

        return [
            'load on a run_once scenario' => [
                static fn (VoltTest $t) => $t->scenario('Pool')->runOnce()->load($constant())->step('A')->get(self::URL),
                "scenario 'Pool': load does not apply to a run_once scenario, which runs once; leave load() out",
            ],
            'load on a teardown scenario, set before teardown()' => [
                static fn (VoltTest $t) => $t->scenario('Pool')->load($constant())->teardown()->step('A')->get(self::URL),
                "scenario 'Pool': load does not apply to a teardown scenario, which runs once; leave load() out",
            ],
            'a weight with load' => [
                static fn (VoltTest $t) => $t->scenario('Pool', weight: 2)->load($constant())->step('A')->get(self::URL),
                "scenario 'Pool': weight does not apply to a scenario with its own load, which is never picked by weight; leave the weight out",
            ],
            'startAt without load' => [
                static fn (VoltTest $t) => $t->scenario('Pool')->startAt('1m')->step('A')->get(self::URL),
                "scenario 'Pool': start_at needs a load on this scenario; call load() too, or leave startAt() out",
            ],
        ];
    }

    /**
     * @param \Closure(VoltTest): mixed $build
     */
    #[DataProvider('refusals')]
    public function testTheContractsScenarioLoadRulesAreRefusedWhenTheDefinitionIsWritten(\Closure $build, string $message): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Plain')->step('Home')->get(self::URL);
        $build($test);

        foreach ([
            'toArray()' => static fn () => $test->toArray(),
            'run()' => fn () => $this->runPayload($test),
            'cloud()' => static fn () => $test->cloud(self::API_KEY),
        ] as $method => $call) {
            try {
                $call();
                $this->fail("{$method} wrote the definition");
            } catch (ConfigException $e) {
                $this->assertSame($message, $e->getMessage(), $method);
            }
        }
    }

    public function testAWeightedScenarioWithLoadBesideUnweightedOnesGetsTheWeightMessage(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('A')->step('Home')->get(self::URL);
        $test->scenario('B')->step('Home')->get(self::URL);
        $test->scenario('Pool', weight: 3)->load(Load::constant(virtualUsers: 1, duration: '1m'))->step('Home')->get(self::URL);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Pool': weight does not apply to a scenario with its own load");

        $test->toArray();
    }

    public function testScenariosWithTheirOwnLoadAreLeftOutOfTheWeightCount(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse', weight: 3)->step('Home')->get(self::URL);
        $test->scenario('Buy', weight: 1)->step('Home')->get(self::URL);
        $test->scenario('Pool')->load(Load::constant(virtualUsers: 1, duration: '1m'))->step('Home')->get(self::URL);

        $definition = $test->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame(3, self::scenarioAt($definition, 0)['weight']);
        $this->assertArrayNotHasKey('weight', self::scenarioAt($definition, 2));
    }

    /**
     * @return array<string, array{\Closure(): Load, string}>
     */
    public static function badScenarioLoads(): array
    {
        return [
            'constant without duration' => [
                static fn (): Load => Load::constant(virtualUsers: 3),
                "scenario 'Pool': Load::constant() needs duration on a scenario, how long its virtual users run, such as '5m'",
            ],
            'constant with rampUp' => [
                static fn (): Load => Load::constant(virtualUsers: 3, duration: '1m', rampUp: '10s'),
                "scenario 'Pool': Load::constant() rampUp does not apply to a scenario's load; leave rampUp out, or ramp up with Load::stages()",
            ],
            'stages without a step' => [
                static fn (): Load => Load::stages(initialVirtualUsers: 2),
                "scenario 'Pool': Load::stages() needs at least one rampTo() or hold() step.",
            ],
            'ramping rate without a step' => [
                static fn (): Load => Load::rampingRate(preallocatedVirtualUsers: 2),
                "scenario 'Pool': Load::rampingRate() needs at least one rampTo() or hold() step.",
            ],
            'ramping rate that stays at 0' => [
                static fn (): Load => Load::rampingRate(preallocatedVirtualUsers: 2)->hold('1m'),
                "scenario 'Pool': Load::rampingRate() never goes above a rate of 0",
            ],
            'stages that stay at 0' => [
                static fn (): Load => Load::stages()->rampTo(0, over: '1m'),
                "scenario 'Pool': Load::stages() never goes above 0 virtual users, so the scenario would do nothing; "
                    . 'rampTo() a target above 0, or set initialVirtualUsers above 0',
            ],
            'stages that start and stay at 0' => [
                static fn (): Load => Load::stages(initialVirtualUsers: 0)->hold('1m'),
                "scenario 'Pool': Load::stages() never goes above 0 virtual users, so the scenario would do nothing; "
                    . 'rampTo() a target above 0, or set initialVirtualUsers above 0',
            ],
        ];
    }

    /**
     * @param \Closure(): Load $load
     */
    #[DataProvider('badScenarioLoads')]
    public function testALoadAScenarioCantTakeIsRefusedByLoad(\Closure $load, string $message): void
    {
        $scenario = VoltTest::create('T')->scenario('Pool');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        $scenario->load($load());
    }

    /**
     * With every option a scenario's load() takes set, each Load type writes only keys load() knows.
     */
    public function testEveryLoadTypeWritesOnlyKeysAScenarioLoadLists(): void
    {
        $constant = (new \ReflectionClassConstant(ScenarioBuilder::class, 'LOAD_KEYS'))->getValue();
        $this->assertIsArray($constant);
        $known = [];
        foreach ($constant as $key) {
            $this->assertIsString($key);
            $known[] = $key;
        }
        $loads = [
            Load::constant(virtualUsers: 5, duration: '4m', stopGrace: '10s'),
            Load::stages(initialVirtualUsers: 0, rampDownGrace: '15s', stopGrace: '5s')->rampTo(10, over: '1m'),
            Load::rate(rate: 30, duration: '3m', preallocatedVirtualUsers: 5, maxVirtualUsers: 20, timeUnit: '1m', stopGrace: '0s'),
            Load::rampingRate(preallocatedVirtualUsers: 2, maxVirtualUsers: 8, timeUnit: '1s', stopGrace: '20s')->rampTo(20, over: '1m'),
        ];
        foreach ($loads as $load) {
            $keys = array_keys(['type' => $load->type()] + $load->toArray());
            $this->assertSame([], array_values(array_diff($keys, $known)), $load->type());
        }
        // rampUp is the one option load() refuses, before it reads the keys.
        $rampUp = array_keys(Load::constant(virtualUsers: 1, duration: '1m', rampUp: '1s', stopGrace: '1s')->toArray());
        $this->assertSame(['ramp_up'], array_values(array_diff($rampUp, $known)));
    }

    /**
     * Stands in for a new Load option whose key LOAD_KEYS doesn't list yet.
     */
    public function testALoadKeyAScenarioLoadDoesNotListFailsLoudly(): void
    {
        $order = new \ReflectionMethod(ScenarioBuilder::class, 'inLoadKeyOrder');
        $this->assertSame(['type' => 'rate', 'rate' => 1], $order->invoke(null, 'rate', ['rate' => 1, 'type' => 'rate']));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage("Scenario::load(): a 'rate' load wrote the key 'zz_unknown', which a scenario's load does not list");

        $order->invoke(null, 'rate', ['type' => 'rate', 'rate' => 1, 'zz_unknown' => 1]);
    }

    public function testAStagesPoolThatStartsAboveZeroOrRampsAboveZeroIsWritten(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Drain')->load(Load::stages(initialVirtualUsers: 3)->rampTo(0, over: '1m'))->step('Home')->get(self::URL);
        $test->scenario('Default start')->load(Load::stages()->hold('1m'))->step('Home')->get(self::URL);
        $test->scenario('Ramp')->load(Load::stages(initialVirtualUsers: 0)->rampTo(0, over: '10s')->rampTo(2, over: '1m'))->step('Home')->get(self::URL);

        $definition = $test->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame([['duration' => '1m', 'target' => 0]], self::loadAt($definition, 0)['stages']);
        $this->assertSame([['duration' => '1m', 'target' => 1]], self::loadAt($definition, 1)['stages']);
        $this->assertSame([['duration' => '10s', 'target' => 0], ['duration' => '1m', 'target' => 2]], self::loadAt($definition, 2)['stages']);
    }

    /**
     * The definition format refuses a pool that stays at 0 on a scenario's load only.
     */
    public function testATestLevelStagesLoadThatStaysAtZeroIsWritten(): void
    {
        $test = VoltTest::create('T')->load(Load::stages(initialVirtualUsers: 0)->hold('1m'));
        $test->scenario('Plain')->step('Home')->get(self::URL);

        $definition = $test->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame([['duration' => '1m', 'target' => 0]], $definition['stages']);
        $this->assertSame(0, $definition['initial_virtual_users']);
    }

    /**
     * @return array<string, array{Duration|string}>
     */
    public static function badStartAts(): array
    {
        return [
            'zero' => ['0'],
            'zero seconds' => ['0s'],
            'zero Duration' => [Duration::seconds(0)],
            'negative' => ['-1s'],
            'not a duration' => ['soon'],
            'empty' => [''],
        ];
    }

    #[DataProvider('badStartAts')]
    public function testStartAtMustBeAPositiveDuration(Duration|string $startAt): void
    {
        $scenario = VoltTest::create('T')->scenario('Pool');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Pool': start_at must be a positive duration like '30s' or '5m'");

        $scenario->startAt($startAt);
    }

    // --- the test-level load when every load scenario has its own ---

    public function testOwnLoadOnlyWritesNoFlatLoadKeyInToArrayRunAndCloud(): void
    {
        $test = $this->ownLoadOnlyTest();

        $definitions = [
            'toArray()' => $test->toArray(),
            'run()' => $this->decode($this->runPayload($test)),
            'cloud()' => $this->decode($this->cloudPayload($test->cloud(self::API_KEY))),
        ];

        foreach ($definitions as $method => $definition) {
            $this->assertSame('2.0', $definition['schema_version'], $method);
            foreach (['virtual_users', 'duration', 'ramp_up', 'stages', 'load', 'initial_virtual_users', 'ramp_down_grace', 'stop_grace'] as $key) {
                $this->assertArrayNotHasKey($key, $definition, "{$method}: {$key}");
            }
            $this->assertCount(3, self::scenarios($definition), $method);
            self::assertNoVusKey($definition);
        }
    }

    public function testOwnLoadOnlyWithATestLoadIsRefusedInToArrayRunAndCloud(): void
    {
        $test = $this->ownLoadOnlyTest()->load(Load::constant(virtualUsers: 5, duration: '1m'));

        foreach ([
            'toArray()' => static fn () => $test->toArray(),
            'run()' => fn () => $this->runPayload($test),
            'cloud()' => static fn () => $test->cloud(self::API_KEY),
        ] as $method => $call) {
            try {
                $call();
                $this->fail("{$method} wrote a test load that applies to no scenario");
            } catch (ConfigException $e) {
                $this->assertSame(self::UNUSED_TEST_LOAD, $e->getMessage(), $method);
            }
        }
    }

    public function testAPlainScenarioAddedLaterBringsTheDefaultVirtualUserBack(): void
    {
        $test = $this->ownLoadOnlyTest();
        $this->assertArrayNotHasKey('virtual_users', $test->toArray());

        $test->scenario('Plain')->step('Home')->get(self::URL);

        $definition = $test->toArray();
        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame(1, $definition['virtual_users']);
        $this->assertSame(1, $this->decode($this->runPayload($test))['virtual_users']);
    }

    public function testMixedScenariosAndScenariosWithoutOwnLoadKeepTheDefaultVirtualUser(): void
    {
        $mixed = VoltTest::create('Mixed');
        $mixed->scenario('Pool')->load(Load::constant(virtualUsers: 2, duration: '1m'))->step('Home')->get(self::URL);
        $mixed->scenario('Plain')->step('Home')->get(self::URL);

        $plain = VoltTest::create('x');
        $plain->scenario('Plain')->step('Home')->get(self::URL);

        $onlyRunOnce = VoltTest::create('No load scenario');

        foreach ([$mixed, $plain, $onlyRunOnce] as $test) {
            $definition = $test->toArray();
            $this->assertSame('2.0', $definition['schema_version']);
            $this->assertIsString($definition['name']);
            $this->assertSame(1, $definition['virtual_users'], $definition['name']);
        }
    }

    public function testAnImportedPlainScenarioBesideABuiltPoolKeepsTheTestLoad(): void
    {
        $test = VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":4,"scenarios":['
            . '{"name":"Plain","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}');
        $test->scenario('Pool')->load(Load::constant(virtualUsers: 1, duration: '1m'))->step('Home')->get(self::URL);

        $definition = $test->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame(4, $definition['virtual_users']);
    }

    public function testAnImportedOwnLoadOnlyTestTakesBuiltScenarios(): void
    {
        $json = '{"schema_version":"2.0","name":"T","scenarios":['
            . '{"name":"Imported","load":{"type":"constant","virtual_users":1,"duration":"1s"},"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}';

        $pool = VoltTest::fromJson($json);
        $pool->scenario('Pool')->load(Load::rate(rps: 1, duration: '1s', preallocatedVirtualUsers: 1))->step('Home')->get(self::URL);
        $definition = $pool->toArray();
        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertArrayNotHasKey('virtual_users', $definition);

        $plain = VoltTest::fromJson($json);
        $plain->scenario('Plain')->step('Home')->get(self::URL);
        $this->assertSame(1, $plain->toArray()['virtual_users']);

        $withLoad = VoltTest::fromJson($json)->load(Load::constant(virtualUsers: 2));
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(self::UNUSED_TEST_LOAD);
        $withLoad->toArray();
    }

    public function testAFlatLoadReadByFromJsonThatAppliesToNoScenarioGetsAMessageNamingIt(): void
    {
        $test = VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":5,"duration":"1m"}');
        $test->scenario('Pool')->load(Load::constant(virtualUsers: 1, duration: '1m'))->step('Home')->get(self::URL);

        try {
            $test->toArray();
            $this->fail('a test load that applies to no scenario was written');
        } catch (ConfigException $e) {
            $this->assertSame(self::UNUSED_TEST_LOAD, $e->getMessage());
        }

        $test->scenario('Plain')->step('Home')->get(self::URL);
        $definition = $test->toArray();
        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame([5, '1m'], [$definition['virtual_users'], $definition['duration']]);
    }

    private function ownLoadOnlyTest(): VoltTest
    {
        $test = VoltTest::create('Pools');
        $test->scenario('Seed')->runOnce()->step('Seed')->get(self::URL);
        $test->scenario('Browse')->load(Load::stages()->rampTo(2, over: '10s'))->step('Home')->get(self::URL);
        $test->scenario('API')->load(Load::rate(rps: 5, duration: '10s', preallocatedVirtualUsers: 1))->startAt('5s')->step('Home')->get(self::URL);

        return $test;
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return list<mixed>
     */
    private static function scenarios(array $definition): array
    {
        $scenarios = $definition['scenarios'] ?? null;
        self::assertIsArray($scenarios);
        self::assertTrue(array_is_list($scenarios));

        return $scenarios;
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return array<array-key, mixed>
     */
    private static function scenarioAt(array $definition, int $i): array
    {
        $scenario = self::scenarios($definition)[$i] ?? null;
        self::assertIsArray($scenario);

        return $scenario;
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return array<array-key, mixed>
     */
    private static function loadAt(array $definition, int $i): array
    {
        $load = self::scenarioAt($definition, $i)['load'] ?? null;
        self::assertIsArray($load);

        return $load;
    }

    /**
     * Fails when any key at any depth contains "vus".
     */
    private static function assertNoVusKey(mixed $value, string $path = ''): void
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (! is_array($value)) {
            return;
        }
        foreach ($value as $key => $child) {
            self::assertStringNotContainsString('vus', strtolower((string) $key), $path . '.' . $key);
            self::assertNoVusKey($child, $path . '.' . $key);
        }
    }

    /**
     * What run() writes to the engine for $test.
     */
    private function runPayload(VoltTest $test): string
    {
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);
        $test->run();

        return $processManager->getWrittenInput();
    }

    private function cloudPayload(CloudClient $client): string
    {
        $definition = (new \ReflectionProperty(CloudClient::class, 'definition'))->getValue($client);
        $this->assertInstanceOf(\SensitiveParameterValue::class, $definition);
        $json = $definition->getValue();
        $this->assertIsString($json);

        return $json;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
