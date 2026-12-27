<?php

namespace Tests\Units\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Scenarios\BaseScenario;
use Tests\Scenarios\BuyerScenario;
use Tests\Scenarios\Child\ChildShopperScenario;
use Tests\Scenarios\RegionScenario;
use Tests\Scenarios\ShopperScenario;
use Tests\Scenarios\VisitorScenario;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Result\Result;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\UserClass;
use VoltTest\VoltTest;

/**
 * Result::scenario() with the class of a scenario instead of its name, after a run on the fake engine.
 */
class ResultByClassTest extends TestCase
{
    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- found ---

    /**
     * @return array<string, array{\Closure(string): string}>
     */
    public static function spellings(): array
    {
        return [
            'as declared' => [static fn (string $class): string => $class],
            'leading backslash' => [static fn (string $class): string => '\\' . $class],
            'lower case' => [strtolower(...)],
            'both' => [static fn (string $class): string => '\\' . strtoupper($class)],
        ];
    }

    /**
     * @param \Closure(string): string $spell
     */
    #[DataProvider('spellings')]
    public function testScenarioIsFoundByItsClass(\Closure $spell): void
    {
        $result = self::test([VisitorScenario::class, BuyerScenario::class], ['Visitor', 'Buyer'])->run();

        $this->assertSame('Buyer', $result->scenario($spell(BuyerScenario::class))->name);
        $this->assertSame('Buyer', $result->scenario('Buyer')->name);
    }

    /**
     * As in another PHP process that unserialized the result.
     *
     * @param \Closure(string): string $spell
     */
    #[DataProvider('spellings')]
    public function testAClassThatIsNotLoadedIsFound(\Closure $spell): void
    {
        foreach (['App\GoneScenario', "App\Gone@anonymous\0/app/Load.php:9\$0"] as $class) {
            $result = Result::fromEngineOutput(self::document(['Visitor', 'Buyer']), [UserClass::key($class) => ['Buyer']]);

            $this->assertSame('Buyer', $result?->scenario($spell($class))->name);
        }
    }

    public function testARenamedScenarioIsFoundByItsClass(): void
    {
        $result = self::test([BuyerScenario::class, new RegionScenario('de')], ['Buyer', 'Region de'])->run();

        $this->assertSame('Region de', $result->scenario(RegionScenario::class)->name);
        $this->assertSame('Region de', $result->scenario('Region de')->name);
    }

    public function testAScenarioNamedLikeAClassWins(): void
    {
        $names = ['Buyer', 'Region de', 'Region fr', BuyerScenario::class, RegionScenario::class];
        $test = self::test([BuyerScenario::class, new RegionScenario('de'), new RegionScenario('fr')], $names);
        $test->scenario(BuyerScenario::class)->step('Home')->get('/');
        $test->scenario(RegionScenario::class)->step('Home')->get('/');

        $result = $test->run();

        $this->assertSame(BuyerScenario::class, $result->scenario(BuyerScenario::class)->name);
        $this->assertSame(RegionScenario::class, $result->scenario(RegionScenario::class)->name);
    }

    public function testAnonymousClassesAreToldApart(): void
    {
        $first = self::anonymous('First');
        $second = new class () extends BaseScenario {
            protected function settings(ScenarioConfig $c): void
            {
                $c->name('Second');
            }
        };
        $other = new class () extends BaseScenario {
            protected function settings(ScenarioConfig $c): void
            {
            }
        };
        $result = self::test([$first, $second], ['First', 'Second'])->run();

        $this->assertSame('First', $result->scenario($first::class)->name);
        $this->assertSame('Second', $result->scenario($second::class)->name);
        $this->assertSame('Second', $result->scenario(strtolower($second::class))->name);
        $this->assertSame(
            "The result has no scenario named 'Tests\Scenarios\BaseScenario@anonymous'. Its scenarios are: 'First', 'Second'.",
            self::refusal($result, $other::class)
        );

        $result = self::test([$first, self::anonymous('Again')], ['First', 'Again'])->run();
        $this->assertSame(
            "Tests\Scenarios\BaseScenario@anonymous was used for 2 scenarios; pass the name of one: 'First', 'Again'.",
            self::refusal($result, $first::class)
        );
    }

