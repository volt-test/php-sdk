<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\OnFail;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\Steps;
use VoltTest\VoltTest;

/**
 * Steps::repeat(): what a step group writes, the uses the SDK refuses before the engine would, and
 * that every check of a scenario's steps covers the steps inside a group.
 */
class StepGroupsTest extends TestCase
{
    // In no message: an expression is never repeated.
    private const SENTINEL = 'zzSENTINELexpression';

    private const URL = 'https://example.com/';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- what is written ---

    public function testAGroupIsWrittenInOrderWithOnlyItsNameRepeatAndSteps(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->steps(function (Steps $s): void {
            $s->step('Before')->get(self::URL);
            $s->repeat('Poll', until: 'state == "ready"', max: 20, steps: function (Steps $group): void {
                $group->step('Order')->get(self::URL . 'order')->extractJson('state', 'status')->skipIf('a')->thinkTime('1s');
                $group->step('Events')->get(self::URL . 'events')->assert('status == 200', 'ok', OnFail::Fail);
            });
            $s->step('After')->get(self::URL);
        });

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $steps = self::steps($array);
        $this->assertSame(['Before', 'Poll', 'After'], array_column($steps, 'name'));
        $this->assertSame([
            'name' => 'Poll',
            'repeat' => ['until' => 'state == "ready"', 'max' => 20],
            'steps' => [
                (new Step('Order'))->get(self::URL . 'order')->extractJson('state', 'status')->skipIf('a')->thinkTime('1s')->toArray(),
                (new Step('Events'))->get(self::URL . 'events')->assert('status == 200', 'ok', OnFail::Fail)->toArray(),
            ],
        ], $steps[1]);
    }

    public function testAScenarioTakesSeveralGroupsAndCanHoldNothingElse(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->steps(function (Steps $s): void {
            // A group name that PHP turns into an int as an array key, and one that is falsy.
            $s->repeat('1', 'a', 1, fn (Steps $group) => $group->step('2')->get(self::URL));
            $s->repeat('0', 'b', 1000, fn (Steps $group) => $group->step('3')->get(self::URL));
        });

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $steps = self::steps($array);
        $this->assertSame(['1', '0'], array_column($steps, 'name'));
        $this->assertSame([['until' => 'a', 'max' => 1], ['until' => 'b', 'max' => 1000]], array_column($steps, 'repeat'));
        $this->assertSame([['2'], ['3']], array_map(self::innerNames(...), $steps));
    }

    public function testAStepAddedToTheScenarioFromInsideAGroupComesAfterTheGroup(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $scenario->step('Before')->get(self::URL);
        $scenario->steps(function (Steps $s) use ($scenario): void {
            $s->repeat('Poll', 'a', 2, function (Steps $group) use ($s, $scenario): void {
                $group->step('A')->get(self::URL);
                $s->step('Outer')->get(self::URL);
                $scenario->step('Outer 2')->get(self::URL);
                $group->step('B')->get(self::URL);
            });
        });
        $scenario->step('After')->get(self::URL);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $steps = self::steps($array);
        $this->assertSame(['Before', 'Poll', 'Outer', 'Outer 2', 'After'], array_column($steps, 'name'));
        $this->assertSame(['A', 'B'], self::innerNames($steps[1]));
    }

    // --- until and max ---

    public function testUntilIsWrittenByteForByte(): void
    {
        foreach (['len(ids) == 0', "  status == 200\t\n", 'state == "é日本" && text == "${id}"', 'a // b', '0'] as $until) {
            $test = VoltTest::create('T');
            $test->scenario('S')->steps(fn (Steps $s) => $s->repeat('Poll', $until, 2, fn (Steps $group) => $group->step('A')->get(self::URL)));

            $array = $test->toArray();

            $this->assertSame('2.0', $array['schema_version']);
            $this->assertSame(['until' => $until, 'max' => 2], self::steps($array)[0]['repeat'] ?? null);
        }
    }

