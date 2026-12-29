<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Tests\Scenarios\BaseScenario;
use Tests\Scenarios\BuyerScenario;
use Tests\Scenarios\FailingScenario;
use Tests\Scenarios\PrivateScenario;
use Tests\Scenarios\RegionScenario;
use Tests\Scenarios\SecretBuilds;
use Tests\Scenarios\SeedScenario;
use Tests\Scenarios\Shared\BaseSteps;
use Tests\Scenarios\VisitorScenario;
use Tests\Scenarios\WeightedScenario;
use Tests\Support\ChecksTraces;
use VoltTest\Data\Csv;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\OnFail;
use VoltTest\Scenario;
use VoltTest\ScenarioBuilder;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;
use VoltTest\Threshold;
use VoltTest\UserClass;
use VoltTest\VoltTest;

/**
 * Scenario classes and VoltTest::scenarios(): they write what the inline form writes, and the
 * entries that are refused.
 */
class ScenarioClassTest extends TestCase
{
    use ChecksTraces;

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- the same JSON as the inline form ---

    public function testAClassAndItsInlineEquivalentWriteTheSameJson(): void
    {
        $class = self::test()->scenarios([new class () extends Scenario {
            public function configure(ScenarioConfig $c): void
            {
                $c->name('Checkout')->description('Buys one product')->weight(70)->thinkTime('1s-3s')
                    ->cookies(true)->cookies(['locale' => 'de-DE', '1' => 'one'])
                    ->vars(['currency' => 'CHF'])
                    ->data(Csv::file('users.csv', mode: Csv::UNIQUE))
                    ->thresholds(['p95 < 800ms', Threshold::errorRate(below: '1%')->abortOnFail()]);
            }

            public function steps(Steps $s): void
            {
                $s->step('Login')->post('/login')->json(['email' => '${email}'])->extractJson('token', 'data.token');
                $s->repeat('Wait for order', until: 'state == "ready"', max: 20, steps: static function (Steps $group): void {
                    $group->step('Order')->get('/order')->bearer('${token}')->extractJson('state', 'status');
                    $group->step('Order events')->get('/order/events')->thinkTime('1s');
                });
                $s->step('Logout')->post('/logout')->checkStatus(204);
            }
        }]);

        $inline = self::test();
        $scenario = $inline->scenario('Checkout', weight: 70, description: 'Buys one product')->thinkTime('1s-3s')
            ->cookies(true)->cookies(['locale' => 'de-DE', '1' => 'one'])
            ->vars(['currency' => 'CHF'])
            ->data(Csv::file('users.csv', mode: Csv::UNIQUE))
            ->thresholds(['p95 < 800ms', Threshold::errorRate(below: '1%')->abortOnFail()]);
        $scenario->step('Login')->post('/login')->json(['email' => '${email}'])->extractJson('token', 'data.token');
        $scenario->steps(static function (Steps $s): void {
            $s->repeat('Wait for order', until: 'state == "ready"', max: 20, steps: static function (Steps $group): void {
                $group->step('Order')->get('/order')->bearer('${token}')->extractJson('state', 'status');
                $group->step('Order events')->get('/order/events')->thinkTime('1s');
            });
        });
        $scenario->step('Logout')->post('/logout')->checkStatus(204);

        $this->assertSame('2.0', $class->toArray()['schema_version']);
        $this->assertSame($inline->toJson(), $class->toJson());
    }

    public function testAClassPassedByNameWritesWhatTheInlineFormWrites(): void
    {
        $inline = self::test();
        $scenario = $inline->scenario('Buyer', weight: 20)->thinkTime('10ms');
        $scenario->step('Home')->get('/')->checkStatus(200);
        $scenario->step('Cart')->get('/cart')->checkStatus(200);

        $this->assertSame($inline->toJson(), self::test()->scenarios([BuyerScenario::class => 20])->toJson());
    }