    public function testAnAliasIsFoundAndNoLookupLoadsAClass(): void
    {
        class_alias(BuyerScenario::class, 'App\RenamedScenario');
        $result = self::test([BuyerScenario::class], ['Buyer'])->run();
        // Once before the loader is there, so the SDK's own classes are loaded.
        self::refusal($result, 'Seller');
        $loaded = $found = $refused = [];
        $loader = static function (string $class) use (&$loaded): void {
            $loaded[] = $class;
        };
        spl_autoload_register($loader, prepend: true);

        try {
            foreach (['App\RenamedScenario', '\app\renamedscenario'] as $alias) {
                $found[] = $result->scenario($alias)->name;
            }
            foreach (['App\Nope', '\App\Nope', 'Buyer_DE'] as $unknown) {
                $refused[$unknown] = self::refusal($result, $unknown);
            }
        } finally {
            spl_autoload_unregister($loader);
        }
        $this->assertSame([], $loaded);
        $this->assertSame(['Buyer', 'Buyer'], $found);
        foreach ($refused as $unknown => $message) {
            $this->assertSame("The result has no scenario named '{$unknown}'. Its scenarios are: 'Buyer'.", $message);
        }
    }

    // --- refused ---

    /**
     * @return array<string, array{list<string>}>
     */
    public static function namesInTheResult(): array
    {
        return [
            'both' => [['Region de', 'Region fr', 'Buyer']],
            'one missing' => [['Region fr', 'Buyer']],
            'both missing' => [['Buyer']],
        ];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('namesInTheResult')]
    public function testAClassUsedTwiceNamesItsScenarios(array $names): void
    {
        $result = self::test([new RegionScenario('de'), BuyerScenario::class, new RegionScenario('fr')], $names)->run();

        foreach ([RegionScenario::class, '\tests\scenarios\regionscenario'] as $class) {
            $this->assertSame(
                "Tests\Scenarios\RegionScenario was used for 2 scenarios; pass the name of one: 'Region de', 'Region fr'.",
                self::refusal($result, $class)
            );
        }
        $this->assertSame('Buyer', $result->scenario(BuyerScenario::class)->name);
    }

    /**
     * The scenario of the test, the class to look up and a scenario of the result, which is the one a
     * wrong match would give.
     *
     * @return array<string, array{class-string<Scenario>|Scenario, string, string}>
     */
    public static function classesWithoutAScenario(): array
    {
        return [
            'unknown class' => [BuyerScenario::class, 'App\Nope', 'Buyer'],
            'class of no scenario' => [BuyerScenario::class, VisitorScenario::class, 'Buyer'],
            'parent class' => [ChildShopperScenario::class, ShopperScenario::class, 'ChildShopper'],
            'abstract class' => [BuyerScenario::class, Scenario::class, 'Buyer'],
            'abstract class of an anonymous one' => [self::anonymous('Out'), BaseScenario::class, 'Out'],
            'its scenario is missing from the result' => [BuyerScenario::class, BuyerScenario::class, 'Visitor'],
        ];
    }

    /**
     * @param class-string<Scenario>|Scenario $scenario
     */
    #[DataProvider('classesWithoutAScenario')]
    public function testAClassWithoutAScenarioGivesTheUsualError(string|Scenario $scenario, string $class, string $name): void
    {
        $this->assertSame(
            "The result has no scenario named '{$class}'. Its scenarios are: '{$name}'.",
            self::refusal(self::test([$scenario], [$name])->run(), $class)
        );
    }

    public function testATestReadFromJsonHasNoClasses(): void
    {
        $test = self::on(VoltTest::fromJson(self::test([BuyerScenario::class], [])->toJson()), ['Buyer']);

        $this->assertSame(
            "The result has no scenario named 'Tests\Scenarios\BuyerScenario'. Its scenarios are: 'Buyer'.",
            self::refusal($test->run(), BuyerScenario::class)
        );
    }

    // --- which result has the classes ---

    /**
     * @return array<string, array{string, int, class-string<RunStoppedException|EngineException>}>
     */
    public static function failedRuns(): array
    {
        return [
            'stopped' => ['stopped', 130, RunStoppedException::class],
            'failed' => ['failed', 2, EngineException::class],
        ];
    }

    /**
     * @param class-string<RunStoppedException|EngineException> $exception
     */
    #[DataProvider('failedRuns')]
    public function testAResultInAnExceptionIsFoundByClass(string $status, int $exitCode, string $exception): void
    {
        $manager = new TestableProcessManager();
        $manager->setMockExitCode($exitCode);
        $test = self::test([new RegionScenario('de')], ['Region de'], $manager, $status);

        try {
            $test->run();
            $this->fail('run() returned');
        } catch (RunStoppedException|EngineException $e) {
            $this->assertInstanceOf($exception, $e);
            $this->assertSame('Region de', $e->result()?->scenario(RegionScenario::class)->name);
        }
    }