    /**
     * @return array<string, array{string, int, string}>
     */
    public static function badRepeats(): array
    {
        $range = 'repeat() max must be from 1 to 1000, got ';

        return [
            'empty until' => ['', 2, 'repeat() until must not be blank'],
            'blank until' => ["\u{A0}\t", 2, 'repeat() until must not be blank'],
            'until with a NUL' => [self::SENTINEL . "\0", 2, 'repeat() until must not contain NUL'],
            'until not UTF-8' => [self::SENTINEL . "\xff", 2, 'repeat() until must be valid UTF-8'],
            'until as a reference' => [
                ' ${' . self::SENTINEL . '} == 1',
                2,
                "repeat() until must not start with '\${'; an expression reads a variable by its name alone, without \${...}",
            ],
            'max 0' => [self::SENTINEL, 0, $range . '0'],
            'max -1' => [self::SENTINEL, -1, $range . '-1'],
            'max 1001' => [self::SENTINEL, 1001, $range . '1001'],
            'both, where until comes first' => [' ', 0, 'repeat() until must not be blank'],
        ];
    }

    #[DataProvider('badRepeats')]
    public function testUntilAndMaxFollowTheRulesOfStepRepeatWithTheSameText(string $until, int $max, string $message): void
    {
        $this->assertRefusedBeforeTheClosure('Poll', $until, $max, "scenario 'S', step group 'Poll': " . $message);

        try {
            (new Step('A'))->repeat($until, $max);
            $this->fail('Step::repeat() accepted it');
        } catch (ConfigException $e) {
            $this->assertSame("step 'A': " . $message, $e->getMessage());
        }
    }

    // --- names ---

    /**
     * @return array<string, array{string, string}>
     */
    public static function badNames(): array
    {
        $blank = "scenario 'S': repeat() name is blank; pass a name for the step group";

        return [
            'empty' => ['', $blank],
            'blank' => ["\u{A0}\t\u{2003}", $blank],
            'not UTF-8' => ["a\xff", "scenario 'S': repeat() name must be valid UTF-8"],
            'a step' => ['Step', "scenario 'S': step group name 'Step' is already used; step names must be unique within a scenario"],
            'a step that looks like a number' => ['7', "scenario 'S': step group name '7' is already used; step names must be unique within a scenario"],
            'a step group' => ['Group', "scenario 'S': step group name 'Group' is already used; step names must be unique within a scenario"],
            'a step inside a step group' => ['Inner', "scenario 'S': step group name 'Inner' is already used; step names must be unique within a scenario"],
        ];
    }

    #[DataProvider('badNames')]
    public function testABadGroupNameIsRefusedBeforeTheClosureRuns(string $name, string $message): void
    {
        $this->assertRefusedBeforeTheClosure($name, 'a', 2, $message);
    }

    /**
     * @return array<string, array{string, \Closure(Steps): mixed}>
     */
    public static function usedStepNames(): array
    {
        $inGroup = static fn (string ...$names): \Closure => static fn (Steps $s) => $s->repeat('New', 'a', 2, function (Steps $group) use ($names): void {
            foreach ($names as $name) {
                $group->step($name)->get(self::URL);
            }
        });

        return [
            'a step named as a group' => ['Group', static fn (Steps $s) => $s->step('Group')],
            'a step named as a step inside a group' => ['Inner', static fn (Steps $s) => $s->step('Inner')],
            'an inner step named as an earlier step' => ['Step', $inGroup('Step')],
            'an inner step named as an earlier step that looks like a number' => ['7', $inGroup('7')],
            'an inner step named as its own group' => ['New', $inGroup('New')],
            'an inner step named as another group' => ['Group', $inGroup('Fine', 'Group')],
            'an inner step named as a step of another group' => ['Inner', $inGroup('Inner', 'Fine')],
            'two inner steps' => ['Twice', $inGroup('Twice', 'Fine', 'Twice')],
        ];
    }

    /**
     * @param \Closure(Steps): mixed $add
     */
    #[DataProvider('usedStepNames')]
    public function testAStepNameUsedAnywhereInTheScenarioIsRefusedAndChangesNothing(string $name, \Closure $add): void
    {
        [$test, $scenario] = self::testWithAGroup();
        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $before = $test->toJson();

        try {
            $scenario->steps($add);
            $this->fail('accepted');
        } catch (ConfigException $e) {
            $this->assertSame("scenario 'S': step name '{$name}' is already used; step names must be unique within a scenario", $e->getMessage());
        }

        $this->assertSame($before, $test->toJson());
    }