    /**
     * One row per method of ScenarioConfig: the setting in configure(), and inline for a scenario 'S'.
     *
     * @return array<string, array{\Closure(ScenarioConfig): mixed, \Closure(VoltTest): ScenarioBuilder}>
     */
    public static function configMethods(): array
    {
        $constant = static fn (): Load => Load::constant(virtualUsers: 5, duration: '4m', stopGrace: '10s');

        return [
            'name' => [
                static fn (ScenarioConfig $c) => $c->name('Renamed'),
                static fn (VoltTest $t) => $t->scenario('Renamed'),
            ],
            'description' => [
                static fn (ScenarioConfig $c) => $c->description('Buys one product'),
                static fn (VoltTest $t) => $t->scenario('S', description: 'Buys one product'),
            ],
            'weight' => [
                static fn (ScenarioConfig $c) => $c->weight(3),
                static fn (VoltTest $t) => $t->scenario('S', weight: 3),
            ],
            'thinkTime' => [
                static fn (ScenarioConfig $c) => $c->thinkTime(Duration::seconds(1), Duration::seconds(3)),
                static fn (VoltTest $t) => $t->scenario('S')->thinkTime(Duration::seconds(1), Duration::seconds(3)),
            ],
            'cookies' => [
                static fn (ScenarioConfig $c) => $c->cookies(false)->cookies(['locale' => 'de-DE']),
                static fn (VoltTest $t) => $t->scenario('S')->cookies(false)->cookies(['locale' => 'de-DE']),
            ],
            'vars' => [
                static fn (ScenarioConfig $c) => $c->vars(['currency' => 'CHF']),
                static fn (VoltTest $t) => $t->scenario('S')->vars(['currency' => 'CHF']),
            ],
            'load' => [
                static fn (ScenarioConfig $c) => $c->load($constant()),
                static fn (VoltTest $t) => $t->scenario('S')->load($constant()),
            ],
            'startAt' => [
                static fn (ScenarioConfig $c) => $c->load($constant())->startAt('1m'),
                static fn (VoltTest $t) => $t->scenario('S')->load($constant())->startAt('1m'),
            ],
            'runOnce' => [
                static fn (ScenarioConfig $c) => $c->runOnce(),
                static fn (VoltTest $t) => $t->scenario('S')->runOnce(),
            ],
            'teardown' => [
                static fn (ScenarioConfig $c) => $c->teardown(),
                static fn (VoltTest $t) => $t->scenario('S')->teardown(),
            ],
            'data' => [
                static fn (ScenarioConfig $c) => $c->data(Csv::file('users.csv', header: false)),
                static fn (VoltTest $t) => $t->scenario('S')->data(Csv::file('users.csv', header: false)),
            ],
            'thresholds' => [
                static fn (ScenarioConfig $c) => $c->thresholds(['p95 < 800ms', Threshold::errorRate(below: '1%')]),
                static fn (VoltTest $t) => $t->scenario('S')->thresholds(['p95 < 800ms', Threshold::errorRate(below: '1%')]),
            ],
        ];
    }

    /**
     * @param \Closure(ScenarioConfig): mixed $configure
     * @param \Closure(VoltTest): ScenarioBuilder $build
     */
    #[DataProvider('configMethods')]
    public function testEveryConfigMethodWritesWhatTheInlineChainWrites(\Closure $configure, \Closure $build): void
    {
        $class = self::test()->scenarios([self::scenario($configure)]);
        $inline = self::test();
        $build($inline)->step('Home')->get('/');
        $unset = self::test()->scenarios([self::scenario()]);
        foreach ([$class, $inline, $unset] as $test) {
            // A load scenario, which a runOnce() or teardown() one needs beside it. It takes no weight.
            $test->scenario('Pool')->load(Load::constant(virtualUsers: 1, duration: '1m'))->step('Home')->get('/');
        }

        $this->assertSame($inline->toJson(), $class->toJson());
        $this->assertNotSame($unset->toJson(), $class->toJson(), 'The row sets nothing');
    }

    public function testConfigHasEverySettingOfTheInlineChain(): void
    {
        $inline = self::settings(ScenarioBuilder::class, ['__clone', 'step', 'steps', 'getName', 'getWeight', 'toArray']);
        $config = self::settings(ScenarioConfig::class, ['name', 'description', 'weight']);

        $this->assertNotSame([], $inline);
        $this->assertSame($inline, $config);
        $this->assertEqualsCanonicalizing(
            ['name', 'description', 'weight', ...array_keys($config)],
            array_keys(self::configMethods()),
            'configMethods() has a row per method'
        );
    }

    public function testScenarioTakesOnlyThreeNamesFromTheClassesOfUsers(): void
    {
        $methods = array_map(static fn (\ReflectionMethod $m): string => $m->getName(), (new \ReflectionClass(Scenario::class))->getMethods());

        $this->assertSame(['configure', 'steps', 'run'], $methods);
        $this->assertSame([], (new \ReflectionClass(Scenario::class))->getProperties());
    }

    // --- entries ---

    public function testScenariosTakesClassNamesObjectsAndWeights(): void
    {
        $test = self::test();

        $this->assertSame($test, $test->scenarios([VisitorScenario::class, new RegionScenario('de'), SeedScenario::class]));
        $this->assertSame(['Visitor' => null, 'Region de' => null, 'Seed' => null], self::weights($test));

        $weighted = self::test()->scenarios([BuyerScenario::class => 70, new RegionScenario('de', weight: 5), VisitorScenario::class => 30]);
        $this->assertSame(['Buyer' => 70, 'Region de' => 5, 'Visitor' => 30], self::weights($weighted));
    }

