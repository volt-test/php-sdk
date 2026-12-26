<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Data\Csv;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\Steps;
use VoltTest\VoltTest;

class ScenarioTest extends TestCase
{
    private ScenarioBuilder $scenario;

    protected function setUp(): void
    {
        $this->scenario = new ScenarioBuilder('Buyer', 'Test Description');
    }

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- shape ---

    public function testNothingSetWritesNameDescriptionAndSteps(): void
    {
        $this->assertSame(
            ['name' => 'Buyer', 'description' => 'Test Description', 'steps' => []],
            $this->scenario->toArray()
        );
        $this->assertNull($this->scenario->getWeight());
    }

    public function testDescriptionIsAlwaysWritten(): void
    {
        $this->assertSame(['name' => 'Buyer', 'description' => '', 'steps' => []], (new ScenarioBuilder('Buyer'))->toArray());
    }

    public function testGetName(): void
    {
        $this->assertSame('Buyer', $this->scenario->getName());
    }

    public function testWeightComesFromTheConstructor(): void
    {
        $scenario = new ScenarioBuilder('Buyer', '', 70);

        $this->assertSame(70, $scenario->getWeight());
        $this->assertSame(['name' => 'Buyer', 'description' => '', 'weight' => 70, 'steps' => []], $scenario->toArray());
    }

    public function testEveryKeyInContractOrder(): void
    {
        $scenario = (new ScenarioBuilder('Buyer', 'Buys', 70))
            ->thresholds(['p95 < 800ms'])
            ->data(Csv::file('users.csv', mode: Csv::UNIQUE, header: false))
            ->cookies(true)
            ->thinkTime('1s-3s');
        $scenario->step('Home')->get('https://example.com/');

        $array = $scenario->toArray();

        $this->assertSame(
            ['name', 'description', 'weight', 'think_time', 'auto_handle_cookies', 'steps', 'data_config', 'thresholds'],
            array_keys($array)
        );
        $this->assertSame('1s-3s', $array['think_time']);
        $this->assertTrue($array['auto_handle_cookies']);
        $this->assertSame(
            ['data_source' => 'users.csv', 'data_format' => 'csv', 'has_header' => false, 'mode' => 'unique'],
            $array['data_config']
        );
        $this->assertSame(['p95 < 800ms'], $array['thresholds']);
    }

    public function testEveryNewMethodReturnsTheScenario(): void
    {
        $this->assertSame($this->scenario, $this->scenario->thinkTime('1s'));
        $this->assertSame($this->scenario, $this->scenario->cookies(false));
        $this->assertSame($this->scenario, $this->scenario->data(Csv::file('users.csv')));
        $this->assertSame($this->scenario, $this->scenario->thresholds(['p95 < 1s']));
        $this->assertSame($this->scenario, $this->scenario->steps(static function (Steps $s): void {
        }));
    }

    public function testScenarioReturnsAScenarioBuilder(): void
    {
        $this->assertSame('VoltTest\\ScenarioBuilder', VoltTest::create('Shop')->scenario('Buyer')::class);
    }

    public function testScenarioIsFinal(): void
    {
        $this->assertTrue((new \ReflectionClass(ScenarioBuilder::class))->isFinal());
    }

    public function testRemovedMethodsAreGone(): void
    {
        foreach (['setWeight', 'setThinkTime', 'autoHandleCookies', 'setDataSourceConfiguration'] as $method) {
            $this->assertFalse(method_exists(ScenarioBuilder::class, $method), "ScenarioBuilder::{$method}() still exists");
        }
        $this->assertFalse(class_exists('VoltTest\\DataSourceConfiguration'), 'VoltTest\\DataSourceConfiguration still exists');
    }

    public function testTargetApiExampleBuilds(): void
    {
        $test = VoltTest::create('Shop');
        $test->scenario('Buyer', weight: 70)
            ->thinkTime('1s-3s')
            ->data(Csv::file('users.csv', mode: Csv::UNIQUE, header: true))
            ->cookies(true)
            ->thresholds(['p95 < 800ms', 'iteration_duration < 10s'])
            ->steps(function (Steps $s): void {
                $s->step('Login')->post('https://example.com/login')->json(['u' => '${email}']);
            });

        $definition = json_decode($test->toJson(), true);
        $this->assertIsArray($definition);
        $this->assertIsArray($definition['scenarios']);
        $this->assertIsArray($definition['scenarios'][0]);
        $scenario = $definition['scenarios'][0];
        $this->assertSame(70, $scenario['weight']);
        $this->assertSame('1s-3s', $scenario['think_time']);
        $this->assertTrue($scenario['auto_handle_cookies']);
        $this->assertSame(['p95 < 800ms', 'iteration_duration < 10s'], $scenario['thresholds']);
        $this->assertSame(['Login'], array_column($this->steps($scenario), 'name'));
    }

