<?php

namespace Tests\Scenarios;

use Tests\Scenarios\Shared\RoleSteps;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\SharedSteps;
use VoltTest\Steps;
use VoltTest\VoltTest;

/**
 * Builds that throw while they hold a secret, each with the message it throws. They are here and not
 * in the test, because ChecksTraces skips the frames of Tests\Units: here, the frames of the inline
 * closures are checked too.
 */
final class SecretBuilds
{
    public const SECRET = 'zzSENTINELsecret';

    private const DUPLICATE = "scenario 'Buyer': step name 'Home' is already used; step names must be unique within a scenario";

    /**
     * @return array<string, array{\Closure(): mixed, non-empty-string}>
     */
    public static function all(): array
    {
        return [
            'cookies(), then a refused think time in configure()' => [
                static fn () => self::add(new class () extends Scenario {
                    public function configure(ScenarioConfig $c): void
                    {
                        $c->name('Buyer')->cookies(['session' => SecretBuilds::SECRET])->thinkTime('soon');
                    }

                    public function steps(Steps $s): void
                    {
                    }
                }),
                "scenario 'Buyer': think_time",
            ],
            'an exception of the class in configure()' => [
                static fn () => self::add(new class () extends Scenario {
                    public function configure(ScenarioConfig $c): void
                    {
                        $c->name('Buyer')->vars(['token' => SecretBuilds::SECRET]);

                        throw new \DomainException('no region');
                    }

                    public function steps(Steps $s): void
                    {
                    }
                }),
                'no region',
            ],
            'a refused cookie in configure()' => [
                static fn () => self::add(new class () extends Scenario {
                    public function configure(ScenarioConfig $c): void
                    {
                        $c->name('Buyer')->cookies(['session' => SecretBuilds::SECRET . "\n"]);
                    }

                    public function steps(Steps $s): void
                    {
                    }
                }),
                "scenario 'Buyer': cookies() value of 'session' must not contain a line break",
            ],
            'a refused var in configure()' => [
                static fn () => self::add(new class () extends Scenario {
                    public function configure(ScenarioConfig $c): void
                    {
                        $c->name('Buyer')->vars(['token' => SecretBuilds::SECRET, 'qty' => 1]);
                    }

                    public function steps(Steps $s): void
                    {
                    }
                }),
                "scenario 'Buyer': vars() value of 'qty' must be a string, got int",
            ],
            'a header, then a duplicate step name in steps()' => [
                static fn () => self::add(new class () extends Scenario {
                    public function configure(ScenarioConfig $c): void
                    {
                        $c->name('Buyer');
                    }

                    public function steps(Steps $s): void
                    {
                        $s->step('Home')->get('/')->header('X-Token', SecretBuilds::SECRET);
                        $s->step('Home');
                    }
                }),
                self::DUPLICATE,
            ],
            'a header, then a duplicate step name in a step group' => [
                static fn () => self::add(new class () extends Scenario {
                    public function configure(ScenarioConfig $c): void
                    {
                        $c->name('Buyer');
                    }

                    public function steps(Steps $s): void
                    {
                        $s->repeat('Poll', until: 'true', max: 2, steps: static function (Steps $group): void {
                            $group->step('Home')->get('/')->header('X-Token', SecretBuilds::SECRET);
                            $group->step('Home');
                        });
                    }
                }),
                self::DUPLICATE,
            ],
            'a header, then a duplicate step name in an inline steps() closure' => [
                static fn () => VoltTest::create('T')->scenario('Buyer')->steps(static function (Steps $s): void {
                    $s->step('Home')->get('/')->header('X-Token', self::SECRET);
                    $s->step('Home');
                }),
                self::DUPLICATE,
            ],
            'an object that holds a secret' => [
                static fn () => self::add(new class (self::SECRET) extends Scenario {
                    public function __construct(private readonly string $token)
                    {
                    }

                    public function configure(ScenarioConfig $c): void
                    {
                        $c->name('Buyer');
                    }

                    public function steps(Steps $s): void
                    {
                        throw new \DomainException('no items for a token of ' . strlen($this->token) . ' bytes');
                    }
                }),
                'no items',
            ],
            'an object that holds a secret, thrown in a step group' => [
                static fn () => self::add(new class (self::SECRET) extends Scenario {
                    public function __construct(private readonly string $token)
                    {
                    }

                    public function configure(ScenarioConfig $c): void
                    {
                        $c->name('Buyer');
                    }

                    public function steps(Steps $s): void
                    {
                        // Not static, so the closure holds the object.
                        $s->repeat('Poll', until: 'true', max: 2, steps: function (Steps $group): void {
                            throw new \DomainException('no items for a token of ' . strlen($this->token) . ' bytes');
                        });
                    }
                }),
                'no items',
            ],
            'an inline steps() closure that captures a secret' => [
                static function (): void {
                    $token = self::SECRET;
                    VoltTest::create('T')->scenario('Buyer')->steps(static function (Steps $s) use ($token): void {
                        throw new \DomainException('no items for a token of ' . strlen($token) . ' bytes');
                    });
                },
                'no items',
            ],
            'an inline repeat() closure that captures a secret' => [
                static fn () => VoltTest::create('T')->scenario('Buyer')->steps(static function (Steps $s): void {
                    $token = self::SECRET;
                    $s->repeat('Poll', until: 'true', max: 2, steps: static function (Steps $group) use ($token): void {
                        throw new \DomainException('no items for a token of ' . strlen($token) . ' bytes');
                    });
                }),
                'no items',
            ],
            'an object of another class that holds a secret' => [
                static fn () => self::add(new \ArrayObject([self::SECRET])),
                'scenarios(): ArrayObject must extend VoltTest\Scenario',
            ],
            'an object that holds a secret, passed as a weight' => [
                static fn () => self::add(new RegionScenario(self::SECRET), BuyerScenario::class),
                "scenarios(): the weight of 'Tests\Scenarios\BuyerScenario' must be a whole number of 1 or more, or null for none, got Tests\Scenarios\RegionScenario",
            ],
            'an object that holds a secret, passed under a name' => [
                static fn () => self::add(new RegionScenario(self::SECRET), 'Buyer'),
                "scenarios(): 'Buyer' is not a class, so it can't be a key; to name a scenario, call \$c->name() in its configure()",
            ],
        ];
    }