    public function testNamesOfAnotherScenarioCanBeUsedAgain(): void
    {
        [$test] = self::testWithAGroup();
        $test->scenario('Other')->steps(fn (Steps $s) => $s->repeat('Group', 'a', 2, fn (Steps $group) => $group->step('Inner')->get(self::URL)));

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['Inner'], self::innerNames(self::steps($array, 1)[0]));
    }

    // --- refused while the group is added ---

    /**
     * @return array<string, array{\Closure(Steps, Steps): mixed, class-string<\Throwable>, string}>
     */
    public static function refusedClosures(): array
    {
        $empty = "scenario 'S', step group 'Poll': repeat() needs at least one step; add it to the Steps its closure gets";
        $nested = "scenario 'S', step group 'Poll': repeat() cannot be used inside a step group, which only holds steps";

        return [
            'no step' => [static fn () => null, ConfigException::class, $empty],
            'a step added to the scenario only' => [static fn (Steps $group, Steps $s) => $s->step('A')->get(self::URL), ConfigException::class, $empty],
            'a generator, whose body never runs' => [static function (Steps $group): \Generator {
                yield $group->step('A')->get(self::URL);
            }, ConfigException::class, $empty],
            'a group inside the group' => [static function (Steps $group): void {
                $group->step('A')->get(self::URL);
                $group->repeat('B', 'a', 2, static fn (Steps $inner) => $inner->step('Deep')->get(self::URL));
            }, ConfigException::class, $nested],
            'a bad group inside the group' => [static fn (Steps $group) => $group->repeat('', '', 0, static fn () => null), ConfigException::class, $nested],
            'an exception of its own' => [static function (Steps $group, Steps $s): void {
                $group->step('A')->get(self::URL);
                $s->step('B')->get(self::URL);

                throw new \RuntimeException('mine');
            }, \RuntimeException::class, 'mine'],
            'an error of its own' => [static function (Steps $group, Steps $s): void {
                $s->step('B')->get(self::URL);

                throw new \Error('mine');
            }, \Error::class, 'mine'],
            'a group of the scenario inside the group' => [static function (Steps $group, Steps $s): void {
                $group->step('A')->get(self::URL);
                $s->repeat('B', 'a', 2, static fn (Steps $other) => $other->step('Deep')->get(self::URL));
            }, ConfigException::class, $nested],
        ];
    }

    /**
     * @param \Closure(Steps, Steps): mixed $build gets the group's Steps, then the scenario's
     * @param class-string<\Throwable> $class
     */
    #[DataProvider('refusedClosures')]
    public function testARefusedGroupLeavesTheScenarioAsItWasAndOnlyItsOwnNamesFree(\Closure $build, string $class, string $message): void
    {
        [$test, $scenario] = self::testWithAGroup();
        $before = $test->toJson();

        $scenario->steps(function (Steps $s) use ($build, $class, $message): void {
            try {
                $s->repeat('Poll', 'a', 2, static fn (Steps $group) => $build($group, $s));
                $this->fail('accepted');
            } catch (\Throwable $e) {
                $this->assertSame([$class, $message], [$e::class, $e->getMessage()]);
            }
        });

        $this->assertSame($before, $test->toJson());
        foreach (['7', 'Step', 'Group', 'Inner', 'Last'] as $name) {
            $this->assertStringContainsString("'{$name}' is already used", self::refusal(static fn () => $scenario->step($name), $name)->getMessage());
        }
        $scenario->steps(fn (Steps $s) => $s->repeat('Poll', 'a', 2, function (Steps $group): void {
            foreach (['A', 'B', 'Deep'] as $name) {
                $group->step($name)->get(self::URL);
            }
        }));
        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['7', 'Step', 'Group', 'Last', 'Poll'], array_column(self::steps($array), 'name'));
        $this->assertSame(['A', 'B', 'Deep'], self::innerNames(self::steps($array)[4]));
    }

    public function testAClosureThatCatchesARefusalKeepsItsOtherSteps(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->steps(function (Steps $s): void {
            $s->repeat('Poll', 'a', 2, function (Steps $group) use ($s): void {
                $group->step('A')->get(self::URL);
                // The closure of a refused inner group never runs, so it can't add to this one.
                foreach ([
                    static fn () => $group->step('A'),
                    static fn () => $group->repeat('X', 'a', 2, static fn (Steps $x) => $x->step('Y')->get(self::URL)),
                    static fn () => $s->repeat('X', 'a', 2, static fn () => $group->step('Y')->get(self::URL)),
                ] as $refused) {
                    try {
                        $refused();
                        $this->fail('accepted');
                    } catch (ConfigException) {
                    }
                }
                $group->step('X')->get(self::URL);
            });
            $s->step('Y')->get(self::URL);
        });

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['Poll', 'Y'], array_column(self::steps($array), 'name'));
        $this->assertSame(['A', 'X'], self::innerNames(self::steps($array)[0]));
    }

    public function testTheStepsOfAGroupTakeNoStepOnceItsClosureHasEnded(): void
    {
        foreach (['added' => true, 'refused' => false] as $case => $accepted) {
            $test = VoltTest::create('T');
            $scenario = $test->scenario('S');
            /** @var \ArrayObject<int, Steps> $kept */
            $kept = new \ArrayObject();

            try {
                $scenario->steps(fn (Steps $s) => $s->repeat('Poll', 'a', 2, function (Steps $group) use ($kept, $accepted): void {
                    $kept[] = $group;
                    $group->step('A')->get(self::URL);
                    if (! $accepted) {
                        throw new \RuntimeException('mine');
                    }
                }));
                $this->assertTrue($accepted);
            } catch (\RuntimeException) {
                $this->assertFalse($accepted);
            }
            $this->assertCount(1, $kept);

            foreach ([
                static fn () => $kept[0]?->step('Late'),
                static fn () => $kept[0]?->repeat('Late', 'a', 2, static fn () => null),
                // While another group is open too.
                static fn () => $scenario->steps(static fn (Steps $s) => $s->repeat('Late', 'a', 2, static fn () => $kept[0]?->step('B'))),
            ] as $late) {
                $e = self::refusal($late, $case);
                $this->assertSame("scenario 'S', step group 'Poll': the closure given to repeat() has ended; add every step inside it", $e->getMessage());
            }

            $scenario->step('Late')->get(self::URL);
            $array = $test->toArray();
            $this->assertSame('2.0', $array['schema_version']);
            $this->assertSame($accepted ? ['Poll', 'Late'] : ['Late'], array_column(self::steps($array), 'name'), $case);
        }
    }

    // --- refused when the test is built ---

    /**
     * @return array<string, array{\Closure(Step): Step, string, string, bool}>
     */
    public static function refusedInnerSteps(): array
    {
        $rows = [];
        foreach ([
            'once_per_vu' => static fn (Step $step): Step => $step->oncePerVu(),
            'repeat' => static fn (Step $step): Step => $step->repeat(self::SENTINEL, 2),
            'foreach' => static fn (Step $step): Step => $step->forEach('id', '${ids}'),
        ] as $key => $set) {
            foreach (['First', 'Middle', 'Last'] as $position) {
                foreach (['inside' => true, 'after' => false] as $when => $inside) {
                    $rows["{$key} on {$position}, {$when} the closure"] = [$set, $key, $position, $inside];
                }
            }
        }

        return $rows;
    }

    /**
     * @param \Closure(Step): Step $set
     */
    #[DataProvider('refusedInnerSteps')]
    public function testAStepInAGroupTakesNoLoopAndNoOncePerVu(\Closure $set, string $key, string $position, bool $inside): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $steps = self::addAround($scenario, static function (Step $step, string $name) use ($set, $position, $inside): void {
            if ($inside && $name === $position) {
                $set($step);
            }
        });
        if (! $inside) {
            $set($steps[$position]);
        }

        $this->assertRefusedByEveryBuild(
            $test,
            "scenario 'S', step '{$position}': {$key} does not apply to a step inside step group 'Poll'; leave it out, or move the step out of the group"
        );
    }

    /**
     * @return array<string, array{\Closure(ScenarioBuilder): mixed, bool, string}>
     */
    public static function setupScenarios(): array
    {
        $rows = [];
        foreach ([
            'run_once' => static fn (ScenarioBuilder $s): ScenarioBuilder => $s->runOnce(),
            'teardown' => static fn (ScenarioBuilder $s): ScenarioBuilder => $s->teardown(),
        ] as $kind => $set) {
            foreach (['before' => true, 'after' => false] as $when => $before) {
                $rows["{$kind}, set {$when} the group"] = [$set, $before, $kind];
            }
        }

        return $rows;
    }

    /**
     * @param \Closure(ScenarioBuilder): mixed $set
     */
    #[DataProvider('setupScenarios')]
    public function testARunOnceOrTeardownScenarioTakesNoGroup(\Closure $set, bool $before, string $kind): void
    {
        foreach ([null, 'once_per_vu inside the group'] as $also) {
            $test = VoltTest::create('T');
            $test->scenario('Load')->step('A')->get(self::URL);
            $scenario = $test->scenario('S');
            if ($before) {
                $set($scenario);
            }
            $steps = self::addAround($scenario);
            if ($also !== null) {
                $steps['First']->oncePerVu();
            }
            if (! $before) {
                $set($scenario);
            }

            $this->assertRefusedByEveryBuild(
                $test,
                "scenario 'S', step group 'Poll': a step group does not apply to a {$kind} scenario, which does not take loops yet"
            );
        }
    }

    // --- each check of a scenario's steps covers the steps inside a group ---

    /**
     * Steps by position: around a group of three, and inside it.
     *
     * @return array<string, array{string}>
     */
    public static function positions(): array
    {
        return ['before the group' => ['Before'], ...self::innerPositions(), 'after the group' => ['After']];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function innerPositions(): array
    {
        return ['first in the group' => ['First'], 'middle of the group' => ['Middle'], 'last in the group' => ['Last']];
    }

    #[DataProvider('positions')]
    public function testARelativeUrlWithoutATargetIsRefused(string $position): void
    {
        $test = VoltTest::create('T');
        self::addAround($test->scenario('S'))[$position]->get('/path');

        $this->assertRefusedByEveryBuild(
            $test,
            "scenario 'S', step '{$position}': the URL '/path' is a path, so set the base URL with target() first, "
                . "such as \$test->target('https://api.example.com'), or use an absolute URL"
        );

        $this->assertSame('2.0', $test->target('https://api.example.com')->toArray()['schema_version']);
    }

    #[DataProvider('positions')]
    public function testClearCookiesUnderCookiesFalseIsRefused(string $position): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S')->cookies(false);
        self::addAround($scenario)[$position]->clearCookies();

        $this->assertRefusedByEveryBuild(
            $test,
            "scenario 'S', step '{$position}': clearCookies() has no effect when the scenario has cookies(false), "
                . 'which keeps no cookies from responses; remove one of them'
        );
    }

    #[DataProvider('positions')]
    public function testAMissingMultipartFileIsRefusedAtRunAndCloud(string $position): void
    {
        $path = sys_get_temp_dir() . '/volt-test-missing-' . bin2hex(random_bytes(6)) . '.pdf';
        $test = VoltTest::create('T');
        self::addAround($test->scenario('S'))[$position]->post(self::URL)->multipart(files: ['doc' => $path]);
        $processManager = self::fakeEngine($test);

        $this->assertSame('2.0', $test->toArray()['schema_version'], 'toArray() does not look at the file');
        foreach (['run' => static fn () => $test->run(), 'cloud' => static fn () => $test->cloud(apiKey: 'vt_test')] as $method => $start) {
            $e = self::refusal($start, $method);
            $this->assertStringStartsWith("scenario 'S', step '{$position}': multipart file 'doc' not found: '{$path}'", $e->getMessage());
        }
        $this->assertFalse($processManager->wasProcessStarted());
    }

    #[DataProvider('positions')]
    public function testAForEachVarThatAStepExtractsIsRefused(string $position): void
    {
        foreach (['Before', 'After'] as $loop) {
            $test = VoltTest::create('T');
            $steps = self::addAround($test->scenario('S'));
            $steps[$position]->extractHeader('id', 'X-Id');
            $steps[$loop]->forEach('id', '${ids}');

            $this->assertRefusedByEveryBuild(
                $test,
                "scenario 'S', step '{$loop}': forEach() var \"id\" is extracted by a step of this scenario; use another name"
            );
        }
    }

    public function testAForEachVarInVarsIsRefusedWithTheNameOfTheStepAfterAGroup(): void
    {
        foreach (['the test\'s' => true, 'this scenario\'s' => false] as $owner => $onTest) {
            $test = VoltTest::create('T');
            $scenario = $test->scenario('S');
            ($onTest ? $test : $scenario)->vars(['id' => 'x']);
            self::addAround($scenario)['After']->forEach('id', '${ids}');

            $this->assertRefusedByEveryBuild($test, "scenario 'S', step 'After': forEach() var \"id\" is in {$owner} vars(); use another name");
        }
    }

    public function testALoopAfterAGroupIsRefusedWithItsOwnName(): void
    {
        // Two steps, so the group moves the later ones by more than one place.
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $scenario->steps(function (Steps $s): void {
            $s->repeat('Poll', 'a', 2, function (Steps $group): void {
                $group->step('A')->get(self::URL);
                $group->step('B')->get(self::URL);
            });
            $s->step('1')->get(self::URL)->forEach('id', '${ids}');
        });

        $scenario->vars(['id' => 'x']);

        $this->assertRefusedByEveryBuild($test, "scenario 'S', step '1': forEach() var \"id\" is in this scenario's vars(); use another name");
    }

    public function testOncePerVuOnEveryStepOutsideAGroupIsAccepted(): void
    {
        foreach ([['A'], ['A', 'B']] as $names) {
            $test = VoltTest::create('T');
            $scenario = $test->scenario('S');
            $scenario->step('Login')->get(self::URL)->oncePerVu();
            $scenario->steps(fn (Steps $s) => $s->repeat('Poll', 'a', 2, function (Steps $group) use ($names): void {
                foreach ($names as $name) {
                    $group->step($name)->get(self::URL);
                }
            }));
            $scenario->step('Profile')->get(self::URL)->oncePerVu();

            $array = $test->toArray();

            $this->assertSame('2.0', $array['schema_version']);
            $this->assertSame(['Login', 'Poll', 'Profile'], array_column(self::steps($array), 'name'));
        }
    }

    #[DataProvider('innerPositions')]
    public function testDiscardBodyAndBinaryResponseAreRefusedOnAStepThatReadsTheBody(string $position): void
    {
        foreach ([
            'discardBody() cannot be combined with checks[0] (a json check), which reads the response body; remove one of them' => static fn (Step $step): Step => $step->discardBody(),
            'binaryResponse() cannot be combined with checks[0] (a json check), which reads the body as text; remove one of them' => static fn (Step $step): Step => $step->binaryResponse(),
        ] as $message => $set) {
            $test = VoltTest::create('T');
            $set(self::addAround($test->scenario('S'))[$position])->checkJsonExists('id');

            $this->assertRefusedByEveryBuild($test, "step '{$position}': " . $message);
        }
    }

    // --- fromJson() ---

    public function testABuiltGroupIsReadAndWrittenBackUnchanged(): void
    {
        $test = VoltTest::create('T')->vars(['currency' => 'EUR'])->cookies(['a' => 'b']);
        $scenario = $test->scenario('S');
        self::addAround($scenario, static function (Step $step, string $name): void {
            if ($name === 'Middle') {
                $step->post(self::URL)->form(['1' => 'x'])->cookies(['1' => 'x'])->checkJson('n', 2.0)->onlyIf(' a == "é" ');
            }
        });

        $json = $test->toJson();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertStringContainsString('"name": "Poll"', $json);
        $this->assertSame($json, VoltTest::fromJson($json)->toJson());
    }

    public function testAJsonBodyInABuiltGroupKeepsItsValues(): void
    {
        // As outside a group, fromJson() writes the body back on one line.
        $test = VoltTest::create('T');
        self::addAround($test->scenario('S'))['Middle']->post(self::URL)->json(['price' => 1.50, 'none' => (object) []]);
        $json = $test->toJson();

        $read = VoltTest::fromJson($json)->toJson();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertStringContainsString('"body_json": {"price":1.5,"none":{}}', $read);
        $this->assertEquals(json_decode($json, false, 512, JSON_THROW_ON_ERROR), json_decode($read, false, 512, JSON_THROW_ON_ERROR));
        $this->assertSame($read, VoltTest::fromJson($read)->toJson());
    }

    public function testAnImportedGroupIsWrittenBackAsReadEvenWhereABuiltOneIsRefused(): void
    {
        $request = '"request":{"method":"GET","url":"https://e.example/"}';
        $group = '{"name":"G","repeat":{"until":"${a}","max":5000},"steps":[{"name":"A","once_per_vu":true,"foreach":{"var":"id","in":"${ids}"},' . $request . '}]}';
        foreach (['', '"run_once":true,', '"teardown":true,'] as $kind) {
            $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"scenarios":[{"name":"S",' . $kind . '"steps":[' . $group . ']},'
                . '{"name":"Load","steps":[{"name":"A",' . $request . '}]}]}';

            $test = VoltTest::fromJson($json);

            $this->assertSame('2.0', $test->toArray()['schema_version']);
            $this->assertSame(json_decode($json, true, 512, JSON_THROW_ON_ERROR), json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR));
        }
    }

    // --- helpers ---

    /**
     * A test whose scenario S has the steps 7 and Step, a step group Group that holds Inner, and the step Last.
     *
     * @return array{VoltTest, ScenarioBuilder}
     */
    private static function testWithAGroup(): array
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $scenario->steps(static function (Steps $s): void {
            $s->step('7')->get(self::URL);
            $s->step('Step')->get(self::URL);
            $s->repeat('Group', 'a', 2, static fn (Steps $group) => $group->step('Inner')->get(self::URL));
            $s->step('Last')->get(self::URL);
        });

        return [$test, $scenario];
    }

    /**
     * Adds the step Before, the group Poll with First, Middle and Last, and the step After.
     *
     * @param (\Closure(Step, string): void)|null $inside gets each step of the group inside its closure
     *
     * @return array<string, Step> by name
     */
    private static function addAround(ScenarioBuilder $scenario, ?\Closure $inside = null): array
    {
        $steps = ['Before' => $scenario->step('Before')->get(self::URL)];
        // Not an arrow function, which would copy $steps.
        $scenario->steps(static function (Steps $s) use (&$steps, $inside): void {
            $s->repeat('Poll', self::SENTINEL, 2, static function (Steps $group) use (&$steps, $inside): void {
                foreach (['First', 'Middle', 'Last'] as $name) {
                    $steps[$name] = $group->step($name)->get(self::URL);
                    if ($inside !== null) {
                        $inside($steps[$name], $name);
                    }
                }
            });
        });
        $steps['After'] = $scenario->step('After')->get(self::URL);

        return $steps;
    }

    private function assertRefusedBeforeTheClosure(string $name, string $until, int $max, string $message): void
    {
        [$test, $scenario] = self::testWithAGroup();
        $before = $test->toJson();
        $repeat = static fn (Steps $s) => $s->repeat($name, $until, $max, static fn () => self::fail('the closure ran'));

        $e = self::refusal(static fn () => $scenario->steps($repeat), 'repeat');

        $this->assertInstanceOf(ConfigException::class, $e);
        $this->assertSame($message, $e->getMessage());
        $this->assertSame($before, $test->toJson());
        // The names are free.
        $scenario->step('A')->get(self::URL);
        $scenario->step('Poll')->get(self::URL);
        $this->assertSame('2.0', $test->toArray()['schema_version']);
    }

    private function assertRefusedByEveryBuild(VoltTest $test, string $message): void
    {
        $processManager = self::fakeEngine($test);
        foreach ([
            'toArray' => static fn (): array => $test->toArray(),
            'toJson' => static fn (): string => $test->toJson(),
            'run' => static fn (): mixed => $test->run(),
            'cloud' => static fn (): mixed => $test->cloud(apiKey: 'vt_test'),
        ] as $method => $build) {
            $e = self::refusal($build, $method);
            $this->assertInstanceOf(ConfigException::class, $e, $method . '()');
            $this->assertSame($message, $e->getMessage(), $method . '()');
        }
        $this->assertFalse($processManager->wasProcessStarted());
    }

    /**
     * @param \Closure(): mixed $call
     */
    private static function refusal(\Closure $call, string $what): VoltTestException
    {
        try {
            $call();
        } catch (VoltTestException $e) {
            return $e;
        }
        self::fail($what . '() accepted it');
    }

    private static function fakeEngine(VoltTest $test): TestableProcessManager
    {
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        return $processManager;
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return list<array<array-key, mixed>>
     */
    private static function steps(array $definition, int $scenario = 0): array
    {
        $scenarios = $definition['scenarios'] ?? null;
        self::assertIsArray($scenarios);
        self::assertIsArray($scenarios[$scenario] ?? null);

        return self::stepsOf($scenarios[$scenario]);
    }

    /**
     * @param array<array-key, mixed> $group
     *
     * @return list<mixed>
     */
    private static function innerNames(array $group): array
    {
        self::assertSame(['name', 'repeat', 'steps'], array_keys($group));

        return array_column(self::stepsOf($group), 'name');
    }

    /**
     * @param array<array-key, mixed> $parent
     *
     * @return list<array<array-key, mixed>>
     */
    private static function stepsOf(array $parent): array
    {
        $steps = [];
        self::assertIsArray($parent['steps'] ?? null);
        foreach ($parent['steps'] as $step) {
            self::assertIsArray($step);
            $steps[] = $step;
        }

        return $steps;
    }
}