    public function testInlineScenariosBeforeAndAfterJoinTheSameList(): void
    {
        $test = self::test();
        $test->scenario('First')->step('Home')->get('/');
        $test->scenarios([BuyerScenario::class, new RegionScenario('de')]);
        $test->scenario('Between')->step('Home')->get('/');
        $test->scenarios([VisitorScenario::class])->scenarios([]);
        $test->scenario('Last')->step('Home')->get('/');

        $this->assertSame(['First', 'Buyer', 'Region de', 'Between', 'Visitor', 'Last'], array_keys(self::weights($test)));

        $imported = VoltTest::fromJson($test->toJson())->scenarios([WeightedScenario::class => null]);
        $this->assertSame(['First', 'Buyer', 'Region de', 'Between', 'Visitor', 'Last', 'Weighted'], array_keys(self::weights($imported)));
    }

    /**
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function badEntries(): array
    {
        $entry = 'scenarios() entry %d must be a class name, an object or a class name => weight, got %s';
        $weight = "scenarios(): the weight of 'Tests\Scenarios\BuyerScenario' must be a whole number of 1 or more, or null for none, got %s";
        $key = 'scenarios(): the key %d is neither a class name nor the next list position, %d; '
            . 'to set a weight, use class name => weight or configure(); if this is a filtered list, pass it through array_values()';
        $name = "scenarios(): '%s' is not a class, so it can't be a key; to name a scenario, call \$c->name() in its configure()";
        $named = "scenarios(): the weight of 'Buyer' must be a whole number of 1 or more, or null for none, got %s";

        return [
            'an int' => [[5], sprintf($entry, 0, 'int')],
            'null, after a good entry' => [[VisitorScenario::class, null], sprintf($entry, 1, 'null')],
            'an int, after a class name with a weight' => [[VisitorScenario::class => 1, 70], sprintf($entry, 1, 'int')],
            'a list' => [[[BuyerScenario::class]], sprintf($entry, 0, 'array')],
            'an object of another class' => [[new \stdClass()], 'scenarios(): stdClass must extend VoltTest\Scenario'],
            'a closure' => [[static fn () => null], 'scenarios(): Closure must extend VoltTest\Scenario'],
            'weight 0' => [[BuyerScenario::class => 0], sprintf($weight, '0')],
            'a negative weight' => [[BuyerScenario::class => -1], sprintf($weight, '-1')],
            'a weight in a string' => [[BuyerScenario::class => '70'], sprintf($weight, 'string')],
            'a float weight' => [[BuyerScenario::class => 1.5], sprintf($weight, 'float')],
            'a bool weight' => [[BuyerScenario::class => true], sprintf($weight, 'bool')],
            'an object as a weight' => [[BuyerScenario::class => new BuyerScenario()], sprintf($weight, 'Tests\Scenarios\BuyerScenario')],
            'a class name as a weight' => [[BuyerScenario::class => VisitorScenario::class], sprintf($weight, 'string')],
            'name => class name' => [['Buyer' => BuyerScenario::class], sprintf($name, 'Buyer')],
            'name => object' => [['Buyer' => new BuyerScenario()], sprintf($name, 'Buyer')],
            'name => class name, between good entries' => [
                [VisitorScenario::class => 1, 'Buyer' => BuyerScenario::class, WeightedScenario::class => 2],
                sprintf($name, 'Buyer'),
            ],
            'name => a class that is not a scenario' => [['Buyer' => \stdClass::class], sprintf($name, 'Buyer')],
            'name => an object that is not a scenario' => [['Buyer' => new \stdClass()], sprintf($named, 'stdClass')],
            'name => a string that is not a class' => [['Buyer' => 'App\Nope'], sprintf($named, 'string')],
            'name => weight' => [
                ['Buyer' => 70],
                "scenarios(): class 'Buyer' was not found; pass a class name such as BuyerScenario::class, and check that Composer can load it",
            ],
            'weight => class name' => [[70 => BuyerScenario::class, 30 => VisitorScenario::class], sprintf($key, 70, 0)],
            'weight => class name, the same weight twice: PHP keeps the last' => [[50 => VisitorScenario::class], sprintf($key, 50, 0)],
            'weight => class name, with weight 0' => [[100 => BuyerScenario::class, 0 => VisitorScenario::class], sprintf($key, 100, 0)],
            'weight => class name, after a class name => weight' => [[BuyerScenario::class => 70, 30 => VisitorScenario::class], sprintf($key, 30, 0)],
            'weight => class name, after a list entry' => [[BuyerScenario::class, 70 => VisitorScenario::class], sprintf($key, 70, 1)],
            'weight => object' => [[70 => new RegionScenario('de')], sprintf($key, 70, 0)],
            'a negative key' => [[-1 => BuyerScenario::class], sprintf($key, -1, 0)],
            'a filtered list without its first entry' => [array_filter([null, BuyerScenario::class]), sprintf($key, 1, 0)],
            'a filtered list without a middle entry' => [array_filter([BuyerScenario::class, null, VisitorScenario::class]), sprintf($key, 2, 1)],
        ];
    }

    /**
     * @param array<array-key, mixed> $items
     */
    #[DataProvider('badEntries')]
    public function testABadEntryIsRefused(array $items, string $message): void
    {
        $this->assertSame($message, self::refusal(static fn () => self::add(self::test(), $items)));
    }

