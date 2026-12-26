<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Engine;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * runOnce(), teardown() and oncePerVu(): what they write, and the definitions the SDK refuses
 * before the engine would.
 */
class ScenarioLifecycleTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/files/contract-v0.10.0';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- what is written ---

    public function testRunOnceWritesRunOnceAfterTheOtherKeys(): void
    {
        $scenario = (new ScenarioBuilder('Seed'))->thresholds(['p95 < 1s'])->runOnce();
        $scenario->step('Create')->get('https://example.com/');

        $array = $scenario->toArray();

        $this->assertSame(['name', 'description', 'steps', 'thresholds', 'run_once'], array_keys($array));
        $this->assertTrue($array['run_once']);
    }

    public function testTeardownWritesTeardown(): void
    {
        $scenario = (new ScenarioBuilder('Cleanup'))->teardown();
        $scenario->step('Delete')->delete('https://example.com/items/1');

        $array = $scenario->toArray();

        $this->assertSame(['name', 'description', 'steps', 'teardown'], array_keys($array));
        $this->assertTrue($array['teardown']);
    }

    public function testNeitherKeyIsWrittenWhenUnset(): void
    {
        $scenario = new ScenarioBuilder('Buyer');
        $scenario->step('Home')->get('https://example.com/');

        $array = $scenario->toArray();

        $this->assertArrayNotHasKey('run_once', $array);
        $this->assertArrayNotHasKey('teardown', $array);
    }

    public function testOncePerVuWritesOncePerVuAfterTheOtherKeys(): void
    {
        $step = (new Step('Login'))->get('https://example.com/login')->thresholds(['p95 < 1s'])->oncePerVu();

        $array = $step->toArray();

        $this->assertSame(['name', 'request', 'thresholds', 'once_per_vu'], array_keys($array));
        $this->assertTrue($array['once_per_vu']);
        $this->assertArrayNotHasKey('once_per_vu', (new Step('Home'))->get('https://example.com/')->toArray());
    }

    public function testTheMethodsReturnTheirObject(): void
    {
        $scenario = new ScenarioBuilder('S');
        $step = new Step('A');

        $this->assertSame($scenario, $scenario->runOnce());
        $this->assertSame($scenario, $scenario->teardown());
        $this->assertSame($step, $step->oncePerVu());
    }

    public function testATestWithEveryMethodWritesSchemaVersion20(): void
    {
        $definition = $this->lifecycleTest()->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame(
            [
                ['name' => 'Seed', 'run_once' => true],
                ['name' => 'Buyer', 'weight' => 70],
                ['name' => 'Browser', 'weight' => 30],
                ['name' => 'Cleanup', 'teardown' => true],
            ],
            array_map(
                static fn (mixed $s): array => array_intersect_key((array) $s, ['name' => 0, 'weight' => 0, 'run_once' => 0, 'teardown' => 0]),
                (array) $definition['scenarios']
            )
        );
        $login = self::at($definition, 'scenarios', 1, 'steps', 0);
        $this->assertIsArray($login);
        $this->assertSame(['name', 'request', 'once_per_vu'], array_keys($login));
        $this->assertSame(['Login', true], [$login['name'], $login['once_per_vu']]);
        $this->assertNull(self::at($definition, 'scenarios', 1, 'steps', 1, 'once_per_vu'));
        $this->assertStringContainsString('"run_once": true', $this->lifecycleTest()->toJson());
    }

    // --- weights ---

    public function testRunOnceBesideWeightedScenariosBuilds(): void
    {
        $test = $this->test();
        $test->scenario('Seed')->runOnce()->step('Create')->post('https://example.com/seed')->json('{}');
        $test->scenario('Buyer', weight: 70)->step('Buy')->get('https://example.com/buy');
        $test->scenario('Browser', weight: 30)->step('Home')->get('https://example.com/');

        $definition = $test->toArray();

        $this->assertCount(3, (array) $definition['scenarios']);
    }

    public function testTeardownBesideWeightedScenariosBuilds(): void
    {
        $test = $this->test();
        $test->scenario('Buyer', weight: 70)->step('Buy')->get('https://example.com/buy');
        $test->scenario('Browser', weight: 30)->step('Home')->get('https://example.com/');
        $test->scenario('Cleanup')->teardown()->step('Delete')->delete('https://example.com/seed');

        $this->assertStringContainsString('"teardown": true', $test->toJson());
    }

    public function testTheWeightRuleStillCountsLoadScenarios(): void
    {
        $test = $this->test();
        $test->scenario('Seed')->runOnce()->step('Create')->get('https://example.com/seed');
        $test->scenario('Buyer', weight: 70)->step('Buy')->get('https://example.com/buy');
        $test->scenario('Browser')->step('Home')->get('https://example.com/');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("Give every scenario a weight, or none. These scenarios have no weight: 'Browser'");

        $test->toJson();
    }

    public function testAWeightOnARunOnceScenarioIsRefused(): void
    {
        $test = $this->test();
        $test->scenario('Seed', weight: 10)->runOnce()->step('Create')->get('https://example.com/seed');
        $test->scenario('Buyer', weight: 70)->step('Buy')->get('https://example.com/buy');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Seed': weight does not apply to a run_once scenario, which is never picked for the load");

        $test->toJson();
    }

    public function testAWeightOnATeardownScenarioIsRefused(): void
    {
        // A missing engine: if the definition were accepted, run() would fail on the engine instead.
        $test = $this->test()->engine(Engine::at(sys_get_temp_dir() . '/volt-test-no-engine-' . bin2hex(random_bytes(6))));
        $test->scenario('Buyer')->step('Buy')->get('https://example.com/buy');
        $test->scenario('Cleanup', weight: 1)->teardown()->step('Delete')->get('https://example.com/cleanup');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Cleanup': weight does not apply to a teardown scenario, which is never picked for the load");

        $test->run();
    }

    // --- refusals ---

    public function testRunOnceAndTeardownTogetherAreRefused(): void
    {
        $test = $this->test();
        $test->scenario('Both')->runOnce()->teardown()->step('A')->get('https://example.com/');
        $test->scenario('Buyer')->step('Buy')->get('https://example.com/buy');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Both': teardown cannot be combined with run_once");

        $test->toJson();
    }

    public function testOncePerVuInARunOnceScenarioIsRefused(): void
    {
        $test = $this->test();
        $seed = $test->scenario('Seed')->runOnce();
        $seed->step('Login')->get('https://example.com/login')->oncePerVu();
        $test->scenario('Buyer')->step('Buy')->get('https://example.com/buy');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Seed', step 'Login': once_per_vu does not apply to a run_once scenario, which runs once");

        $test->toJson();
    }

    public function testOncePerVuInATeardownScenarioIsRefused(): void
    {
        $test = $this->test();
        $test->scenario('Buyer')->step('Buy')->get('https://example.com/buy');
        $cleanup = $test->scenario('Cleanup')->teardown();
        $cleanup->step('Delete')->get('https://example.com/cleanup');
        $cleanup->step('Logout')->get('https://example.com/logout')->oncePerVu();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Cleanup', step 'Logout': once_per_vu does not apply to a teardown scenario, which runs once");

        $test->toArray();
    }

    public function testALoadScenarioWhoseEveryStepIsOncePerVuIsRefused(): void
    {
        $test = $this->test();
        $buyer = $test->scenario('Buyer');
        $buyer->step('Login')->get('https://example.com/login')->oncePerVu();
        $buyer->step('Profile')->get('https://example.com/me')->oncePerVu();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Buyer': steps must have at least one step without once_per_vu");

        $test->toJson();
    }

    public function testALoadScenarioWithOneRepeatedStepBuilds(): void
    {
        $test = $this->test();
        $buyer = $test->scenario('Buyer');
        $buyer->step('Login')->get('https://example.com/login')->oncePerVu();
        $buyer->step('Home')->get('https://example.com/');

        $definition = $test->toArray();

        $this->assertTrue(self::at($definition, 'scenarios', 0, 'steps', 0, 'once_per_vu'));
        $this->assertIsArray(self::at($definition, 'scenarios', 0, 'steps', 1));
        $this->assertNull(self::at($definition, 'scenarios', 0, 'steps', 1, 'once_per_vu'));
    }

    public function testOnlyRunOnceAndTeardownScenariosAreRefused(): void
    {
        $test = $this->test();
        $test->scenario('Seed')->runOnce()->step('Create')->get('https://example.com/seed');
        $test->scenario('Cleanup')->teardown()->step('Delete')->get('https://example.com/cleanup');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('scenarios must have at least one load scenario, one without run_once or teardown');

        $test->toJson();
    }

    public function testNoScenarioAtAllIsNotRefusedHere(): void
    {
        $this->assertArrayHasKey('scenarios', $this->test()->toArray());
    }

    // --- scenarios read by fromJson() ---

    public function testAnImportedLoadScenarioCountsAsTheLoadScenario(): void
    {
        $test = VoltTest::fromJson($this->fixture('minimal'));
        $test->scenario('Seed')->runOnce()->step('Create')->get('https://example.com/seed');

        $definition = $test->toArray();

        $this->assertSame('Home', self::at($definition, 'scenarios', 0, 'name'));
        $this->assertTrue(self::at($definition, 'scenarios', 1, 'run_once'));
    }

    public function testAnImportedScenarioWithRunOnceFalseIsALoadScenario(): void
    {
        $test = VoltTest::fromJson($this->definition([
            ['name' => 'Browse', 'run_once' => false, 'teardown' => false, 'steps' => [self::importedStep()]],
        ]));
        $test->scenario('Seed')->runOnce()->step('Create')->get('https://example.com/seed');

        $this->assertCount(2, (array) $test->toArray()['scenarios']);
    }

    public function testAnImportedRunOnceScenarioIsNotALoadScenario(): void
    {
        $test = VoltTest::fromJson($this->definition([
            ['name' => 'Setup', 'run_once' => true, 'steps' => [self::importedStep()]],
        ]));
        $test->scenario('Seed')->runOnce()->step('Create')->get('https://example.com/seed');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('scenarios must have at least one load scenario, one without run_once or teardown');

        $test->toJson();
    }

    public function testAnImportedTeardownScenarioIsNotALoadScenario(): void
    {
        $test = VoltTest::fromJson($this->definition([
            ['name' => 'Cleanup', 'teardown' => true, 'steps' => [self::importedStep()]],
        ]));
        $test->scenario('Seed')->runOnce()->step('Create')->get('https://example.com/seed');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('scenarios must have at least one load scenario');

        $test->toJson();
    }

    public function testABuiltLoadScenarioBesideImportedRunOnceBuilds(): void
    {
        $test = VoltTest::fromJson($this->definition([
            ['name' => 'Setup', 'run_once' => true, 'steps' => [self::importedStep()]],
        ]));
        $test->scenario('Buyer')->step('Buy')->get('https://example.com/buy');

        $this->assertCount(2, (array) $test->toArray()['scenarios']);
    }

    private function lifecycleTest(): VoltTest
    {
        $test = $this->test();
        $test->scenario('Seed')->runOnce()->step('Create')->post('https://example.com/seed')->json('{}')->extractJson('id', 'id');
        $buyer = $test->scenario('Buyer', weight: 70);
        $buyer->step('Login')->post('https://example.com/login')->json('{}')->oncePerVu();
        $buyer->step('Buy')->get('https://example.com/buy?id=${id}');
        $test->scenario('Browser', weight: 30)->step('Home')->get('https://example.com/');
        $test->scenario('Cleanup')->teardown()->step('Delete')->delete('https://example.com/items/${id}');

        return $test;
    }

    private function test(): VoltTest
    {
        return VoltTest::create('Lifecycle')->load(Load::constant(virtualUsers: 2, duration: '10s'));
    }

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

    /**
     * @return array<string, mixed>
     */
    private static function importedStep(): array
    {
        return ['name' => 'Home', 'request' => ['method' => 'GET', 'url' => 'https://example.com/']];
    }

    /**
     * @param list<array<string, mixed>> $scenarios
     */
    private function definition(array $scenarios): string
    {
        return json_encode(
            ['schema_version' => '2.0', 'name' => 'T', 'virtual_users' => 1, 'duration' => '30s', 'scenarios' => $scenarios],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        );
    }

    private function fixture(string $name): string
    {
        $json = file_get_contents(self::FIXTURES . '/' . $name . '.json');
        $this->assertIsString($json);

        return $json;
    }
}
