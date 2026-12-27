<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Scenarios\BuyerScenario;
use Tests\Scenarios\ClosureScenario;
use Tests\Scenarios\SecretBuilds;
use Tests\Scenarios\Shared\BaseSteps;
use Tests\Scenarios\Shared\EnumSteps;
use Tests\Scenarios\Shared\IncludingSteps;
use Tests\Scenarios\Shared\LoginSteps;
use Tests\Scenarios\Shared\PrivateSteps;
use Tests\Scenarios\Shared\RoleSteps;
use Tests\Support\ChecksTraces;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\InvalidStepException;
use VoltTest\OnFail;
use VoltTest\Scenario;
use VoltTest\ScenarioBuilder;
use VoltTest\SharedSteps;
use VoltTest\Steps;
use VoltTest\VoltTest;

/**
 * Steps::include(): the names and the JSON of the steps it adds, the classes it refuses, and where
 * run() and cloud() look for their multipart files. Every test starts in a new, empty directory.
 */
class SharedStepsTest extends TestCase
{
    use ChecksTraces;

    private const UNIQUE = 'step names must be unique within a scenario';

    private string $cwd;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cwd = (string) getcwd();
        $dir = sys_get_temp_dir() . '/volt-test-shared-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir));
        $this->dir = (string) realpath($dir);
        $this->assertTrue(chdir($this->dir));
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        foreach (array_diff((array) scandir($this->dir), ['.', '..']) as $file) {
            unlink($this->dir . '/' . $file);
        }
        rmdir($this->dir);
        ErrorHandler::unregister();
        parent::tearDown();
    }

    /**
     * Each makes a test with one scenario 'S' whose steps the closure adds.
     *
     * @return array<string, array{\Closure(\Closure(Steps): mixed): VoltTest}>
     */
    public static function scenarios(): array
    {
        return [
            'an inline scenario' => [static function (\Closure $steps): VoltTest {
                $test = self::test();
                $test->scenario('S')->steps($steps);

                return $test;
            }],
            // Its file is in tests/Scenarios.
            'a scenario class' => [static fn (\Closure $steps): VoltTest => self::test()->scenarios([new ClosureScenario($steps)])],
        ];
    }

    // --- names ---

    /**
     * @param \Closure(\Closure(Steps): mixed): VoltTest $scenario
     */
    #[DataProvider('scenarios')]
    public function testIncludePrefixesStepsGroupsAndStepsInGroups(\Closure $scenario): void
    {
        $test = $scenario(static function (Steps $s): void {
            $s->step('Login')->get('/');
            $s->include(LoginSteps::class, prefix: 'Auth');
            $s->step('Poll')->get('/');
        });

        $this->assertSame(['Login', 'Auth: Login', 'Auth: Wait > Auth: Poll', 'Poll'], self::names($test));
    }

    /**
     * @param \Closure(\Closure(Steps): mixed): VoltTest $scenario
     */
    #[DataProvider('scenarios')]
    public function testIncludeInsideAStepGroup(\Closure $scenario): void
    {
        $noGroup = new class () implements SharedSteps {
            public function steps(Steps $s): void
            {
                $s->step('Ping')->get('/ping');
            }
        };
        $test = $scenario(static function (Steps $s) use ($noGroup): void {
            $s->repeat('Group', 'true', 2, static function (Steps $group) use ($noGroup): void {
                $group->step('A')->get('/');
                $group->include(new RoleSteps('admin'), prefix: 'Auth');
                $group->include($noGroup::class, prefix: 'Named');
                $group->step('B')->get('/');
            });
            $s->include(self::shared(static fn (Steps $in) => $in->repeat(
                'Group',
                'true',
                2,
                static fn (Steps $group) => $group->include(new RoleSteps('admin'), prefix: 'Deep')
            )), prefix: 'Auth');
        });

        $this->assertSame(
            ['Group > A', 'Group > Auth: Login', 'Group > Named: Ping', 'Group > B', 'Auth: Group > Auth: Deep: Login'],
            self::names($test)
        );
        // LoginSteps calls repeat().
        $this->assertSame(
            "scenario 'S', step group 'Group': repeat() cannot be used inside a step group, which only holds steps",
            self::refusal(static fn () => $scenario(static fn (Steps $s) => $s->repeat(
                'Group',
                'true',
                2,
                static fn (Steps $group) => $group->include(LoginSteps::class, prefix: 'Auth')
            )))
        );
    }

    /**
     * @return array<string, array{string|null, string|null, list<string>}>
     */
    public static function nestedPrefixes(): array
    {
        return [
            'both' => ['Out', 'In', ['Out: In: Login', 'Out: In: Wait > Out: In: Poll', 'Out: Last', 'After']],
            'the outer one' => ['Out', null, ['Out: Login', 'Out: Wait > Out: Poll', 'Out: Last', 'After']],
            'the inner one' => [null, 'In', ['In: Login', 'In: Wait > In: Poll', 'Last', 'After']],
            'none' => [null, null, ['Login', 'Wait > Poll', 'Last', 'After']],
            'both 0' => ['0', '0', ['0: 0: Login', '0: 0: Wait > 0: 0: Poll', '0: Last', 'After']],
            'an outer 0' => ['0', null, ['0: Login', '0: Wait > 0: Poll', '0: Last', 'After']],
        ];
    }

    /**
     * @param list<string> $names
     */
    #[DataProvider('nestedPrefixes')]
    public function testNestedPrefixesAddUp(?string $outer, ?string $inner, array $names): void
    {
        $this->assertSame($names, self::names(self::inline(static function (Steps $s) use ($outer, $inner): void {
            $s->include(new IncludingSteps(new LoginSteps(), $inner), prefix: $outer);
            $s->step('After')->get('/');
        })));
    }

    public function testIncludeWithoutAPrefixKeepsTheNames(): void
    {
        $this->assertSame(['Login', 'Wait > Poll'], self::names(self::inline(static fn (Steps $s) => $s->include(LoginSteps::class))));
    }

    public function testTheSameStepsTwiceNeedAPrefix(): void
    {
        $this->assertSame(
            ['Auth: Login', 'Auth: Wait > Auth: Poll', 'Again: Login', 'Again: Wait > Again: Poll', 'Login', 'Wait > Poll'],
            self::names(self::inline(static function (Steps $s): void {
                $s->include(LoginSteps::class, prefix: 'Auth');
                $s->include(LoginSteps::class, prefix: 'Again');
                $s->include(LoginSteps::class);
            }))
        );
        foreach (['Login' => null, 'Auth: Login' => 'Auth'] as $name => $prefix) {
            $this->assertSame(
                "scenario 'S': step name '{$name}' is already used; " . self::UNIQUE
                    . '. Tests\Scenarios\Shared\LoginSteps adds it; pass a different prefix: to include()',
                self::refusal(static fn () => self::inline(static function (Steps $s) use ($prefix): void {
                    $s->include(LoginSteps::class, prefix: $prefix);
                    $s->include(LoginSteps::class, prefix: $prefix);
                }))
            );
        }
    }

    /**
     * Each adds a name twice, with the start of the message and the class it names when another
     * prefix would solve it.
     *
     * @return array<string, array{\Closure(Steps): mixed, string, string|null}>
     */
    public static function duplicateNames(): array
    {
        $steps = static fn (string ...$names): SharedSteps => self::shared(static function (Steps $s) use ($names): void {
            foreach ($names as $name) {
                $s->step($name)->get('/');
            }
        });
        $group = static fn (Steps $s, string $name, string $step) => $s->repeat($name, 'true', 2, static fn (Steps $g) => $g->step($step)->get('/'));
        $shared = 'VoltTest\SharedSteps@anonymous';

        return [
            'a step of the scenario' => [static function (Steps $s) use ($steps): void {
                $s->step('A')->get('/');
                $s->include($steps('B', 'A'));
            }, "step name 'A'", $shared],
            'a step with a prefix' => [static function (Steps $s) use ($steps): void {
                $s->step('Auth: A')->get('/');
                $s->include($steps('A'), prefix: 'Auth');
            }, "step name 'Auth: A'", $shared],
            'a numeric step' => [static function (Steps $s) use ($steps): void {
                $s->step('12')->get('/');
                $s->include($steps('12'));
            }, "step name '12'", $shared],
            'a step group' => [static function (Steps $s) use ($group): void {
                $s->step('Poll')->get('/');
                $s->include(self::shared(static fn (Steps $in) => $group($in, 'Poll', 'A')));
            }, "step group name 'Poll'", $shared],
            'a step group named 0' => [static function (Steps $s) use ($group): void {
                $group($s, '0', 'A');
                $s->include(self::shared(static fn (Steps $in) => $group($in, '0', 'B')));
            }, "step group name '0'", $shared],
            'a step in a step group' => [static function (Steps $s) use ($group): void {
                $s->step('A')->get('/');
                $s->include(self::shared(static fn (Steps $in) => $group($in, 'Poll', 'A')));
            }, "step name 'A'", $shared],
            'the step group it is included in' => [
                static fn (Steps $s) => $s->repeat('A', 'true', 2, static fn (Steps $g) => $g->include($steps('A'))),
                "step name 'A'",
                $shared,
            ],
            'a step of the class that includes it' => [
                static fn (Steps $s) => $s->include(self::shared(static function (Steps $out): void {
                    $out->step('Login')->get('/');
                    $out->include(new RoleSteps('admin'));
                })),
                "step name 'Login'",
                RoleSteps::class,
            ],
            'twice in the class' => [
                static fn (Steps $s) => $s->include($steps('A', 'A'), prefix: 'Auth'),
                "step name 'Auth: A'",
                null,
            ],
            'twice in the class, with a numeric name after numeric names' => [static function (Steps $s) use ($steps): void {
                $s->step('7')->get('/');
                $s->step('8')->get('/');
                $s->include($steps('1', '1'));
            }, "step name '1'", null],
            'a step named as its own group in the class' => [
                static fn (Steps $s) => $s->include(self::shared(static fn (Steps $in) => $group($in, 'Poll', 'Poll'))),
                "step name 'Poll'",
                null,
            ],
            'a step of a class the class included' => [
                static fn (Steps $s) => $s->include(self::shared(static function (Steps $out): void {
                    $out->include(new RoleSteps('admin'));
                    $out->step('Login')->get('/');
                })),
                "step name 'Login'",
                null,
            ],
            'a step of the scenario after include()' => [static function (Steps $s) use ($steps): void {
                $s->include($steps('A'));
                $s->step('A');
            }, "step name 'A'", null],
            'a numeric step group after include()' => [static function (Steps $s) use ($steps, $group): void {
                $s->include($steps('12'));
                $group($s, '12', 'A');
            }, "step group name '12'", null],
            // These steps take no prefix, so another one would not help.
            'a blank step' => [static function (Steps $s) use ($steps): void {
                $s->include($steps(' '), prefix: 'Auth');
                $s->include($steps(' '), prefix: 'Again');
            }, "step name ' '", null],
            'a step named 0, after a step group' => [static function (Steps $s) use ($steps, $group): void {
                $group($s, '0', 'A');
                $s->include($steps('0'), prefix: 'Auth');
            }, "step name '0'", null],
        ];
    }

    /**
     * @param \Closure(Steps): mixed $add
     */
    #[DataProvider('duplicateNames')]
    public function testADuplicateNameSaysWhenAnotherPrefixHelps(\Closure $add, string $name, ?string $class): void
    {
        $this->assertSame(
            "scenario 'S': {$name} is already used; " . self::UNIQUE
                . ($class === null ? '' : ". {$class} adds it; pass a different prefix: to include()"),
            self::refusal(static fn () => self::inline($add))
        );
    }

    /**
     * A name as typed, and the name with the prefix 'Auth' or the refusal, for a step and for a step group.
     *
     * @return array<string, array{string, string|array{class-string<\Throwable>, string}, string|array{class-string<\Throwable>, string}}>
     */
    public static function oddNames(): array
    {
        $empty = [InvalidStepException::class, 'Step name cannot be empty'];
        $blank = [ConfigException::class, "scenario 'S': repeat() name is blank; pass a name for the step group"];

        return [
            'empty' => ['', $empty, $blank],
            'zero' => ['0', $empty, 'Auth: 0'],
            'spaces' => ['  ', '  ', $blank],
            'other white space' => ["\u{A0}\t\u{2003}", "\u{A0}\t\u{2003}", $blank],
            'not UTF-8' => ["a\xff", "a\xff", [ConfigException::class, "scenario 'S': repeat() name must be valid UTF-8"]],
            'a space at each end' => [' a ', 'Auth:  a ', 'Auth:  a '],
            'numeric' => ['12', 'Auth: 12', 'Auth: 12'],
        ];
    }

    /**
     * @param string|array{class-string<\Throwable>, string} $step
     * @param string|array{class-string<\Throwable>, string} $group
     */
    #[DataProvider('oddNames')]
    public function testOnlyANameThatIsAcceptedGetsThePrefix(string $name, string|array $step, string|array $group): void
    {
        $adds = [
            [$step, static fn (Steps $s) => $s->step($name)->get('/')],
            [$group, static fn (Steps $s) => $s->repeat($name, 'true', 2, static fn (Steps $g) => $g->step('Inner')->get('/'))],
        ];
        foreach ($adds as [$expected, $add]) {
            // Without include() and without a prefix, an accepted name stays as typed.
            $this->assertSame(is_array($expected) ? $expected : $name, self::firstName($add));
            $this->assertSame(is_array($expected) ? $expected : $name, self::firstName(static fn (Steps $s) => $s->include(self::shared($add))));
            $this->assertSame($expected, self::firstName(static fn (Steps $s) => $s->include(self::shared($add), prefix: 'Auth')));
        }
    }

    public function testABadPrefixIsRefused(): void
    {
        $blank = "scenario 'S': include() prefix is blank; leave it out for no prefix";
        $added = false;
        $shared = self::shared(static function () use (&$added): void {
            $added = true;
        });

        foreach (['' => $blank, ' ' => $blank, "\u{A0}\n" => $blank, "Caf\xe9" => "scenario 'S': include() prefix must be valid UTF-8"] as $prefix => $message) {
            // The prefix is checked before the class.
            foreach ([$shared, 'App\Nope'] as $steps) {
                $this->assertSame($message, self::refusal(static fn () => self::inline(static fn (Steps $s) => self::include($s, $steps, $prefix))));
            }
        }
        $this->assertFalse($added);
    }

    // --- what is written ---

    public function testIncludedStepsWriteTheSameJsonAsInlineSteps(): void
    {
        $add = static fn (string $prefix): \Closure => static function (Steps $s) use ($prefix): void {
            $s->step($prefix . 'Login')->post('/login')->header('X-Shop', 'de')->json(['email' => '${email}'])
                ->extractJson('token', 'data.token')->checkStatus(200)->thinkTime('1s')->thresholds(['p95 < 800ms']);
            $s->repeat($prefix . 'Wait', until: 'state == "ready"', max: 20, steps: static function (Steps $group) use ($prefix): void {
                $group->step($prefix . 'Order')->get('/order')->bearer('${token}')->extractJson('state', 'status');
                $group->step($prefix . '12')->post('/multipart')->multipart(files: ['1' => 'avatar.txt']);
            });
        };

        foreach (['Auth: ' => 'Auth', '' => null] as $names => $prefix) {
            foreach (self::scenarios() as $case => [$scenario]) {
                $this->assertSame(
                    $scenario($add($names))->toJson(),
                    $scenario(static fn (Steps $s) => $s->include(self::shared($add('')), prefix: $prefix))->toJson(),
                    $case
                );
            }
        }
    }

    public function testExtractedVariablesKeepTheirNames(): void
    {
        $test = self::inline(static fn (Steps $s) => $s->include(self::shared(static function (Steps $in): void {
            $in->step('Login')->post('/login')->extractJson('token', 'data.token');
            $in->step('Me')->get('/me')->bearer('${token}');
        }), prefix: 'Auth'));

        $steps = self::steps($test->toJson());

        $this->assertSame(['Auth: Login', 'Auth: Me'], array_keys($steps));
        $this->assertSame(['token'], array_column((array) ($steps['Auth: Login']['extract'] ?? null), 'variable_name'));
        $this->assertStringContainsString('${token}', json_encode($steps['Auth: Me'], JSON_THROW_ON_ERROR));
    }

    public function testAnObjectCanBeIncluded(): void
    {
        $test = self::inline(static function (Steps $s): void {
            $s->include(new RoleSteps('admin'), prefix: 'Admin');
            $s->include(new RoleSteps('buyer'), prefix: 'Buyer');
            $s->include(PrivateSteps::create());
            $s->include(EnumSteps::Home, prefix: 'Enum');
        });

        $this->assertSame(['Admin: Login', 'Buyer: Login', 'Home', 'Enum: Home'], self::names($test));
        $this->assertStringContainsString('/login/admin', $test->toJson());
        $this->assertStringContainsString('/login/buyer', $test->toJson());
    }

    // --- classes that can't be included ---

    /**
     * @return array<string, array{string|SharedSteps, string}>
     */
    public static function badClasses(): array
    {
        $scenario = new class () extends Scenario implements SharedSteps {
            public function steps(Steps $s): void
            {
            }
        };
        $isScenario = 'include(): VoltTest\Scenario@anonymous is a scenario class, and include() would not run its configure(); '
            . 'move the shared steps to a class of their own that implements VoltTest\SharedSteps';

        return [
            'missing' => [
                'App\Nope',
                "include(): class 'App\Nope' was not found; pass a class name such as LoginSteps::class, and check that Composer can load it",
            ],
            'a scenario class' => [BuyerScenario::class, 'include(): Tests\Scenarios\BuyerScenario must implement VoltTest\SharedSteps'],
            'VoltTest\Scenario itself' => [Scenario::class, 'include(): VoltTest\Scenario must implement VoltTest\SharedSteps'],
            'a scenario class that implements it' => [$scenario::class, $isScenario],
            'an object of a scenario class that implements it' => [$scenario, $isScenario],
            'another class' => [\stdClass::class, 'include(): stdClass must implement VoltTest\SharedSteps'],
            'abstract' => [BaseSteps::class, 'include(): Tests\Scenarios\Shared\BaseSteps is abstract; pass a class that extends it'],
            'required argument' => [
                RoleSteps::class,
                "include(): Tests\Scenarios\Shared\RoleSteps can't be created from its name, because its constructor needs \$role; "
                    . 'pass an object, such as new RoleSteps(...)',
            ],
            'private constructor' => [
                PrivateSteps::class,
                "include(): Tests\Scenarios\Shared\PrivateSteps can't be created from its name, because its constructor is not public; "
                    . 'pass an object, such as new PrivateSteps(...)',
            ],
            'enum' => [
                EnumSteps::class,
                "include(): Tests\Scenarios\Shared\EnumSteps can't be created from its name; pass a class with a public constructor, or an object",
            ],
            'another enum' => [OnFail::class, 'include(): VoltTest\OnFail must implement VoltTest\SharedSteps'],
        ];
    }

    #[DataProvider('badClasses')]
    public function testAClassThatCannotBeIncludedIsRefused(string|SharedSteps $steps, string $message): void
    {
        foreach (self::scenarios() as $case => [$scenario]) {
            $this->assertSame($message, self::refusal(static fn () => $scenario(static fn (Steps $s) => self::include($s, $steps, 'Auth'))), $case);
        }
    }

    public function testAClassThatIncludesItselfIsRefused(): void
    {
        $class = IncludingSteps::class;
        $shared = 'VoltTest\SharedSteps@anonymous';
        $through = new IncludingSteps(self::shared(static fn (Steps $s) => $s->include(IncludingSteps::class, prefix: 'In')));
        $includes = [
            // Directly, by name and as another object of the class.
            [IncludingSteps::class, "{$class} > {$class}"],
            [new IncludingSteps(new IncludingSteps(new LoginSteps())), "{$class} > {$class}"],
            [$through, "{$class} > {$shared} > {$class}"],
            // The chain starts at the class that repeats.
            [new class ($through) implements SharedSteps {
                public function __construct(private readonly SharedSteps $next)
                {
                }

                public function steps(Steps $s): void
                {
                    $s->include($this->next);
                }
            }, "{$class} > {$shared} > {$class}"],
        ];

        foreach ($includes as $i => [$steps, $chain]) {
            foreach (['at the top' => false, 'in a step group' => true] as $where => $inGroup) {
                $this->assertSame(
                    "scenario 'S': include() of {$class} inside itself: {$chain}",
                    self::refusal(static fn () => self::inline(static function (Steps $s) use ($steps, $inGroup): void {
                        $inGroup ? $s->repeat('Group', 'true', 2, static fn (Steps $g) => $g->include($steps)) : $s->include($steps);
                    })),
                    "{$i}, {$where}"
                );
            }
        }
    }

    public function testAFailedIncludeCanBeRepeated(): void
    {
        $attempts = 0;
        $shared = self::shared(static function (Steps $s) use (&$attempts): void {
            if (++$attempts === 1) {
                throw new \DomainException('not ready');
            }
            $s->step('Login')->get('/login');
        });
        $test = self::inline(function (Steps $s) use ($shared): void {
            try {
                $s->include($shared, prefix: 'Auth');
                $this->fail('The first include() worked');
            } catch (\Exception $e) {
                $this->assertSame('not ready', $e->getMessage());
            }
            $s->include($shared, prefix: 'Auth');
        });

        $this->assertSame(2, $attempts);
        $this->assertSame(['Auth: Login'], self::names($test));
    }

    public function testAnAnonymousClassIsNamedWithoutItsPath(): void
    {
        $label = 'VoltTest\SharedSteps@anonymous';
        $inner = new class () implements SharedSteps {
            public function steps(Steps $s): void
            {
                $s->step('Login')->get('/login');
            }
        };
        $loop = new class () implements SharedSteps {
            public function steps(Steps $s): void
            {
                $s->include($this);
            }
        };
        $needsArgument = new class (1) implements SharedSteps {
            public function __construct(public readonly int $count)
            {
            }

            public function steps(Steps $s): void
            {
            }
        };

        // Two classes with the same label.
        $this->assertSame(
            ['Out: In: Login'],
            self::names(self::inline(static fn (Steps $s) => $s->include(
                self::shared(static fn (Steps $out) => $out->include($inner, prefix: 'In')),
                prefix: 'Out'
            )))
        );
        foreach ([
            "scenario 'S': include() of {$label} inside itself: {$label} > {$label}" => static fn (Steps $s) => $s->include($loop),
            "scenario 'S': step name 'Login' is already used; " . self::UNIQUE . ". {$label} adds it; pass a different prefix: to include()"
                => static function (Steps $s) use ($inner): void {
                    $s->include($inner);
                    $s->include($inner);
                },
            "include(): {$label} can't be created from its name, because its constructor needs \$count; pass an object, such as new SharedSteps@anonymous(...)"
                => static fn (Steps $s) => $s->include($needsArgument::class),
            "include(): class 'App\Shop@anonymous' was not found; pass a class name such as LoginSteps::class, and check that Composer can load it"
                => static fn (Steps $s) => self::include($s, "App\Shop@anonymous\0" . __FILE__ . ':1$0', null),
        ] as $message => $add) {
            $this->assertSame($message, self::refusal(static fn () => self::inline($add)));
        }
    }

    public function testIncludeAfterTheGroupHasEndedCreatesNothing(): void
    {
        $counts = new class () implements SharedSteps {
            public static int $created = 0;

            public static int $asked = 0;

            public function __construct()
            {
                self::$created++;
            }

            public function steps(Steps $s): void
            {
                self::$asked++;
                $s->step('Late')->get('/');
            }
        };
        $test = self::inline(function (Steps $s) use ($counts): void {
            /** @var \ArrayObject<int, Steps> $kept */
            $kept = new \ArrayObject();
            $s->repeat('Group', 'true', 2, static function (Steps $group) use ($kept): void {
                $kept[] = $group;
                $group->step('A')->get('/');
            });
            // The class name creates the class, and a bad prefix is only looked at after the group.
            foreach ([[$counts::class, 'Auth'], [$counts, null], [$counts, ' ']] as [$steps, $prefix]) {
                $this->assertSame(
                    "scenario 'S', step group 'Group': the closure given to repeat() has ended; add every step inside it",
                    self::refusal(static fn () => $kept[0]?->include($steps, prefix: $prefix))
                );
            }
        });

        $this->assertSame([1, 0], [$counts::$created, $counts::$asked]);
        $this->assertSame(['Group > A'], self::names($test));
    }

    public function testAnIncludedGroupIsRefusedInASetupScenario(): void
    {
        foreach (['run_once' => 'runOnce', 'teardown' => 'teardown'] as $kind => $method) {
            $test = self::test();
            $test->scenario('Load')->step('Home')->get('/');
            $test->scenario('S')->{$method}()->steps(static fn (Steps $s) => $s->include(LoginSteps::class, prefix: 'Auth'));

            $this->assertSame(
                "scenario 'S', step group 'Auth: Wait': a step group does not apply to a {$kind} scenario, which does not take loops yet",
                self::refusal(static fn () => $test->toArray())
            );
        }
    }

    // --- multipart files ---

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProviderExternal(ScenarioClassFilesTest::class, 'runs')]
    public function testFilesOfSharedStepsAreReadFromTheirOwnFolder(\Closure $start): void
    {
        $project = self::project();
        $this->assertTrue(chdir($project));
        // This file stands in for the upload: only the folder of the class has it.
        $file = basename(__FILE__);
        $here = self::shared(static function (Steps $s) use ($file): void {
            $s->step('Send')->post('/multipart')->multipart(files: ['doc' => $file]);
            $s->repeat('Until sent', 'true', 2, static fn (Steps $g) => $g->step('Send in group')->post('/multipart')->multipart(files: ['doc' => './' . $file]));
        });
        $one = self::shared(static fn (Steps $s) => $s->step('One')->post('/multipart')->multipart(files: ['doc' => $file]));
        // For the scenario's own steps: 'composer.json' for the inline one, 'avatar.txt' for the class.
        foreach (['an inline scenario' => 'composer.json', 'a scenario class' => 'avatar.txt'] as $kind => $own) {
            $upload = static fn (Steps $s, string $name) => $s->step($name)->post('/multipart')->multipart(files: ['doc' => $own]);
            $test = self::scenarios()[$kind][0](static function (Steps $s) use ($upload, $here, $one): void {
                $upload($s, 'Before');
                $s->include(LoginSteps::class, prefix: 'Auth');
                $s->include($here, prefix: 'Here');
                $s->repeat('Mixed', 'true', 2, static function (Steps $group) use ($upload, $one): void {
                    $group->include($one);
                    $upload($group, 'Own');
                });
                $upload($s, 'After');
            });
            $typed = [
                'Before' => $own,
                'Auth: Login' => 'proof.txt',
                'Here: Send' => $file,
                'Here: Until sent > Here: Send in group' => './' . $file,
                'Mixed > One' => $file,
                'Mixed > Own' => $own,
                'After' => $own,
            ];
            $array = $test->toArray();
            $json = $test->toJson();
            $this->assertSame($typed, self::uploads($json), $kind);

            $definition = $start($test);

            $cloud = self::processManager($test)->wasProcessStarted() === false;
            $at = static fn (string $folder): string => $cloud ? "tests/{$folder}/" : self::folder($folder) . '/';
            $ownPath = $kind === 'a scenario class' ? $at('Scenarios') . $own : $own;
            $this->assertSame([
                'Before' => $ownPath,
                'Auth: Login' => $at('Scenarios/Shared') . 'proof.txt',
                'Here: Send' => $at('Units') . $file,
                'Here: Until sent > Here: Send in group' => $at('Units') . './' . $file,
                'Mixed > One' => $at('Units') . $file,
                'Mixed > Own' => $ownPath,
                'After' => $ownPath,
            ], self::uploads($definition), $kind);
            if ($cloud) {
                $this->assertStringNotContainsString(self::asJson($project), $definition);
            }
            $this->assertEquals($array, $test->toArray());
            $this->assertSame($json, $test->toJson());
        }
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProviderExternal(ScenarioClassFilesTest::class, 'runs')]
    public function testASharedClassWithoutAFileUsesTheCurrentDirectory(\Closure $start): void
    {
        $shared = eval('return new class () implements \VoltTest\SharedSteps {
            public function steps(\VoltTest\Steps $s): void
            {
                $s->step("Send")->post("/multipart")->multipart(files: ["doc" => "avatar.txt"]);
            }
        };');
        $this->assertInstanceOf(SharedSteps::class, $shared);

        foreach (self::scenarios() as $kind => [$scenario]) {
            // The folder of the scenario class has an avatar.txt.
            $test = $scenario(static fn (Steps $s) => $s->include($shared));

            $this->assertSame(
                "scenario 'S', step 'Send': multipart file 'doc' not found: 'avatar.txt'; a relative path is read from the current directory",
                self::refusal(static fn () => $start($test)),
                $kind
            );
            file_put_contents('avatar.txt', 'here');
            $this->assertSame(['Send' => 'avatar.txt'], self::uploads($start($test)), $kind);
            unlink('avatar.txt');
        }
    }

    /**
     * @param \Closure(\Closure(Steps): mixed): VoltTest $scenario
     */
    #[DataProvider('scenarios')]
    public function testASharedClassOutsideTheCurrentDirectoryIsRefusedForCloud(\Closure $scenario): void
    {
        $test = $scenario(static fn (Steps $s) => $s->include(LoginSteps::class, prefix: 'Auth'));
        $folder = self::folder('Scenarios/Shared');

        $this->assertStringStartsWith(
            "scenario 'S', step 'Auth: Login': multipart file 'proof' ('proof.txt') is in '{$folder}', "
                . "which is not in or below the current directory '{$this->dir}'. ",
            self::refusal(static fn () => $test->cloud(apiKey: 'vt_test'))
        );
        $this->assertTrue($test->run()->passed());
    }

    /**
     * @param \Closure(\Closure(Steps): mixed): VoltTest $scenario
     */
    #[DataProvider('scenarios')]
    public function testACloudTestOfASharedClassFromTheRootFolderIsRefused(\Closure $scenario): void
    {
        for ($root = __DIR__; dirname($root) !== $root; $root = dirname($root));
        $this->assertTrue(chdir($root));
        $test = $scenario(static fn (Steps $s) => $s->include(LoginSteps::class, prefix: 'Auth'));

        $this->assertSame(
            "scenario 'S', step 'Auth: Login': PHP runs in the root folder '{$root}', so the stored cloud test would hold the whole path "
                . "of multipart file 'proof' on this machine; start PHP in your project's folder, or call chdir() first",
            self::refusal(static fn () => $test->cloud(apiKey: 'vt_test'))
        );
        $this->assertTrue($test->run()->passed());
    }

    public function testASharedClassInAnArchiveIsRefused(): void
    {
        foreach (['class', 'inline'] as $includedBy) {
            // In another process, as for a scenario class in an archive.
            $process = new Process([
                PHP_BINARY, '-d', 'phar.readonly=0', self::project() . '/tests/fixtures/phar-upload.php',
                self::project() . '/vendor/autoload.php', $this->dir . "/{$includedBy}.phar", $includedBy,
            ]);
            $process->run();

            $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            $printed = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($printed);
            $folder = $printed['folder'] ?? null;
            $this->assertIsString($folder);
            $this->assertStringStartsWith('phar://', $folder);
            $message = ConfigException::class . ": scenario 'Up', step 'Auth: Send': multipart file 'doc' ('avatar.txt') can't be read from '{$folder}', "
                . 'the folder of its class, because the engine only reads files on disk; pass the absolute path of one';
            $this->assertSame(['folder' => $folder, 'file_exists' => true, 'run' => $message, 'cloud' => $message], $printed, $includedBy);
        }
    }

    public function testARefusedGroupLeavesNoFolderBehind(): void
    {
        file_put_contents('proof.txt', 'inline');
        $test = self::inline(function (Steps $s): void {
            try {
                $s->repeat('Group', 'true', 2, static function (Steps $group): void {
                    $group->include(self::shared(static fn (Steps $in) => $in->step('A')->post('/multipart')->multipart(files: ['doc' => 'proof.txt'])));

                    throw new \DomainException('refused');
                });
                $this->fail('The group was added');
            } catch (\Exception $e) {
                $this->assertSame('refused', $e->getMessage());
            }
            $s->step('A')->post('/multipart')->multipart(files: ['doc' => 'proof.txt']);
        });
        $test->run();

        $this->assertSame(['A' => 'proof.txt'], self::uploads(self::processManager($test)->getWrittenInput()));
    }

    // --- secrets ---

    /**
     * @param \Closure(): mixed $build
     * @param non-empty-string $message
     */
    #[DataProviderExternal(SecretBuilds::class, 'shared')]
    public function testAThrowInSharedStepsShowsNoSecret(\Closure $build, string $message): void
    {
        $thrown = $this->assertThrowsWithoutShowing(SecretBuilds::SECRET, $build);

        $this->assertStringStartsWith($message, $thrown->getMessage());
    }

    // --- helpers ---

    private static function test(): VoltTest
    {
        $test = VoltTest::create('T')->target('https://shop.example.com');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, new TestableProcessManager());

        return $test;
    }

    /**
     * A test with the inline scenario 'S'.
     *
     * @param \Closure(Steps): mixed $steps
     */
    private static function inline(\Closure $steps): VoltTest
    {
        return self::scenarios()['an inline scenario'][0]($steps);
    }

    /**
     * Shared steps that the closure adds. Its file is this one, and every call gives the same class.
     *
     * @param \Closure(Steps): mixed $steps
     */
    private static function shared(\Closure $steps): SharedSteps
    {
        return new class ($steps) implements SharedSteps {
            /**
             * @param \Closure(Steps): mixed $steps
             */
            public function __construct(private readonly \Closure $steps)
            {
            }

            public function steps(Steps $s): void
            {
                ($this->steps)($s);
            }
        };
    }

    /**
     * include() with a string its type does not allow.
     */
    private static function include(Steps $s, string|SharedSteps $steps, ?string $prefix): void
    {
        // @phpstan-ignore argument.type
        $s->include($steps, prefix: $prefix);
    }

    private static function processManager(VoltTest $test): TestableProcessManager
    {
        $processManager = (new \ReflectionProperty(VoltTest::class, 'processManager'))->getValue($test);
        self::assertInstanceOf(TestableProcessManager::class, $processManager);

        return $processManager;
    }

    /**
     * The name of the first step or step group $add adds, or the class and message of what it throws.
     *
     * @param \Closure(Steps): mixed $add
     *
     * @return string|array{class-string<\Throwable>, string}
     */
    private static function firstName(\Closure $add): string|array
    {
        $scenario = new ScenarioBuilder('S');

        try {
            $scenario->steps($add);
        } catch (ConfigException|InvalidStepException $e) {
            return [$e::class, $e->getMessage()];
        }
        // Not from JSON, which can't hold a name that is not UTF-8.
        $steps = $scenario->toArray()['steps'];
        self::assertIsArray($steps);
        self::assertIsArray($steps[0] ?? null);
        self::assertIsString($steps[0]['name'] ?? null);

        return $steps[0]['name'];
    }

    /**
     * The steps of the only scenario in $json, by name, and by 'GROUP > NAME' in a step group.
     *
     * @return array<string, array<array-key, mixed>>
     */
    private static function steps(string $json): array
    {
        $definition = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($definition);
        self::assertSame('2.0', $definition['schema_version'] ?? null);
        self::assertIsArray($definition['scenarios'] ?? null);
        self::assertCount(1, $definition['scenarios']);
        self::assertIsArray($definition['scenarios'][0] ?? null);
        self::assertIsArray($definition['scenarios'][0]['steps'] ?? null);
        $steps = [];
        foreach ($definition['scenarios'][0]['steps'] as $entry) {
            self::assertIsArray($entry);
            $group = isset($entry['steps']) && is_string($entry['name'] ?? null) ? $entry['name'] . ' > ' : '';
            $inner = $entry['steps'] ?? [$entry];
            self::assertIsArray($inner);
            foreach ($inner as $step) {
                self::assertIsArray($step);
                self::assertIsString($step['name'] ?? null);
                $steps[$group . $step['name']] = $step;
            }
        }

        return $steps;
    }

    /**
     * @return list<string>
     */
    private static function names(VoltTest $test): array
    {
        return array_keys(self::steps($test->toJson()));
    }

    /**
     * The path of the one multipart file of each step that has one, by name as steps() gives it.
     *
     * @return array<string, mixed>
     */
    private static function uploads(string $json): array
    {
        $paths = [];
        foreach (self::steps($json) as $name => $step) {
            self::assertIsArray($step['request'] ?? null);
            $files = $step['request']['files'] ?? null;
            if (is_array($files)) {
                self::assertCount(1, $files);
                $file = reset($files);
                self::assertIsArray($file);
                $paths[$name] = $file['path'] ?? null;
            }
        }

        return $paths;
    }

    private static function project(): string
    {
        $path = realpath(dirname(__DIR__, 2));
        self::assertIsString($path);

        return $path;
    }

    /**
     * The real path of a folder in tests.
     */
    private static function folder(string $folder): string
    {
        $path = realpath(self::project() . '/tests/' . $folder);
        self::assertIsString($path);

        return $path;
    }

    /**
     * $value as it is written in a definition, without the quotes.
     */
    private static function asJson(string $value): string
    {
        return trim(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"');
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
}