    public function testEachRunKeepsItsOwnClasses(): void
    {
        $test = self::test([new RegionScenario('de')], ['Region de', 'Region fr']);
        $first = $test->run();
        $second = $test->scenarios([new RegionScenario('fr')])->run();

        $this->assertSame('Region de', $first->scenario(RegionScenario::class)->name);
        $this->assertSame(
            "Tests\Scenarios\RegionScenario was used for 2 scenarios; pass the name of one: 'Region de', 'Region fr'.",
            self::refusal($second, RegionScenario::class)
        );
    }

    // --- what the result shows ---

    public function testTheClassIsNotInTheResultDocument(): void
    {
        $manager = new TestableProcessManager();
        $result = self::test([new RegionScenario('de')], ['Region de'], $manager)->run();
        $plain = Result::fromEngineOutput(self::document(['Region de']));

        $this->assertSame('Region de', $result->scenario(RegionScenario::class)->name);
        $this->assertSame($plain?->toArray(), $result->toArray());
        $this->assertSame($plain?->toJson(), $result->toJson());
        $this->assertSame(json_encode($plain), json_encode($result));
        $this->assertStringContainsString('Region de', $manager->getWrittenInput());
        $this->assertStringNotContainsString('RegionScenario', $manager->getWrittenInput());
    }

    public function testADumpHasNoPathOfAnAnonymousClass(): void
    {
        $result = self::test([self::anonymous('Out')], ['Out'])->run();
        ob_start();
        var_dump($result);
        $dumps = [(string) ob_get_clean(), print_r($result, true), var_export($result, true), serialize($result)];

        foreach ($dumps as $dump) {
            $this->assertStringContainsString('BaseScenario@anonymous', $dump);
            // Not the folder: var_export() escapes the backslashes of a Windows path.
            $this->assertStringNotContainsStringIgnoringCase(basename(__FILE__), $dump);
        }
    }

    public function testASerializedResultFindsTheClass(): void
    {
        $anonymous = self::anonymous('Out');
        $result = unserialize(serialize(self::test([BuyerScenario::class, $anonymous], ['Buyer', 'Out'])->run()));

        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame('Buyer', $result->scenario(BuyerScenario::class)->name);
        $this->assertSame('Out', $result->scenario($anonymous::class)->name);
    }

    // --- helpers ---

    /**
     * A test of these scenarios. Its engine writes a result with scenarios of these names.
     *
     * @param list<class-string<Scenario>|Scenario> $scenarios
     * @param list<string> $names
     */
    private static function test(
        array $scenarios,
        array $names,
        TestableProcessManager $manager = new TestableProcessManager(),
        string $status = 'completed',
    ): VoltTest {
        $test = VoltTest::create('T')->target('https://shop.example.com')->scenarios($scenarios);

        return self::on($test, $names, $manager, $status);
    }

    /**
     * @param list<string> $names
     */
    private static function on(
        VoltTest $test,
        array $names,
        TestableProcessManager $manager = new TestableProcessManager(),
        string $status = 'completed',
    ): VoltTest {
        $manager->setMockOutput(self::document($names, $status));
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);

        return $test;
    }

    /**
     * What the engine writes for scenarios with these names.
     *
     * @param list<string> $names
     */
    private static function document(array $names, string $status = 'completed'): string
    {
        return json_encode([
            'passed' => $status === 'completed',
            'status' => $status,
            'scenario_stats' => array_map(static fn (string $name): array => ['scenario_name' => $name], $names),
        ], JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * A scenario of an anonymous class, the same one at every call.
     */
    private static function anonymous(string $name): Scenario
    {
        return new class ($name) extends BaseScenario {
            public function __construct(private readonly string $name)
            {
                parent::__construct();
            }

            protected function settings(ScenarioConfig $c): void
            {
                $c->name($this->name);
            }
        };
    }

    /**
     * The message of the exception scenario() throws.
     */
    private static function refusal(Result $result, string $scenario): string
    {
        try {
            $result->scenario($scenario);
        } catch (VoltTestException $e) {
            self::assertSame(VoltTestException::class, $e::class);

            return $e->getMessage();
        }
        self::fail("scenario('{$scenario}') was found");
    }
}