    public function testAnEntryWithABadKeyAddsNothing(): void
    {
        $test = self::test();
        $test->scenario('Inline')->step('Home')->get('/');
        $before = $test->toJson();
        $filtered = [new RegionScenario('de'), 2 => VisitorScenario::class];

        $this->assertStringStartsWith('scenarios(): the key 2 is', self::refusal(static fn () => $test->scenarios($filtered)));

        $this->assertSame($before, $test->toJson());
        $test->scenarios(array_values($filtered));
        $this->assertSame(['Inline', 'Region de', 'Visitor'], array_keys(self::weights($test)));
    }

    // --- weights ---

    public function testWeightsFromScenariosAndAnInlineScenario(): void
    {
        $test = self::test()->scenarios([BuyerScenario::class => 20, VisitorScenario::class => 75]);
        $test->scenario('Admin', weight: 5)->step('Dashboard')->get('/admin');

        $this->assertSame(['Buyer' => 20, 'Visitor' => 75, 'Admin' => 5], self::weights($test));
        $this->assertArrayNotHasKey('weights', $test->toArray());
        $this->assertStringNotContainsString('"weights"', $test->toJson());
    }

    public function testTheWeightInScenariosWinsOverConfigure(): void
    {
        $this->assertSame(['Weighted' => 40], self::weights(self::test()->scenarios([WeightedScenario::class])));
        $this->assertSame(['Weighted' => 3], self::weights(self::test()->scenarios([WeightedScenario::class => 3])));
    }

    public function testNullClearsTheClassWeight(): void
    {
        $test = self::test()->scenarios([WeightedScenario::class => null, VisitorScenario::class]);

        $this->assertSame(['Weighted' => null, 'Visitor' => null], self::weights($test));
    }

    public function testAMixOfWeightedAndUnweightedIsRefusedByName(): void
    {
        $test = self::test()->scenarios([BuyerScenario::class => 20, VisitorScenario::class, new RegionScenario('de'), SeedScenario::class]);
        $test->scenario('Admin')->step('Dashboard')->get('/admin');

        $this->assertSame(
            "Give every scenario a weight, or none. These scenarios have no weight: 'Visitor', 'Region de', 'Admin'",
            self::refusal(static fn () => $test->toJson())
        );
    }

    /**
     * @return array<string, array{\Closure(?int): Scenario, string}>
     */
    public static function scenariosOutsideTheDraw(): array
    {
        $kind = "scenario 'Out': weight does not apply to a %s scenario, which is never picked for the load; leave the weight out";

        return [
            'runOnce()' => [
                static fn (?int $weight): Scenario => new class ($weight) extends BaseScenario {
                    protected function settings(ScenarioConfig $c): void
                    {
                        $c->runOnce();
                    }
                },
                sprintf($kind, 'run_once'),
            ],
            'teardown()' => [
                static fn (?int $weight): Scenario => new class ($weight) extends BaseScenario {
                    protected function settings(ScenarioConfig $c): void
                    {
                        $c->teardown();
                    }
                },
                sprintf($kind, 'teardown'),
            ],
            'own load' => [
                static fn (?int $weight): Scenario => new class ($weight) extends BaseScenario {
                    protected function settings(ScenarioConfig $c): void
                    {
                        $c->load(Load::constant(virtualUsers: 1, duration: '1m'));
                    }
                },
                "scenario 'Out': weight does not apply to a scenario with its own load, which is never picked by weight; leave the weight out",
            ],
        ];
    }

    /**
     * @param \Closure(?int): Scenario $scenario
     */
    #[DataProvider('scenariosOutsideTheDraw')]
    public function testAWeightOnAScenarioOutsideTheDrawIsRefused(\Closure $scenario, string $message): void
    {
        foreach ([
            'from scenarios()' => [$scenario(null)::class => 5],
            'from configure()' => [$scenario(5)],
        ] as $from => $items) {
            $test = self::test()->scenarios($items);
            $test->scenario('Load', weight: 1)->step('Home')->get('/');

            $this->assertSame($message, self::refusal(static fn () => $test->toJson()), $from);
        }
        $cleared = self::test()->scenarios([$scenario(null)]);
        $cleared->scenario('Load', weight: 1)->step('Home')->get('/');
        $this->assertSame(['Out' => null, 'Load' => 1], self::weights($cleared));
    }

