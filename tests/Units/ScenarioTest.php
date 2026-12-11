<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Data\Csv;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Scenario;
use VoltTest\Step;
use VoltTest\Steps;
use VoltTest\VoltTest;

class ScenarioTest extends TestCase
{
    private Scenario $scenario;

    protected function setUp(): void
    {
        $this->scenario = new Scenario('Buyer', 'Test Description');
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
        $this->assertSame(['name' => 'Buyer', 'description' => '', 'steps' => []], (new Scenario('Buyer'))->toArray());
    }

    public function testGetName(): void
    {
        $this->assertSame('Buyer', $this->scenario->getName());
    }

    public function testWeightComesFromTheConstructor(): void
    {
        $scenario = new Scenario('Buyer', '', 70);

        $this->assertSame(70, $scenario->getWeight());
        $this->assertSame(['name' => 'Buyer', 'description' => '', 'weight' => 70, 'steps' => []], $scenario->toArray());
    }

    public function testEveryKeyInContractOrder(): void
    {
        $scenario = (new Scenario('Buyer', 'Buys', 70))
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

    public function testScenarioIsFinal(): void
    {
        $this->assertTrue((new \ReflectionClass(Scenario::class))->isFinal());
    }

    public function testRemovedMethodsAreGone(): void
    {
        foreach (['setWeight', 'setThinkTime', 'autoHandleCookies', 'setDataSourceConfiguration'] as $method) {
            $this->assertFalse(method_exists(Scenario::class, $method), "Scenario::{$method}() still exists");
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
                $s->step('Login')->post('https://example.com/login', '{"u":"${email}"}')->header('Content-Type', 'application/json');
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
            (new Scenario('Buyer'))->thinkTime($value);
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
        $this->assertInstanceOf(Step::class, $this->scenario->step('login'));
        $this->assertCount(1, $this->steps($this->scenario->toArray()));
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
