<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\RawJson;
use VoltTest\VoltTest;

/**
 * fromJson() with scenarios that have their own load, and its refusal of nulls and repeated keys in scenarios.
 */
class FromJsonScenarioLoadTest extends TestCase
{
    private const STEPS = '"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]';

    private const POOL = '{"name":"Pool","load":{"type":"constant","virtual_users":1,"duration":"1s"},' . self::STEPS . '}';

    private const SETUP = '{"name":"Setup","run_once":true,' . self::STEPS . '}';

    private const CLEANUP = '{"name":"Cleanup","teardown":true,' . self::STEPS . '}';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- own load only ---

    public function testAnOwnLoadOnlyDefinitionIsReadAndWrittenWithoutFlatLoadKeys(): void
    {
        $json = $this->definition('', self::SETUP . ',' . self::POOL . ',' . self::CLEANUP);

        $definition = VoltTest::fromJson($json)->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame(['schema_version', 'name', 'scenarios'], array_keys($definition));
        $this->assertSame(json_decode($json, true), json_decode(VoltTest::fromJson($json)->toJson(), true));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function zeroFlatKeys(): array
    {
        return [
            'virtual_users 0' => [',"virtual_users":0'],
            'duration ""' => [',"duration":""'],
            'ramp_up ""' => [',"ramp_up":""'],
            'stages []' => [',"stages":[]'],
            'ramp_down_grace ""' => [',"ramp_down_grace":""'],
            'stop_grace ""' => [',"stop_grace":""'],
            'all of them' => [',"virtual_users":0,"duration":"","ramp_up":"","stages":[],"ramp_down_grace":"","stop_grace":""'],
        ];
    }

    /**
     * A key holding its zero value reads as not set, as the definition format reads it.
     */
    #[DataProvider('zeroFlatKeys')]
    public function testAFlatLoadKeyHoldingItsZeroValueIsReadAsNotSet(string $flat): void
    {
        $definition = VoltTest::fromJson($this->definition($flat, self::POOL))->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame(['schema_version', 'name', 'scenarios'], array_keys($definition));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function setFlatKeys(): array
    {
        $sentinel = '"zz-sentinel"';

        return [
            'virtual_users' => [',"virtual_users":7', 'virtual_users'],
            'duration' => [',"duration":' . $sentinel, 'duration'],
            'ramp_up' => [',"ramp_up":' . $sentinel, 'ramp_up'],
            'stages' => [',"stages":[{"duration":"1s","target":7}]', 'stages'],
            'load' => [',"load":{"type":"rate","rate":7,"duration":"1s","preallocated_virtual_users":1}', 'load'],
            'an invalid load is not read' => [',"load":{"type":"zz-sentinel"}', 'load'],
            'initial_virtual_users 0, which is a value' => [',"initial_virtual_users":0', 'initial_virtual_users'],
            'initial_virtual_users' => [',"initial_virtual_users":7', 'initial_virtual_users'],
            'ramp_down_grace' => [',"ramp_down_grace":' . $sentinel, 'ramp_down_grace'],
            'stop_grace' => [',"stop_grace":' . $sentinel, 'stop_grace'],
            'stop_grace beside a load: load comes first' => [',"stop_grace":' . $sentinel . ',"load":{"type":"zz-sentinel"}', 'load'],
            'the first in the definition format\'s order' => [',"stop_grace":' . $sentinel . ',"ramp_up":' . $sentinel . ',"virtual_users":0', 'ramp_up'],
        ];
    }

    #[DataProvider('setFlatKeys')]
    public function testAFlatLoadKeyHoldingAValueIsRefusedWhenEveryLoadScenarioHasItsOwnLoad(string $flat, string $key): void
    {
        try {
            VoltTest::fromJson($this->definition($flat, self::SETUP . ',' . self::POOL));
            $this->fail("{$key} was read");
        } catch (ConfigException $e) {
            $this->assertSame(
                "fromJson(): {$key} applies to no scenario: every load scenario has its own load; leave the top-level {$key} out",
                $e->getMessage()
            );
            $this->assertStringNotContainsString('sentinel', $e->getMessage());
            $this->assertStringNotContainsString('7', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function wronglyTypedFlatKeys(): array
    {
        return [
            'virtual_users' => [',"virtual_users":"5"', 'fromJson(): virtual_users must be an integer of 0 or more'],
            'stages' => [',"stages":{}', 'fromJson(): stages must be a list'],
            'initial_virtual_users' => [',"initial_virtual_users":-1', 'fromJson(): initial_virtual_users must be an integer of 0 or more'],
            'stop_grace beside a load' => [',"load":{},"stop_grace":5', 'fromJson(): stop_grace must be a string, got int'],
        ];
    }

    #[DataProvider('wronglyTypedFlatKeys')]
    public function testFlatLoadKeysAreStillTypeCheckedWhenEveryLoadScenarioHasItsOwnLoad(string $flat, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        VoltTest::fromJson($this->definition($flat, self::POOL));
    }

    public function testFlatLoadKeysAreReadWhenSomeLoadScenarioHasNoLoadOfItsOwn(): void
    {
        $definition = VoltTest::fromJson($this->definition(',"virtual_users":3,"duration":"1m"', self::POOL . ',{"name":"Plain",' . self::STEPS . '}'))->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame([3, '1m'], [$definition['virtual_users'], $definition['duration']]);
    }

    public function testWithoutOwnLoadOnlyAndWithoutAFlatLoadKeyVirtualUsersIsRequired(): void
    {
        foreach ([
            self::POOL . ',{"name":"Plain",' . self::STEPS . '}',
            self::SETUP,
            '{"name":"Plain",' . self::STEPS . '}',
        ] as $scenarios) {
            try {
                VoltTest::fromJson($this->definition(',"virtual_users":0', $scenarios));
                $this->fail('a test without a load was read');
            } catch (ConfigException $e) {
                $this->assertSame('fromJson(): virtual_users is required (at least 1) unless stages or load are set', $e->getMessage());
            }
        }

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('fromJson(): virtual_users is required (at least 1) unless stages or load are set');
        VoltTest::fromJson('{"schema_version":"2.0","name":"T"}');
    }

    public function testScenariosAreReadBeforeTheFlatLoad(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('fromJson(): scenarios[0].name must be a non-blank string');

        VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":"bad","scenarios":[{"name":""}]}');
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function wronglyTypedScenarioKeys(): array
    {
        $steps = self::STEPS;
        $pool = self::POOL;

        return [
            'load an integer, nothing else set' => ['', '{"name":"S","load":5,' . $steps . '}', 'scenarios[0].load must be an object, got int'],
            'load a string beside virtual_users' => [',"virtual_users":1', '{"name":"S","load":"zz-sentinel",' . $steps . '}', 'scenarios[0].load must be an object, got string'],
            'load a list' => ['', '{"name":"S","load":[],' . $steps . '}', 'scenarios[0].load must be an object, got array'],
            'load a boolean' => [',"virtual_users":1', '{"name":"S","load":true,' . $steps . '}', 'scenarios[0].load must be an object, got bool'],
            'load a decimal number' => [',"virtual_users":1', '{"name":"S","load":1.5,' . $steps . '}', 'scenarios[0].load must be an object, got float'],
            'load an empty object' => ['', '{"name":"S","load":{},' . $steps . '}', 'scenarios[0].load.type is required (one of "constant", "stages", "rate", "ramping_rate")'],
            'run_once a string beside a pool' => ['', $pool . ',{"name":"S","run_once":"zz-sentinel",' . $steps . '}', 'scenarios[1].run_once must be true or false, got string'],
            'run_once 1 beside virtual_users' => [',"virtual_users":1', '{"name":"S","run_once":1,' . $steps . '},' . $pool, 'scenarios[0].run_once must be true or false, got int'],
            'run_once a decimal number' => [',"virtual_users":1', '{"name":"S","run_once":1.5,' . $steps . '}', 'scenarios[0].run_once must be true or false, got float'],
            'teardown a string beside a pool' => ['', $pool . ',{"name":"S","teardown":"zz-sentinel",' . $steps . '}', 'scenarios[1].teardown must be true or false, got string'],
            'teardown 0 beside virtual_users' => [',"virtual_users":1', '{"name":"S","teardown":0,' . $steps . '}', 'scenarios[0].teardown must be true or false, got int'],
        ];
    }

    /**
     * Refused before fromJson() decides whether every load scenario has its own load, which reads these keys.
     */
    #[DataProvider('wronglyTypedScenarioKeys')]
    public function testAScenarioLoadRunOnceOrTeardownOfTheWrongTypeIsRefusedNamingItsType(string $flat, string $scenarios, string $message): void
    {
        try {
            VoltTest::fromJson($this->definition($flat, $scenarios));
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertSame('fromJson(): ' . $message, $e->getMessage());
            $this->assertStringNotContainsString('sentinel', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function loadBesideRunOnceTeardownOrWeight(): array
    {
        $load = '"load":{"type":"constant","virtual_users":1,"duration":"1m"},';
        $plain = '{"name":"Plain",' . self::STEPS . '}';
        $runOnce = '{"name":"S","run_once":true,' . $load . self::STEPS . '}';
        $teardown = '{"name":"S","teardown":true,' . $load . self::STEPS . '}';
        $weighted = '{"name":"S","weight":424242,' . $load . self::STEPS . '}';
        $onceMessage = 'scenarios[1].load does not apply to a run_once scenario, which runs once; leave the load out';
        $teardownMessage = 'scenarios[1].load does not apply to a teardown scenario, which runs once; leave the load out';
        $weightMessage = 'scenarios[1].weight does not apply to a scenario with its own load, which is never picked by weight; leave the weight out';

        return [
            'run_once, own load only' => ['', self::POOL . ',' . $runOnce, $onceMessage],
            'run_once, beside virtual_users and a plain scenario' => [',"virtual_users":1', $plain . ',' . $runOnce, $onceMessage],
            'teardown, own load only' => ['', self::POOL . ',' . $teardown, $teardownMessage],
            'teardown, beside virtual_users and a plain scenario' => [',"virtual_users":1', $plain . ',' . $teardown, $teardownMessage],
            'run_once comes before weight' => ['', self::POOL . ',{"name":"S","run_once":true,"weight":424242,' . $load . self::STEPS . '}', $onceMessage],
            'weight, own load only' => ['', self::POOL . ',' . $weighted, $weightMessage],
            'weight, beside virtual_users and a plain scenario' => [',"virtual_users":1', $plain . ',' . $weighted, $weightMessage],
        ];
    }

    #[DataProvider('loadBesideRunOnceTeardownOrWeight')]
    public function testALoadOnARunOnceOrTeardownScenarioOrBesideAWeightIsRefused(string $flat, string $scenarios, string $message): void
    {
        try {
            VoltTest::fromJson($this->definition($flat, $scenarios));
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertSame('fromJson(): ' . $message, $e->getMessage());
            $this->assertStringNotContainsString('424242', $e->getMessage());
        }
    }

    public function testAZeroWeightBesideALoadAndAWeightWithoutALoadAreRead(): void
    {
        foreach ([
            ['', '{"name":"S","weight":0,"load":{"type":"constant","virtual_users":1,"duration":"1m"},' . self::STEPS . '}'],
            [',"virtual_users":1', self::POOL . ',{"name":"Plain","weight":3,' . self::STEPS . '}'],
            [',"virtual_users":1', '{"name":"S","weight":"3",' . self::STEPS . '}'],
        ] as [$flat, $scenarios]) {
            $json = $this->definition($flat, $scenarios);

            $test = VoltTest::fromJson($json);

            $this->assertSame('2.0', $test->toArray()['schema_version']);
            $this->assertSame(json_encode(json_decode($json)), json_encode(json_decode($test->toJson())));
        }
    }

    public function testRunOnceAndTeardownFalseAreRead(): void
    {
        $json = $this->definition(',"virtual_users":1', '{"name":"A","run_once":false,' . self::STEPS . '},{"name":"B","teardown":false,' . self::STEPS . '}');

        $definition = VoltTest::fromJson($json)->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame(json_decode($json, true), json_decode(VoltTest::fromJson($json)->toJson(), true));
    }

    // --- a scenario's load and start_at, read strictly ---

    /**
     * @return array<string, array{string, string}>
     */
    public static function badScenarioLoads(): array
    {
        $types = '"constant", "stages", "rate", "ramping_rate"';
        $takes = "a scenario's load takes type, rate, time_unit, duration, stages, virtual_users, preallocated_virtual_users, "
            . 'max_virtual_users, initial_virtual_users, stop_grace and ramp_down_grace';
        $constant = '"type":"constant","virtual_users":1,"duration":"1m"';
        $rate = '"type":"rate","rate":1,"duration":"1m","preallocated_virtual_users":1';
        $ramping = '"type":"ramping_rate","stages":[{"duration":"1m","target":1}],"preallocated_virtual_users":1';
        $stages = '"type":"stages","stages":[{"duration":"1m","target":1}]';

        return [
            'missing type' => ['{"rate":424242,"duration":"1m","preallocated_virtual_users":1}', 'scenarios[0].load.type is required (one of ' . $types . ')'],
            'unknown type' => ['{"type":"zz-sentinel"}', 'scenarios[0].load.type must be one of ' . $types],
            'int type' => ['{"type":424242}', 'scenarios[0].load.type must be one of ' . $types . ', got int'],
            'case-variant type' => ['{"type":"Rate","rate":1,"duration":"1m","preallocated_virtual_users":1}', 'scenarios[0].load.type must be one of ' . $types],
            'case-variant key' => ['{"Type":"rate","rate":1,"duration":"1m","preallocated_virtual_users":1}', "fromJson() does not support the scenarios[0].load key 'Type'; " . $takes],
            'the first unsupported key in document order' => ['{"zz_first":1,"type":"zz-sentinel","zz_second":1}', "fromJson() does not support the scenarios[0].load key 'zz_first'; " . $takes],
            'constant with rate' => ['{' . $constant . ',"rate":424242}', 'scenarios[0].load.rate does not apply to type constant'],
            'constant with time_unit' => ['{' . $constant . ',"time_unit":"1m"}', 'scenarios[0].load.time_unit does not apply to type constant'],
            'constant with stages' => ['{' . $constant . ',"stages":[{"duration":"1m","target":1}]}', 'scenarios[0].load.stages does not apply to type constant'],
            'constant with preallocated_virtual_users' => ['{' . $constant . ',"preallocated_virtual_users":424242}', 'scenarios[0].load.preallocated_virtual_users does not apply to type constant'],
            'constant with max_virtual_users' => ['{' . $constant . ',"max_virtual_users":424242}', 'scenarios[0].load.max_virtual_users does not apply to type constant'],
            'constant with ramp_down_grace' => ['{' . $constant . ',"ramp_down_grace":"0s"}', 'scenarios[0].load.ramp_down_grace does not apply to type constant'],
            'stages with duration' => ['{' . $stages . ',"duration":"1m"}', 'scenarios[0].load.duration does not apply to type stages'],
            'rate with virtual_users' => ['{' . $rate . ',"virtual_users":424242}', 'scenarios[0].load.virtual_users does not apply to type rate'],
            'ramping_rate with initial_virtual_users 0' => ['{' . $ramping . ',"initial_virtual_users":0}', 'scenarios[0].load.initial_virtual_users does not apply to type ramping_rate'],
            'ramping_rate with rate' => ['{' . $ramping . ',"rate":424242}', 'scenarios[0].load.rate does not apply to type ramping_rate'],
            'constant virtual_users a string' => ['{"type":"constant","virtual_users":"zz-sentinel","duration":"1m"}', 'scenarios[0].load.virtual_users must be an integer, got string'],
            'constant virtual_users a decimal' => ['{"type":"constant","virtual_users":1.5,"duration":"1m"}', 'scenarios[0].load.virtual_users must be an integer, got float'],
            'constant virtual_users negative' => ['{"type":"constant","virtual_users":-424242,"duration":"1m"}', 'scenarios[0].load.virtual_users must not be negative'],
            'constant duration a decimal' => ['{"type":"constant","virtual_users":1,"duration":1.5}', 'scenarios[0].load.duration must be a string, got float'],
            'constant duration not a duration' => ['{"type":"constant","virtual_users":1,"duration":"zz-sentinel"}', "scenarios[0].load.duration must be a positive duration such as '30s' or '5m'"],
            'constant stop_grace not a duration' => ['{' . $constant . ',"stop_grace":"zz-sentinel"}', "scenarios[0].load.stop_grace must be a duration of zero or more such as '30s'"],
            'stages initial_virtual_users a string' => ['{' . $stages . ',"initial_virtual_users":"zz-sentinel"}', 'scenarios[0].load.initial_virtual_users must be an integer, got string'],
            'stages a stage duration an int' => ['{"type":"stages","stages":[{"duration":424242,"target":1}]}', 'scenarios[0].load.stages[0].duration must be a string, got int'],
            'stages a stage key' => ['{"type":"stages","stages":[{"duration":"1m","Target":1}]}', "fromJson() does not support the scenarios[0].load.stages[0] key 'Target'; a stage takes duration and target"],
            'stages an object' => ['{"type":"stages","stages":{}}', 'scenarios[0].load.stages must be a list, got stdClass'],
            'stages ramp_down_grace an int' => ['{' . $stages . ',"ramp_down_grace":424242}', 'scenarios[0].load.ramp_down_grace must be a string, got int'],
            'rate rate a string' => ['{"type":"rate","rate":"zz-sentinel","duration":"1m","preallocated_virtual_users":1}', 'scenarios[0].load.rate must be an integer, got string'],
            'rate max below preallocated' => ['{"type":"rate","rate":1,"duration":"1m","preallocated_virtual_users":424242,"max_virtual_users":2}', 'scenarios[0].load.max_virtual_users must be at least preallocated_virtual_users, or left out'],
            'ramping_rate time_unit an int' => ['{' . $ramping . ',"time_unit":424242}', 'scenarios[0].load.time_unit must be a string, got int'],
            'constant without duration' => ['{"type":"constant","virtual_users":1}', 'scenarios[0].load.duration is required for type constant'],
            'constant without virtual_users' => ['{"type":"constant","duration":"1m"}', 'scenarios[0].load.virtual_users is required (at least 1) for type constant'],
            'stages without stages' => ['{"type":"stages","stages":[]}', 'scenarios[0].load.stages is required for type stages (at least one stage)'],
            'rate without rate' => ['{"type":"rate","duration":"1m","preallocated_virtual_users":1}', 'scenarios[0].load.rate is required (at least 1) for type rate'],
            'rate without preallocated_virtual_users' => ['{"type":"rate","rate":1,"duration":"1m"}', 'scenarios[0].load.preallocated_virtual_users is required (at least 1)'],
            'ramping_rate without stages' => ['{"type":"ramping_rate","preallocated_virtual_users":1}', 'scenarios[0].load.stages is required for type ramping_rate (at least one stage)'],
            'ramping_rate that stays at 0' => ['{"type":"ramping_rate","stages":[{"duration":"1m","target":0}],"preallocated_virtual_users":1}', 'scenarios[0].load never goes above a rate of 0, so the run would do nothing; set a stage target above 0'],
            'stages that stay at 0' => ['{"type":"stages","stages":[{"duration":"1m","target":0},{"duration":"1m"}]}', 'scenarios[0].load never goes above 0 virtual users, so the scenario would do nothing; set a stage target or initial_virtual_users above 0'],
            'stages that start and stay at 0' => ['{"type":"stages","stages":[{"duration":"1m","target":0}],"initial_virtual_users":0}', 'scenarios[0].load never goes above 0 virtual users, so the scenario would do nothing; set a stage target or initial_virtual_users above 0'],
        ];
    }

    /**
     * Each refusal also wins over the own-load-only message a virtual_users beside it would get.
     */
    #[DataProvider('badScenarioLoads')]
    public function testAScenarioLoadIsReadAsStrictlyAsTheTopLevelLoad(string $load, string $message): void
    {
        $this->assertRefusedWithAndWithoutVirtualUsers('{"name":"S","load":' . $load . ',' . self::STEPS . '}', $message);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badStartAts(): array
    {
        $load = '"load":{"type":"constant","virtual_users":1,"duration":"1m"},';

        return [
            'an int' => ['{"name":"S",' . $load . '"start_at":424242,' . self::STEPS . '}', 'scenarios[0].start_at must be a string, got int'],
            'zero' => ['{"name":"S",' . $load . '"start_at":"0s",' . self::STEPS . '}', "scenarios[0].start_at must be a positive duration such as '30s' or '5m'"],
            'not a duration' => ['{"name":"S",' . $load . '"start_at":"zz-sentinel",' . self::STEPS . '}', "scenarios[0].start_at must be a positive duration such as '30s' or '5m'"],
            'without a load' => ['{"name":"S","start_at":"1m",' . self::STEPS . '}', 'scenarios[0].start_at needs a load on this scenario; leave it out or add a load'],
        ];
    }

    #[DataProvider('badStartAts')]
    public function testStartAtMustBeAPositiveDurationBesideALoad(string $scenario, string $message): void
    {
        $this->assertRefusedWithAndWithoutVirtualUsers($scenario, $message);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function goodScenarioLoads(): array
    {
        return [
            'constant' => ['{"type":"constant","virtual_users":5,"duration":"4m","stop_grace":"10s"}'],
            'stages' => ['{"type":"stages","stages":[{"duration":"1m","target":10},{"duration":"30s"}],"initial_virtual_users":0,"stop_grace":"5s","ramp_down_grace":"0s"}'],
            'rate' => ['{"type":"rate","rate":30,"time_unit":"1m","duration":"3m","preallocated_virtual_users":5,"max_virtual_users":20,"stop_grace":"0s"}'],
            'ramping_rate' => ['{"type":"ramping_rate","time_unit":"1s","stages":[{"duration":"1m","target":20},{"duration":"30s","target":0}],"preallocated_virtual_users":2,"max_virtual_users":8,"stop_grace":"20s"}'],
            'keys of other types holding their zero value' => ['{"rate":0,"type":"constant","time_unit":"","virtual_users":1,"duration":"1m","stages":[],"preallocated_virtual_users":0,"max_virtual_users":0,"ramp_down_grace":""}'],
            'any key order' => ['{"preallocated_virtual_users":1,"duration":"1m","rate":1,"type":"rate"}'],
            'stages that start above 0 and drain to 0' => ['{"type":"stages","stages":[{"duration":"1m","target":0}],"initial_virtual_users":3}'],
            'stages with one target above 0' => ['{"type":"stages","stages":[{"duration":"1m","target":0},{"duration":"1m","target":1}],"initial_virtual_users":0}'],
        ];
    }

    #[DataProvider('goodScenarioLoads')]
    public function testAValidScenarioLoadIsWrittenBackAsRead(string $load): void
    {
        foreach (['', ',"virtual_users":1'] as $flat) {
            $json = $this->definition($flat, '{"name":"S","load":' . $load . ',"start_at":"30s",' . self::STEPS . '}' . ($flat === '' ? '' : ',{"name":"P",' . self::STEPS . '}'));

            $test = VoltTest::fromJson($json);

            $this->assertSame('2.0', $test->toArray()['schema_version']);
            $this->assertSame(json_encode(json_decode($json)), json_encode(json_decode($test->toJson())), $flat);
            $this->assertSame($load, json_encode(self::at(json_decode($test->toJson()), 'scenarios', 0, 'load')), $flat);
        }
    }

    public function testFromJsonReadsTheScenarioLoadKeysTheBuilderWrites(): void
    {
        $this->assertSame(
            (new \ReflectionClassConstant(\VoltTest\ScenarioBuilder::class, 'LOAD_KEYS'))->getValue(),
            (new \ReflectionClassConstant(VoltTest::class, 'SCENARIO_LOAD_KEYS'))->getValue()
        );
    }

    public function testAnEmptyStartAtReadsAsNotSet(): void
    {
        $json = $this->definition(',"virtual_users":1', '{"name":"S","start_at":"",' . self::STEPS . '}');

        $this->assertSame(json_encode(json_decode($json)), json_encode(json_decode(VoltTest::fromJson($json)->toJson())));
    }

    // --- null ---

    /**
     * @return array<string, array{string, string}>
     */
    public static function nulls(): array
    {
        return [
            'load' => ['{"name":"S","load":null,' . self::STEPS . '}', 'scenarios[0].load must not be null; leave the key out'],
            'start_at' => ['{"name":"S","start_at":null,' . self::STEPS . '}', 'scenarios[0].start_at must not be null; leave the key out'],
            'start_at beside a load' => ['{"name":"S","load":{"type":"constant","virtual_users":1,"duration":"1m"},"start_at":null,' . self::STEPS . '}', 'scenarios[0].start_at must not be null; leave the key out'],
            'start_at beside a null load' => ['{"name":"S","load":null,"start_at":"1m",' . self::STEPS . '}', 'scenarios[0].load must not be null; leave the key out'],
            'run_once' => ['{"name":"S","run_once":null,' . self::STEPS . '}', 'scenarios[0].run_once must not be null; leave the key out'],
            'teardown' => ['{"name":"S","teardown":null,' . self::STEPS . '}', 'scenarios[0].teardown must not be null; leave the key out'],
            'a stage' => ['{"name":"S","load":{"type":"stages","stages":[null]},' . self::STEPS . '}', 'scenarios[0].load.stages[0] must not be null; remove it from the list'],
            'a key inside a stage' => ['{"name":"S","load":{"type":"stages","stages":[{"duration":"1m","target":null}]},' . self::STEPS . '}', 'scenarios[0].load.stages[0].target must not be null; leave the key out'],
            'load.type' => ['{"name":"S","load":{"type":null},' . self::STEPS . '}', 'scenarios[0].load.type must not be null; leave the key out'],
            'a key inside load' => ['{"name":"S","load":{"type":"constant","virtual_users":1,"duration":null},' . self::STEPS . '}', 'scenarios[0].load.duration must not be null'],
            'deep in a step' => [
                '{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/","headers":{"X-Id":null}}}]}',
                'scenarios[0].steps[0].request.headers.X-Id must not be null; leave the key out',
            ],
            'a check value' => [
                '{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"},"checks":[{"type":"json","selector":"$.a","equals":null}]}]}',
                'scenarios[0].steps[0].checks[0].equals must not be null',
            ],
            'a list element' => ['{"name":"S","steps":[null]}', 'scenarios[0].steps[0] must not be null; remove it from the list'],
            'in a group' => [
                '{"name":"S","steps":[{"name":"G","repeat":{"until":"true","max":2},"steps":[{"name":"A","think_time":null}]}]}',
                'scenarios[0].steps[0].steps[0].think_time must not be null',
            ],
        ];
    }

    #[DataProvider('nulls')]
    public function testANullInScenariosIsRefusedNamingItsPath(string $scenario, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('fromJson(): ' . $message);

        VoltTest::fromJson($this->definition(',"virtual_users":1', $scenario));
    }

    public function testANullBodyJsonKeepsItsOwnMessage(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('fromJson(): scenarios[0].steps[0].request.body_json must be a JSON object or array, got null');

        VoltTest::fromJson($this->definition(',"virtual_users":1', '{"name":"S","steps":[{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"json","body_json":null}}]}'));
    }

    public function testANullInsideABodyJsonIsKept(): void
    {
        $definition = VoltTest::fromJson($this->definition(
            ',"virtual_users":1',
            '{"name":"S","steps":[{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"json","body_json":{"a":null,"b":[null]}}}]}'
        ))->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $body = self::at($definition, 'scenarios', 0, 'steps', 0, 'request', 'body_json');
        $this->assertInstanceOf(RawJson::class, $body);
        $this->assertSame('{"a":null,"b":[null]}', $body->json);
    }

    // --- repeated keys ---

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function repeatedKeys(): array
    {
        $load = '{"type":"constant","virtual_users":1,"duration":"1s"}';
        $request = '{"method":"GET","url":"https://e.example/"}';
        $check = '[{"type":"status","in":[200]}]';

        return [
            'load' => ['{"name":"S","load":' . $load . ',"load":' . $load . ',' . self::STEPS . '}', 'scenarios[1]', 'load'],
            'load.stages' => [
                '{"name":"S","load":{"type":"stages","stages":[{"duration":"1s","target":1}],"stages":[{"duration":"2s","target":2}]},' . self::STEPS . '}',
                'scenarios[1].load',
                'stages',
            ],
            'steps' => ['{"name":"S",' . self::STEPS . ',' . self::STEPS . '}', 'scenarios[1]', 'steps'],
            'request' => ['{"name":"S","steps":[{"name":"A","request":' . $request . ',"request":' . $request . '}]}', 'scenarios[1].steps[0]', 'request'],
            'checks' => ['{"name":"S","steps":[{"name":"A","request":' . $request . ',"checks":' . $check . ',"checks":' . $check . '}]}', 'scenarios[1].steps[0]', 'checks'],
            'a scalar' => ['{"name":"S","steps":[{"name":"A","name":"B","request":' . $request . '}]}', 'scenarios[1].steps[0]', 'name'],
            'an escaped spelling of the same key' => ['{"name":"S","lo\u0061d":' . $load . ',"load":' . $load . ',' . self::STEPS . '}', 'scenarios[1]', 'load'],
            'a header' => [
                '{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/","headers":{"X-Id":"zz-sentinel","X-Id":"zz-sentinel"}}}]}',
                'scenarios[1].steps[0].request.headers',
                'X-Id',
            ],
            'a form field name' => [
                '{"name":"S","steps":[{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"form","fields":{"q":"zz-sentinel","q":"zz-sentinel"}}}]}',
                'scenarios[1].steps[0].request.fields',
                'q',
            ],
            'in a group' => [
                '{"name":"S","steps":[{"name":"G","repeat":{"until":"true","max":2,"max":3},"steps":[{"name":"A","request":' . $request . '}]}]}',
                'scenarios[1].steps[0].repeat',
                'max',
            ],
            'the first in the text wins' => [
                '{"name":"S","steps":[{"name":"A","request":{"method":"GET","method":"GET","url":"https://e.example/"},"name":"B"}],"name":"T"}',
                'scenarios[1].steps[0].request',
                'method',
            ],
            'after a body_json with repeated keys of its own' => [
                '{"name":"S","steps":[{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"json","body_json":{"k":1,"k":2},"url":"https://e.example/"}}]}',
                'scenarios[1].steps[0].request',
                'url',
            ],
        ];
    }

    #[DataProvider('repeatedKeys')]
    public function testAKeyRepeatedInOneObjectUnderScenariosIsRefusedNamingThePathAndKey(string $scenario, string $path, string $key): void
    {
        try {
            VoltTest::fromJson($this->definition(',"virtual_users":1', '{"name":"First",' . self::STEPS . '},' . $scenario));
            $this->fail('a repeated key was read');
        } catch (ConfigException $e) {
            $this->assertSame("fromJson(): the key '{$key}' appears more than once in {$path}; keep one", $e->getMessage());
            $this->assertStringNotContainsString('sentinel', $e->getMessage());
        }
    }

    public function testARepeatedTopLevelScenariosIsRefused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): the top-level key 'scenarios' appears more than once; keep one scenarios list");

        VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":1,"scenarios":[' . self::POOL . '],"scenarios":[{"name":"Plain",' . self::STEPS . '}]}');
    }

    public function testARepeatedBodyJsonKeepsTheLastAndItsContentsAreNotScanned(): void
    {
        $definition = VoltTest::fromJson($this->definition(
            ',"virtual_users":1',
            '{"name":"S","steps":[{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"json",'
                . '"body_json":{"a":1,"a":2},"body\u005fjson":{"steps":1,"steps":2,"load":null}}}]}'
        ))->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $body = self::at($definition, 'scenarios', 0, 'steps', 0, 'request', 'body_json');
        $this->assertInstanceOf(RawJson::class, $body);
        $this->assertSame('{"steps":1,"steps":2,"load":null}', $body->json);
    }

    /**
     * Scenario keys pass through, so "Load" is another key and ownLoadOnly() reads only "load";
     * the engine refuses "Load" as an unknown key.
     */
    public function testACaseVariantLoadBesideLoadIsReadAndLeftForTheEngineToRefuseAsUnknown(): void
    {
        $load = '{"type":"constant","virtual_users":1,"duration":"1s"}';

        $definition = VoltTest::fromJson($this->definition('', '{"name":"S","Load":' . $load . ',"load":' . $load . ',' . self::STEPS . '}'))->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertArrayNotHasKey('virtual_users', $definition, 'the scenario counts as having its own load');
        $scenarios = $definition['scenarios'];
        $this->assertIsArray($scenarios);
        $this->assertInstanceOf(\stdClass::class, $scenarios[0]);
        $this->assertSame(['name', 'Load', 'load', 'steps'], array_keys(get_object_vars($scenarios[0])));
    }

    public function testRepeatedKeysOutsideScenariosAreNotScanned(): void
    {
        $definition = VoltTest::fromJson('{"schema_version":"2.0","name":"a","target":{"url":"https://a.example","url":"https://b.example"},'
            . '"virtual_users":1,"scenarios":[{"name":"S",' . self::STEPS . '}]}')->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame('https://b.example', self::at($definition, 'target', 'url'));
    }

    /**
     * The value at $path in a tree of arrays and stdClass objects, failing when a step on the way is neither.
     */
    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if ($value instanceof \stdClass) {
                $value = get_object_vars($value)[(string) $key] ?? null;
            } elseif (is_array($value)) {
                $value = $value[$key] ?? null;
            } else {
                self::fail('no value at ' . implode('.', $path));
            }
        }

        return $value;
    }

    private function assertRefusedWithAndWithoutVirtualUsers(string $scenario, string $message): void
    {
        $expected = str_starts_with($message, 'fromJson() ') ? $message : 'fromJson(): ' . $message;
        foreach (['', ',"virtual_users":1'] as $flat) {
            try {
                VoltTest::fromJson($this->definition($flat, $scenario));
                $this->fail("the definition was read (flat: '{$flat}')");
            } catch (ConfigException $e) {
                $this->assertSame($expected, $e->getMessage(), "flat: '{$flat}'");
                $this->assertStringNotContainsString('sentinel', $e->getMessage());
                $this->assertStringNotContainsString('424242', $e->getMessage());
            }
        }
    }

    /**
     * A definition text with the top-level members $flat (each starting with a comma) and the scenarios $scenarios.
     */
    private function definition(string $flat, string $scenarios): string
    {
        return '{"schema_version":"2.0","name":"T"' . $flat . ',"scenarios":[' . $scenarios . ']}';
    }
}