    public function testAWeightBelowOneInConfigureIsRefused(): void
    {
        foreach ([0, -5] as $weight) {
            $this->assertSame(
                "scenario 'S': weight must be 1 or more, got {$weight}; leave it out for no weight",
                self::refusal(static fn () => self::test()->scenarios([self::scenario(static fn (ScenarioConfig $c) => $c->weight($weight))]))
            );
        }
    }

    // --- names ---

    public function testTheNameIsTheClassNameWithoutScenario(): void
    {
        $this->assertSame(['Buyer'], array_keys(self::weights(self::test()->scenarios([BuyerScenario::class]))));
        $this->assertSame(['Buyer'], array_keys(self::weights(self::test()->scenarios([new BuyerScenario()]))));
        foreach ([
            'App\Load\BuyerScenario' => 'Buyer',
            'App\Checkout' => 'Checkout',
            'App\Scenario' => 'Scenario',
            'App\ScenarioBuyer' => 'ScenarioBuyer',
            'BuyerScenario' => 'Buyer',
            'Scenario' => 'Scenario',
        ] as $class => $name) {
            $this->assertSame($name, UserClass::shortName($class));
        }
    }

    public function testNameReplacesIt(): void
    {
        $this->assertSame(['Region de'], array_keys(self::weights(self::test()->scenarios([new RegionScenario('de')]))));
    }

    public function testTheSameClassTwiceNeedsTwoNames(): void
    {
        $this->assertSame(
            ['Region de', 'Region fr'],
            array_keys(self::weights(self::test()->scenarios([new RegionScenario('de'), new RegionScenario('fr')])))
        );

        $message = "scenario name 'Buyer' is already used; scenario names must be unique. "
            . 'It is the name of Tests\Scenarios\BuyerScenario; set another with $c->name() in configure()';
        $this->assertSame($message, self::refusal(static fn () => self::test()->scenarios([new BuyerScenario(), BuyerScenario::class])));

        $test = self::test();
        $test->scenario('Buyer')->step('Home')->get('/');
        $this->assertSame($message, self::refusal(static fn () => $test->scenarios([BuyerScenario::class])));

        $test = self::test()->scenarios([BuyerScenario::class]);
        $this->assertSame(
            "scenario name 'Buyer' is already used; scenario names must be unique",
            self::refusal(static fn () => $test->scenario('Buyer'))
        );
    }

    public function testABadNameIsRefused(): void
    {
        foreach ([
            '' => "scenario 'Region S': name() must not be blank",
            " \n" => "scenario 'Region S': name() must not be blank",
            "Caf\xe9" => "scenario 'Region S': name() must be valid UTF-8",
        ] as $name => $message) {
            $this->assertSame($message, self::refusal(static fn () => self::test()->scenarios([
                self::scenario(static fn (ScenarioConfig $c) => $c->name('Region S')->name($name)),
            ])));
        }
    }

    public function testAnotherSpellingOfAClassNameWorks(): void
    {
        // Composer finds the file by the declared name only, so PHP knows the lower-case one once the class is loaded.
        $this->assertTrue(class_exists(BuyerScenario::class));
        $expected = self::test()->scenarios([BuyerScenario::class => 3])->toJson();

        foreach (['\Tests\Scenarios\BuyerScenario', 'tests\scenarios\buyerscenario'] as $class) {
            $test = self::test();
            self::add($test, [$class => 3]);
            $this->assertSame($expected, $test->toJson(), $class);
        }
    }

    // --- classes that can't be created ---