    // --- thinkTime() ---

    /**
     * @return array<string, array{Duration|string, string}>
     */
    public static function acceptedThinkTimes(): array
    {
        return [
            'bare zero' => ['0', '0'],
            'zero seconds' => ['0s', '0s'],
            'range from zero' => ['0-1m30s', '0-1m30s'],
            'equal bounds' => ['1s-1s', '1s-1s'],
            'equal bounds, different units' => ['1.5s-1500ms', '1.5s-1500ms'],
            'equal bounds, fraction' => ['0.1s-100ms', '0.1s-100ms'],
            'milliseconds' => ['300ms', '300ms'],
            'range' => ['1s-3s', '1s-3s'],
            'duration' => [Duration::seconds(2), '2s'],
            'go maximum' => ['2562047h47m16s854775807ns', '2562047h47m16s854775807ns'],
        ];
    }

    #[DataProvider('acceptedThinkTimes')]
    public function testThinkTimeAcceptsDurationsAndRanges(Duration|string $value, string $written): void
    {
        $this->assertSame($written, $this->scenario->thinkTime($value)->toArray()['think_time']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedThinkTimes(): array
    {
        return [
            'reversed range' => ['3s-1s'],
            'empty' => [''],
            'missing upper bound' => ['1s-'],
            'three parts' => ['1s-3s-5s'],
            'inner space' => ['1 s'],
            'spaces around hyphen' => ['1s - 3s'],
            'plus sign' => ['+1s'],
            'negative' => ['-1s'],
            'negative upper bound' => ['1s--3s'],
            'over go maximum' => ['2562047h47m16s854775808ns'],
            'range bound over go maximum' => ['0s-2562047h47m16s854775808ns'],
            'unknown unit' => ['1x'],
        ];
    }

    #[DataProvider('refusedThinkTimes')]
    public function testThinkTimeRefusalIsAConfigExceptionNamingThinkTime(string $value): void
    {
        try {
            (new ScenarioBuilder('Buyer'))->thinkTime($value);
            $this->fail("thinkTime('{$value}') was accepted");
        } catch (ConfigException $e) {
            $this->assertStringStartsWith("scenario 'Buyer': think_time ", $e->getMessage());
            $this->assertStringEndsWith("got '{$value}'", $e->getMessage());
            $this->assertInstanceOf(VoltTestException::class, $e->getPrevious());
        }
    }

    public function testReversedRangeMessage(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Buyer': think_time must give the shorter duration first, such as '1s-3s', got '3s-1s'");

        $this->scenario->thinkTime('3s-1s');
    }

    public function testRefusedThinkTimeKeepsTheEarlierValue(): void
    {
        $this->scenario->thinkTime('2s');

        try {
            $this->scenario->thinkTime('3s-1s');
        } catch (ConfigException) {
        }

        $this->assertSame('2s', $this->scenario->toArray()['think_time']);
    }

    public function testLaterThinkTimeReplacesEarlier(): void
    {
        $this->assertSame('300ms', $this->scenario->thinkTime('1s-3s')->thinkTime('300ms')->toArray()['think_time']);
    }

    // --- thinkTime() with a maximum ---

    /**
     * @return array<string, array{Duration|string, Duration|string, string}>
     */
    public static function acceptedThinkTimePairs(): array
    {
        return [
            'two durations' => [Duration::seconds(1), Duration::seconds(5), '1s-5s'],
            'string then duration' => ['500ms', Duration::of(seconds: 1, milliseconds: 500), '500ms-1s500ms'],
            'duration then string' => [Duration::seconds(1), '1.5s', '1s-1.5s'],
            'two strings' => ['1s', '3s', '1s-3s'],
            'equal bounds' => [Duration::seconds(1), Duration::seconds(1), '1s-1s'],
            'equal bounds, different units' => ['1.5s', Duration::milliseconds(1500), '1.5s-1s500ms'],
            'zero minimum' => [Duration::seconds(0), Duration::seconds(1), '0s-1s'],
            'bare zero minimum' => ['0', '1s', '0-1s'],
            'both zero' => [Duration::of(), '0s', '0s-0s'],
            'milliseconds as maximum' => [Duration::seconds(1), Duration::milliseconds(1500), '1s-1s500ms'],
            'milliseconds as minimum' => [Duration::milliseconds(1500), '2s', '1s500ms-2s'],
            'go maximum' => ['0s', '2562047h47m16s854775807ns', '0s-2562047h47m16s854775807ns'],
        ];
    }

    #[DataProvider('acceptedThinkTimePairs')]
    public function testThinkTimeWithAMaximumWritesARange(Duration|string $min, Duration|string $max, string $written): void
    {
        $this->assertSame($written, $this->scenario->thinkTime($min, $max)->toArray()['think_time']);
    }

    /**
     * The minimum, the maximum and the argument the message quotes.
     *
     * @return array<string, array{Duration|string, Duration|string, string}>
     */
    public static function thinkTimePairsWithABadArgument(): array
    {
        return [
            'range as minimum' => ['1s-2s', '3s', '1s-2s'],
            'range as maximum' => ['1s', '2s-3s', '2s-3s'],
            'range as maximum after a duration' => [Duration::seconds(1), '2s-3s', '2s-3s'],
            'range as both' => ['1s-2s', '3s-4s', '1s-2s'],
            'empty minimum' => ['', '1s', ''],
            'empty maximum' => ['1s', '', ''],
            'empty maximum after a duration' => [Duration::seconds(1), '', ''],
            'negative minimum' => ['-1s', '2s', '-1s'],
            'negative maximum' => ['1s', '-2s', '-2s'],
            'plus sign minimum' => ['+1s', '2s', '+1s'],
            'plus sign maximum' => ['1s', '+2s', '+2s'],
            'spaced minimum' => ['1 s', '2s', '1 s'],
            'spaced maximum' => ['1s', ' 2s', ' 2s'],
            'trailing hyphen minimum' => ['1s-', '2s', '1s-'],
            'unknown unit maximum' => ['1s', '2x', '2x'],
        ];
    }

    #[DataProvider('thinkTimePairsWithABadArgument')]
    public function testThinkTimeWithAMaximumTakesOneDurationPerArgument(
        Duration|string $min,
        Duration|string $max,
        string $quoted
    ): void {
        try {
            (new ScenarioBuilder('Buyer'))->thinkTime($min, $max);
            $this->fail("thinkTime('{$min}', '{$max}') was accepted");
        } catch (ConfigException $e) {
            $this->assertSame(
                "scenario 'Buyer': think_time must be one duration per argument when a maximum is given, "
                    . "such as '1s' and '3s', got '{$quoted}'",
                $e->getMessage()
            );
            $this->assertInstanceOf(VoltTestException::class, $e->getPrevious());
        }
    }

    /**
     * @return array<string, array{Duration|string, Duration|string, string}>
     */
    public static function reversedThinkTimePairs(): array
    {
        return [
            'two durations' => [Duration::seconds(5), Duration::seconds(1), '5s-1s'],
            'two strings' => ['3s', '1s', '3s-1s'],
            'different units' => ['1501ms', Duration::milliseconds(1500), '1501ms-1s500ms'],
            'one ns apart' => ['1h0m0.000000001s', Duration::hours(1), '1h0m0.000000001s-1h'],
        ];
    }

    #[DataProvider('reversedThinkTimePairs')]
    public function testThinkTimeWithAShorterMaximumIsRefused(Duration|string $min, Duration|string $max, string $joined): void
    {
        try {
            (new ScenarioBuilder('Buyer'))->thinkTime($min, $max);
            $this->fail("thinkTime('{$min}', '{$max}') was accepted");
        } catch (ConfigException $e) {
            $this->assertSame(
                "scenario 'Buyer': think_time must give the shorter duration first, such as '1s-3s', got '{$joined}'",
                $e->getMessage()
            );
            $this->assertInstanceOf(VoltTestException::class, $e->getPrevious());
        }
    }

    public function testThinkTimeMaximumOverGoMaximumIsRefused(): void
    {
        try {
            $this->scenario->thinkTime('0s', '2562047h47m16s854775808ns');
            $this->fail('A maximum one nanosecond over the Go maximum was accepted');
        } catch (ConfigException $e) {
            $this->assertSame(
                "scenario 'Buyer': think_time is longer than the engine accepts (at most 2562047h47m16.854775807s), "
                    . "got '0s-2562047h47m16s854775808ns'",
                $e->getMessage()
            );
            $this->assertInstanceOf(VoltTestException::class, $e->getPrevious());
        }
        $this->assertArrayNotHasKey('think_time', $this->scenario->toArray());
    }

    public function testRefusedThinkTimeWithAMaximumKeepsTheEarlierValue(): void
    {
        $this->scenario->thinkTime('2s');

        foreach ([[Duration::seconds(5), Duration::seconds(1)], ['1s-2s', '3s'], ['1s', '']] as [$min, $max]) {
            try {
                $this->scenario->thinkTime($min, $max);
                $this->fail("thinkTime('{$min}', '{$max}') was accepted");
            } catch (ConfigException) {
            }
        }

        $this->assertSame('2s', $this->scenario->toArray()['think_time']);
    }

    public function testLaterThinkTimeReplacesEarlierWithAMaximum(): void
    {
        $this->scenario->thinkTime(Duration::seconds(1), Duration::seconds(5));
        $this->assertSame('300ms', $this->scenario->thinkTime('300ms')->toArray()['think_time']);
        $this->assertSame('1s-5s', $this->scenario->thinkTime('1s', Duration::seconds(5))->toArray()['think_time']);
    }

    public function testThinkTimeWithANullMaximumIsTheOneArgumentForm(): void
    {
        $this->assertSame('2s', $this->scenario->thinkTime('2s', null)->toArray()['think_time']);
        $this->assertSame('1s-3s', $this->scenario->thinkTime('1s-3s', null)->toArray()['think_time']);
        $this->assertSame('2s', $this->scenario->thinkTime(Duration::seconds(2), null)->toArray()['think_time']);
    }

    public function testThinkTimeMaximumIsTheNamedArgumentMax(): void
    {
        $this->assertSame('1s-5s', $this->scenario->thinkTime('1s', max: '5s')->toArray()['think_time']);
        $this->assertSame(
            '1s-5s',
            (new ScenarioBuilder('Buyer'))->thinkTime(max: Duration::seconds(5), thinkTime: Duration::seconds(1))->toArray()['think_time']
        );
    }

    public function testThinkTimeWithAMaximumReturnsTheScenario(): void
    {
        $this->assertSame($this->scenario, $this->scenario->thinkTime(Duration::seconds(1), Duration::seconds(5)));
    }

    // --- cookies() ---

    public function testNoCookiesCallWritesNoKey(): void
    {
        $this->assertArrayNotHasKey('auto_handle_cookies', $this->scenario->toArray());
    }

    public function testCookiesFalseIsWritten(): void
    {
        $this->assertFalse($this->scenario->cookies(false)->toArray()['auto_handle_cookies']);
    }

    public function testCookiesTrueIsWritten(): void
    {
        $this->assertTrue($this->scenario->cookies(true)->toArray()['auto_handle_cookies']);
    }

    public function testLaterCookiesReplacesEarlier(): void
    {
        $this->assertFalse($this->scenario->cookies(true)->cookies(false)->toArray()['auto_handle_cookies']);
        $this->assertTrue($this->scenario->cookies(true)->toArray()['auto_handle_cookies']);
    }

    // --- data() ---

    public function testDataWritesThePathAsGiven(): void
    {
        $this->assertSame(
            ['data_source' => 'does/not/exist.csv', 'data_format' => 'csv', 'has_header' => true, 'mode' => 'sequential'],
            $this->scenario->data(Csv::file('does/not/exist.csv'))->toArray()['data_config']
        );
    }

    public function testLaterDataReplacesEarlier(): void
    {
        $array = $this->scenario
            ->data(Csv::file('a.csv'))
            ->data(Csv::file('b.csv', mode: Csv::RANDOM))
            ->toArray();

        $this->assertSame(
            ['data_source' => 'b.csv', 'data_format' => 'csv', 'has_header' => true, 'mode' => 'random'],
            $array['data_config']
        );
    }

    // --- thresholds() ---

    public function testThresholdsAreWritten(): void
    {
        $this->assertSame(
            ['p95 < 800ms', 'iteration_duration < 10s'],
            $this->scenario->thresholds(['p95 < 800ms', 'iteration_duration < 10s'])->toArray()['thresholds']
        );
    }

    public function testEmptyThresholdsClear(): void
    {
        $this->assertArrayNotHasKey('thresholds', $this->scenario->thresholds(['p95 < 1s'])->thresholds([])->toArray());
    }

    public function testLaterThresholdsReplaceEarlier(): void
    {
        $this->assertSame(['p99 < 2s'], $this->scenario->thresholds(['p95 < 1s'])->thresholds(['p99 < 2s'])->toArray()['thresholds']);
    }

    /**
     * @return array<string, array{array<array-key, mixed>}>
     */
    public static function badThresholds(): array
    {
        return [
            'empty string' => [['']],
            'blank' => [['p95 < 1s', ' ']],
            'int' => [[5]],
            'array' => [[['p95 < 1s']]],
            'not a list' => [[1 => 'p95 < 1s']],
        ];
    }

    /**
     * @param array<array-key, mixed> $thresholds
     */
    #[DataProvider('badThresholds')]
    public function testThresholdRefusalMatchesTheTestLevelMessage(array $thresholds): void
    {
        $testLevel = $this->configMessage(static fn () => VoltTest::create('T')->thresholds($thresholds));
        $scenarioLevel = $this->configMessage(fn () => $this->scenario->thresholds($thresholds));

        $this->assertSame("scenario 'Buyer': " . $testLevel, $scenarioLevel);
    }

    // --- steps() ---

    public function testStepsClosureGetsAStepsInstance(): void
    {
        $received = null;
        $this->scenario->steps(function ($s) use (&$received): void {
            $received = $s;
        });

        $this->assertInstanceOf(Steps::class, $received);
    }

    public function testStepsAddsInOrderAndReturnsSteps(): void
    {
        $this->scenario->steps(function (Steps $s): void {
            $this->assertInstanceOf(Step::class, $s->step('Login')->post('https://example.com/login'));
            $s->step('Profile')->get('https://example.com/profile');
        });

        $this->assertSame(['Login', 'Profile'], array_column($this->steps($this->scenario->toArray()), 'name'));
    }

    public function testSecondStepsCallAppendsAndMixesWithStep(): void
    {
        $this->scenario->step('A')->get('https://example.com/a');
        $this->scenario->steps(static function (Steps $s): void {
            $s->step('B')->get('https://example.com/b');
        });
        $this->scenario->step('C')->get('https://example.com/c');
        $this->scenario->steps(static function (Steps $s): void {
            $s->step('D')->get('https://example.com/d');
        });

        $this->assertSame(['A', 'B', 'C', 'D'], array_column($this->steps($this->scenario->toArray()), 'name'));
    }

    public function testStepsIgnoresTheClosureReturnValue(): void
    {
        $this->scenario->steps(static fn (Steps $s): Step => $s->step('A')->get('https://example.com/a'));

        $this->assertSame(['A'], array_column($this->steps($this->scenario->toArray()), 'name'));
    }

    public function testExceptionInsideStepsPropagatesUnchanged(): void
    {
        $thrown = new \RuntimeException('boom');

        try {
            $this->scenario->steps(static function () use ($thrown): void {
                throw $thrown;
            });
            $this->fail('No exception');
        } catch (\RuntimeException $e) {
            $this->assertSame($thrown, $e);
        }
    }

    public function testStepReturnsAStep(): void
    {
        $this->assertInstanceOf(Step::class, $this->scenario->step('login')->get('https://example.com/'));
        $this->assertCount(1, $this->steps($this->scenario->toArray()));
    }

    // --- step names ---

    public function testStepRefusesDuplicateNameInOneScenario(): void
    {
        $this->scenario->step('Home')->get('https://example.com/');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Buyer': step name 'Home' is already used; step names must be unique within a scenario");

        $this->scenario->step('Home');
    }

    public function testSameStepNameInTwoScenariosIsFine(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $test->scenario('Buy')->step('Home')->get('https://example.com/');

        $scenarios = $test->toArray()['scenarios'];
        $this->assertIsArray($scenarios);
        $this->assertCount(2, $scenarios);
    }

    // --- helpers ---

    /**
     * @param array<array-key, mixed> $scenario
     *
     * @return list<array<array-key, mixed>>
     */
    private function steps(array $scenario): array
    {
        $this->assertIsArray($scenario['steps']);
        $steps = [];
        foreach ($scenario['steps'] as $step) {
            $this->assertIsArray($step);
            $steps[] = $step;
        }

        return $steps;
    }

    /**
     * @param \Closure(): mixed $call
     */
    private function configMessage(\Closure $call): string
    {
        try {
            $call();
        } catch (ConfigException $e) {
            return $e->getMessage();
        }
        $this->fail('Expected a ConfigException');
    }
}