    /**
     * The same for steps added with Steps::include(), in the inline scenario 'Buyer'.
     *
     * @return array<string, array{\Closure(): mixed, non-empty-string}>
     */
    public static function shared(): array
    {
        $secret = new RoleSteps(self::SECRET);

        return [
            'a header and a body, then a duplicate step name' => [
                static fn () => self::include(new class () implements SharedSteps {
                    public function steps(Steps $s): void
                    {
                        $s->step('Home')->post('/')->header('X-Token', SecretBuilds::SECRET)->json(['password' => SecretBuilds::SECRET]);
                        $s->step('Home');
                    }
                }),
                "scenario 'Buyer': step name 'Auth: Home' is already used",
            ],
            'a header, then a duplicate step name in a step group' => [
                static fn () => self::include(new class () implements SharedSteps {
                    public function steps(Steps $s): void
                    {
                        $s->repeat('Poll', until: 'true', max: 2, steps: static function (Steps $group): void {
                            $group->step('Home')->get('/')->header('X-Token', SecretBuilds::SECRET);
                            $group->step('Home');
                        });
                    }
                }),
                "scenario 'Buyer': step name 'Auth: Home' is already used",
            ],
            'an object that holds a secret, with a blank prefix' => [
                static fn () => self::include($secret, ' '),
                "scenario 'Buyer': include() prefix is blank",
            ],
            'an object that holds a secret, with a prefix that is not UTF-8' => [
                static fn () => self::include($secret, "\xff"),
                "scenario 'Buyer': include() prefix must be valid UTF-8",
            ],
            'an object that holds a secret, inside itself' => [
                static fn () => self::include(new class (self::SECRET) implements SharedSteps {
                    public function __construct(private readonly string $token)
                    {
                    }

                    public function steps(Steps $s): void
                    {
                        $s->step('Login')->get('/login')->bearer($this->token);
                        $s->include($this);
                    }
                }),
                "scenario 'Buyer': include() of VoltTest\SharedSteps@anonymous inside itself",
            ],
            'an object that holds a secret and throws in steps()' => [
                static fn () => self::include(new class (self::SECRET) implements SharedSteps {
                    public function __construct(private readonly string $token)
                    {
                    }

                    public function steps(Steps $s): void
                    {
                        throw new \DomainException('no items for a token of ' . strlen($this->token) . ' bytes');
                    }
                }),
                'no items',
            ],
            'an object that holds a secret and is a scenario too' => [
                static fn () => self::include(new class (self::SECRET) extends Scenario implements SharedSteps {
                    public function __construct(public readonly string $token)
                    {
                    }

                    public function steps(Steps $s): void
                    {
                    }
                }),
                'include(): VoltTest\Scenario@anonymous is a scenario class',
            ],
        ];
    }

    private static function include(#[\SensitiveParameter] SharedSteps $shared, string $prefix = 'Auth'): void
    {
        VoltTest::create('T')->scenario('Buyer')->steps(static fn (Steps $s) => $s->include($shared, prefix: $prefix));
    }

    private static function add(#[\SensitiveParameter] object $item, int|string $key = 0): void
    {
        // @phpstan-ignore argument.type
        VoltTest::create('T')->scenarios([$key => $item]);
    }
}