    /**
     * @return array<string, array{string, string}>
     */
    public static function badClasses(): array
    {
        return [
            'missing' => [
                'App\Nope',
                "scenarios(): class 'App\Nope' was not found; pass a class name such as BuyerScenario::class, and check that Composer can load it",
            ],
            'abstract' => [BaseScenario::class, 'scenarios(): Tests\Scenarios\BaseScenario is abstract; pass a class that extends it'],
            'abstract, with a leading backslash and in another case' => [
                '\tests\scenarios\BASESCENARIO',
                'scenarios(): Tests\Scenarios\BaseScenario is abstract; pass a class that extends it',
            ],
            'abstract, and not a scenario' => [BaseSteps::class, 'scenarios(): Tests\Scenarios\Shared\BaseSteps is abstract; pass a class that extends it'],
            'VoltTest\Scenario itself' => [Scenario::class, 'scenarios(): VoltTest\Scenario is abstract; pass a class that extends it'],
            'wrong parent' => [\stdClass::class, 'scenarios(): stdClass must extend VoltTest\Scenario'],
            'private constructor' => [
                PrivateScenario::class,
                "scenarios(): Tests\Scenarios\PrivateScenario can't be created from its name, because its constructor is not public; "
                    . 'pass an object, such as new PrivateScenario(...)',
            ],
            'required argument' => [
                RegionScenario::class,
                "scenarios(): Tests\Scenarios\RegionScenario can't be created from its name, because its constructor needs \$region; "
                    . 'pass an object, such as new RegionScenario(...)',
            ],
            // An enum can't extend a class, so it stops here and not at the general message.
            'enum' => [OnFail::class, 'scenarios(): VoltTest\OnFail must extend VoltTest\Scenario'],
        ];
    }

    #[DataProvider('badClasses')]
    public function testAClassThatCannotBeCreatedIsRefused(string $class, string $message): void
    {
        // The row in another case needs the class loaded, as in testAnotherSpellingOfAClassNameWorks().
        $this->assertTrue(class_exists(BaseScenario::class));
        $this->assertSame($message, self::refusal(static fn () => self::add(self::test(), [$class])), 'the class name');
        $this->assertSame($message, self::refusal(static fn () => self::add(self::test(), [$class => 5])), 'the class name with a weight');
    }

    public function testAClassThatCannotBeCreatedForAnotherReasonGetsTheGeneralMessage(): void
    {
        $this->assertSame(
            "scenarios(): VoltTest\OnFail can't be created from its name; pass a class with a public constructor, or an object",
            self::refusal(static fn () => UserClass::create(OnFail::class, \UnitEnum::class, 'scenarios()'))
        );
    }

    public function testAnObjectOfAClassWithAPrivateConstructorIsTaken(): void
    {
        $this->assertSame(['Private'], array_keys(self::weights(self::test()->scenarios([PrivateScenario::create()]))));
    }

    public function testAnExceptionFromAConstructorIsNotHidden(): void
    {
        try {
            self::test()->scenarios([FailingScenario::class]);
            $this->fail('The class was created');
        } catch (\DomainException $e) {
            $this->assertSame('no shop is configured', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    // --- anonymous classes ---

    public function testAnAnonymousClassNeedsAName(): void
    {
        $unnamed = new class () extends Scenario {
            public function steps(Steps $s): void
            {
                $s->step('Home')->get('/');
            }
        };

        $this->assertSame(
            'scenarios(): an anonymous class has no name of its own; set one with $c->name() in configure()',
            self::refusal(static fn () => self::test()->scenarios([$unnamed]))
        );
        $this->assertSame(['S'], array_keys(self::weights(self::test()->scenarios([self::scenario()]))));
    }

    /**
     * @return array<string, array{\Closure(): mixed, non-empty-string}>
     */
    public static function anonymousClassMessages(): array
    {
        $unnamed = static fn (\Closure $configure): Scenario => new class ($configure) extends Scenario {
            public function __construct(private readonly \Closure $configure)
            {
            }

            public function configure(ScenarioConfig $c): void
            {
                ($this->configure)($c);
            }

            public function steps(Steps $s): void
            {
            }
        };
        $other = new class () {
        };
        $label = 'VoltTest\Scenario@anonymous';

        return [
            'a refused think time before name()' => [
                static fn () => self::test()->scenarios([$unnamed(static fn (ScenarioConfig $c) => $c->thinkTime('soon')->name('S'))]),
                "scenario '{$label}': think_time",
            ],
            'a blank name' => [
                static fn () => self::test()->scenarios([$unnamed(static fn (ScenarioConfig $c) => $c->name(' '))]),
                "scenario '{$label}': name() must not be blank",
            ],
            'a name that is already used' => [
                static fn () => self::test()->scenarios([self::scenario(), $unnamed(static fn (ScenarioConfig $c) => $c->name('S'))]),
                "scenario name 'S' is already used; scenario names must be unique. It is the name of {$label}; set another",
            ],
            'a constructor argument' => [
                static fn () => self::add(self::test(), [$unnamed(static fn () => null)::class]),
                "scenarios(): {$label} can't be created from its name, because its constructor needs \$configure; "
                    . 'pass an object, such as new Scenario@anonymous(...)',
            ],
            'a weight' => [
                static fn () => self::add(self::test(), [$unnamed(static fn () => null)::class => 0]),
                "scenarios(): the weight of '{$label}' must be a whole number of 1 or more, or null for none, got 0",
            ],
            'another parent' => [
                static fn () => self::add(self::test(), [$other]),
                'scenarios(): class@anonymous must extend VoltTest\Scenario',
            ],
            'another parent, by name' => [
                static fn () => self::add(self::test(), [$other::class]),
                'scenarios(): class@anonymous must extend VoltTest\Scenario',
            ],
            'an anonymous class that is not loaded' => [
                static fn () => self::add(self::test(), ["App\Shop@anonymous\0" . __FILE__ . ':1$0']),
                "scenarios(): class 'App\Shop@anonymous' was not found",
            ],
            'an anonymous class that is not loaded, as the key of a class' => [
                static fn () => self::add(self::test(), ["App\Shop@anonymous\0" . __FILE__ . ':1$0' => BuyerScenario::class]),
                "scenarios(): 'App\Shop@anonymous' is not a class, so it can't be a key",
            ],
        ];
    }

    /**
     * @param \Closure(): mixed $call
     * @param non-empty-string $message
     */
    #[DataProvider('anonymousClassMessages')]
    public function testMessagesForAnAnonymousClassHoldNoPath(\Closure $call, string $message): void
    {
        $thrown = self::refusal($call);

        $this->assertStringStartsWith($message, $thrown);
        $this->assertStringNotContainsString("\0", $thrown);
        $this->assertStringNotContainsString(__DIR__, $thrown);
        $this->assertStringNotContainsString(basename(__FILE__), $thrown);
    }

    // --- nothing half-added ---

    /**
     * @return iterable<string, array{array<array-key, mixed>, non-empty-string, int}>
     */
    public static function failingEntries(): iterable
    {
        $entries = [
            'configure()' => [[self::scenario(static fn (ScenarioConfig $c) => $c->thinkTime('soon'))], "scenario 'S': think_time"],
            'steps()' => [
                [self::scenario(steps: static function (Steps $s): void {
                    $s->step('Home')->get('/');
                    $s->step('Home');
                })],
                "scenario 'S': step name 'Home' is already used",
            ],
            'the name' => [[self::scenario(static fn (ScenarioConfig $c) => $c->name('Inline'))], "scenario name 'Inline' is already used"],
            'the weight in configure()' => [[self::scenario(static fn (ScenarioConfig $c) => $c->weight(0))], "scenario 'S': weight must be 1 or more"],
            'the weight in scenarios()' => [[BuyerScenario::class => 0], 'scenarios(): the weight of'],
            'a name as the key of a class name' => [['Buyer' => BuyerScenario::class], "scenarios(): 'Buyer' is not a class"],
            'a name as the key of an object' => [['Buyer' => new BuyerScenario()], "scenarios(): 'Buyer' is not a class"],
            'the class name' => [['App\Nope'], "scenarios(): class 'App\Nope' was not found"],
            'an exception of the class' => [
                [self::scenario(steps: static fn () => throw new \DomainException('no items'))],
                'no items',
            ],
        ];
        foreach ($entries as $what => [$items, $message]) {
            foreach (['first', 'in the middle', 'last'] as $position => $where) {
                yield "{$what}, {$where}" => [$items, $message, $position];
            }
        }
    }

    /**
     * @param array<array-key, mixed> $failing
     * @param non-empty-string $message
     */
    #[DataProvider('failingEntries')]
    public function testNothingIsAddedWhenOneEntryFails(array $failing, string $message, int $position): void
    {
        $test = self::test();
        $test->scenario('Inline')->step('Home')->get('/');
        $before = $test->toJson();
        $good = [new RegionScenario('de'), VisitorScenario::class];

        try {
            self::add($test, [...array_slice($good, 0, $position), ...$failing, ...array_slice($good, $position)]);
            $this->fail('The entry was taken');
        } catch (ConfigException|\DomainException $e) {
            $this->assertStringStartsWith($message, $e->getMessage());
        }

        $this->assertSame($before, $test->toJson());
        $test->scenarios($good)->scenarios([BuyerScenario::class]);
        $this->assertSame(['Inline', 'Region de', 'Visitor', 'Buyer'], array_keys(self::weights($test)));
    }

    /**
     * @param \Closure(ScenarioConfig): mixed $configure
     */
    #[DataProvider('configMethods')]
    public function testConfigCannotBeUsedAfterConfigure(\Closure $configure): void
    {
        $scenario = new class ($configure) extends Scenario {
            public ?ScenarioConfig $kept = null;

            public string $inSteps = '';

            /**
             * @param \Closure(ScenarioConfig): mixed $use
             */
            public function __construct(private readonly \Closure $use)
            {
            }

            public function configure(ScenarioConfig $c): void
            {
                $this->kept = $c->name('S');
            }

            public function steps(Steps $s): void
            {
                $s->step('Home')->get('/');
                $this->inSteps = $this->useKept();
            }

            public function useKept(): string
            {
                try {
                    return $this->kept === null ? 'not configured' : 'used: ' . get_debug_type(($this->use)($this->kept));
                } catch (ConfigException $e) {
                    return $e->getMessage();
                }
            }
        };
        $test = self::test()->scenarios([$scenario]);
        $written = $test->toJson();

        $message = "scenario 'S': configure() has ended; call the ScenarioConfig methods inside it";
        $this->assertSame($message, $scenario->inSteps);
        $this->assertSame($message, $scenario->useKept());
        $this->assertSame($written, $test->toJson());
    }

    public function testConfigCannotBeUsedAfterConfigureThrew(): void
    {
        /** @var \ArrayObject<int, ScenarioConfig> $kept */
        $kept = new \ArrayObject();
        $scenario = self::scenario(static function (ScenarioConfig $c) use ($kept): void {
            $kept->append($c);

            throw new \DomainException('no region');
        });

        try {
            self::test()->scenarios([$scenario]);
            $this->fail('The scenario was added');
        } catch (\DomainException) {
        }

        $config = $kept[0];
        $this->assertInstanceOf(ScenarioConfig::class, $config);
        $this->assertSame(
            "scenario 'S': configure() has ended; call the ScenarioConfig methods inside it",
            self::refusal(static fn () => $config->weight(1))
        );
    }

    // --- secrets ---

    /**
     * @param \Closure(): mixed $build
     * @param non-empty-string $message
     */
    #[DataProviderExternal(SecretBuilds::class, 'all')]
    public function testAThrowInConfigureOrStepsShowsNoSecret(\Closure $build, string $message): void
    {
        $thrown = $this->assertThrowsWithoutShowing(SecretBuilds::SECRET, $build);

        $this->assertStringStartsWith($message, $thrown->getMessage());
    }

    // --- helpers ---

    private static function test(): VoltTest
    {
        return VoltTest::create('T')->target('https://shop.example.com');
    }

    /**
     * A scenario object named 'S' with one step, unless the closures say otherwise.
     *
     * @param (\Closure(ScenarioConfig): mixed)|null $configure
     * @param (\Closure(Steps): mixed)|null $steps
     */
    private static function scenario(?\Closure $configure = null, ?\Closure $steps = null): Scenario
    {
        return new class ($configure, $steps) extends Scenario {
            /**
             * @param (\Closure(ScenarioConfig): mixed)|null $configure
             * @param (\Closure(Steps): mixed)|null $steps
             */
            public function __construct(private readonly ?\Closure $configure, private readonly ?\Closure $steps)
            {
            }

            public function configure(ScenarioConfig $c): void
            {
                $c->name('S');
                if ($this->configure !== null) {
                    ($this->configure)($c);
                }
            }

            public function steps(Steps $s): void
            {
                if ($this->steps !== null) {
                    ($this->steps)($s);

                    return;
                }
                $s->step('Home')->get('/');
            }
        };
    }

    /**
     * scenarios() with items its type does not allow.
     *
     * @param array<array-key, mixed> $items
     */
    private static function add(VoltTest $test, array $items): void
    {
        // @phpstan-ignore argument.type
        $test->scenarios($items);
    }

    /**
     * The message of the ConfigException $call throws.
     *
     * @param \Closure(): mixed $call
     */
    private static function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (ConfigException $e) {
            return $e->getMessage();
        }
        self::fail('Nothing was refused');
    }

    /**
     * The weight of each scenario as written, by name, in order.
     *
     * @return array<string, mixed>
     */
    private static function weights(VoltTest $test): array
    {
        $scenarios = $test->toArray()['scenarios'];
        self::assertIsArray($scenarios);
        $weights = [];
        foreach ($scenarios as $scenario) {
            $scenario = (array) $scenario;
            self::assertIsString($scenario['name']);
            $weights[$scenario['name']] = $scenario['weight'] ?? null;
        }

        return $weights;
    }

    /**
     * The public methods of $class that are not @internal, with their parameters.
     *
     * @param class-string $class
     * @param list<string> $without
     *
     * @return array<string, list<string>>
     */
    private static function settings(string $class, array $without): array
    {
        $settings = [];
        foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (! str_contains((string) $method->getDocComment(), '@internal') && ! in_array($method->getName(), $without, true)) {
                // As PHP prints it: position, required or optional, type, name and default.
                $settings[$method->getName()] = array_map(static fn (\ReflectionParameter $p): string => implode(' ', [
                    (string) $p,
                    ...array_map(static fn (\ReflectionAttribute $a): string => $a->getName(), $p->getAttributes()),
                ]), $method->getParameters());
            }
        }
        ksort($settings);

        return $settings;
    }
}
