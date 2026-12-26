<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\OnFail;
use VoltTest\Pick;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * Step::skipIf(), onlyIf(), repeat(), forEach() and assert(): what they write, and the uses the SDK
 * refuses before the engine would.
 */
class ConditionsLoopsTest extends TestCase
{
    // In no message: an expression is never repeated.
    private const SENTINEL = 'zzSENTINELexpression';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- what is written ---

    public function testTheKeysComeAfterClearCookies(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $scenario->step('A')->skipIf('len(ids) == 0')->repeat(until: 'state == "ready"', max: 20)->get('https://example.com/')->clearCookies();
        $scenario->step('B')->onlyIf('total > 0')->forEach('id', in: '${ids}')->get('https://example.com/${id}')->clearCookies();

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $a = self::step($array, 0);
        $this->assertSame(['name', 'request', 'clear_cookies', 'skip_if', 'repeat'], array_keys($a));
        $this->assertSame('len(ids) == 0', $a['skip_if']);
        $this->assertSame(['until' => 'state == "ready"', 'max' => 20], $a['repeat']);
        $b = self::step($array, 1);
        $this->assertSame(['name', 'request', 'clear_cookies', 'only_if', 'foreach'], array_keys($b));
        $this->assertSame('total > 0', $b['only_if']);
        $this->assertSame(['var' => 'id', 'in' => '${ids}'], $b['foreach']);
    }

    public function testNoKeyIsWrittenWhenUnset(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('A')->get('https://example.com/');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['name', 'request'], array_keys(self::step($array, 0)));
    }

    public function testTheMethodsReturnTheStep(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $step = $scenario->step('A')->get('https://example.com/');
        $this->assertSame($step, $step->skipIf('a'));
        $this->assertSame($step, $step->repeat('a', 1));
        $this->assertSame($step, $step->assert('a', 'n'));
        $step = $scenario->step('B')->get('https://example.com/');
        $this->assertSame($step, $step->onlyIf('a'));
        $this->assertSame($step, $step->forEach('id', '${ids}'));
        $this->assertSame('2.0', $test->toArray()['schema_version']);
    }

    public function testALaterCallOfTheSameMethodReplacesTheEarlierOne(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $scenario->step('A')->get('https://example.com/')->skipIf('a')->repeat('a', 1)->skipIf('b')->repeat('b', 2);
        $scenario->step('B')->get('https://example.com/')->onlyIf('a')->forEach('x', '${xs}')->onlyIf('b')->forEach('y', '${ys}');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['b', ['until' => 'b', 'max' => 2]], [self::step($array, 0)['skip_if'], self::step($array, 0)['repeat']]);
        $this->assertSame(['b', ['var' => 'y', 'in' => '${ys}']], [self::step($array, 1)['only_if'], self::step($array, 1)['foreach']]);
    }

    // --- expressions ---

    /**
     * Each method that takes an expression: how it sets one on a step, how to read it back, and how its messages start.
     *
     * @return array<string, array{\Closure(Step, string): Step, list<string|int>, string}>
     */
    public static function expressionMethods(): array
    {
        return [
            'skipIf' => [static fn (Step $s, string $e): Step => $s->skipIf($e), ['skip_if'], 'skipIf() expression'],
            'onlyIf' => [static fn (Step $s, string $e): Step => $s->onlyIf($e), ['only_if'], 'onlyIf() expression'],
            'repeat' => [static fn (Step $s, string $e): Step => $s->repeat($e, 3), ['repeat', 'until'], 'repeat() until'],
            'assert' => [static fn (Step $s, string $e): Step => $s->assert($e, 'n'), ['checks', 0, 'expr'], 'assert() expr'],
        ];
    }

    /**
     * @param \Closure(Step, string): Step $set
     * @param list<string|int> $path
     */
    #[DataProvider('expressionMethods')]
    public function testAnExpressionIsWrittenByteForByte(\Closure $set, array $path): void
    {
        $expressions = [
            'len(ids) == 0', "  status == 200\t\n", "\u{00A0}total > 0\u{3000}", 'state == "ready" && name != \'é日本\'', '`raw \ text` != ""',
            'a ? {"k": [1, 2.50]} : {}', 'path matches "^/v[0-9]+/\\\\d$"', 'text == "${id}"', '$env', '{} == 1', '$ {a}', 'x + "${"', "\u{FEFF}\${a}",
            'a // a comment, which the engine refuses', 'url == "https://example.com/"', '0', "\u{200B}", "a\u{2028}b", '{"a": "</script>"}',
        ];
        foreach ($expressions as $expression) {
            $test = VoltTest::create('T');
            $set($test->scenario('S')->step('A')->get('https://example.com/'), $expression);
            $processManager = new TestableProcessManager('/never/used');
            (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);
            $test->run();

            $written = [
                'toArray()' => $test->toArray(),
                'toJson()' => json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR),
                'run()' => json_decode($processManager->getWrittenInput(), true, 512, JSON_THROW_ON_ERROR),
            ];

            foreach ($written as $where => $definition) {
                $this->assertIsArray($definition);
                $this->assertSame('2.0', $definition['schema_version']);
                $this->assertSame($expression, self::at(self::step($definition, 0), $path), $where . ' of ' . json_encode($expression));
            }
        }
    }

    /**
     * @param \Closure(Step, string): Step $set
     * @param list<string|int> $path
     */
    #[DataProvider('expressionMethods')]
    public function testABadExpressionIsRefusedWithoutRepeatingItAndChangesNothing(\Closure $set, array $path, string $what): void
    {
        $blank = 'must not be blank';
        $nul = 'must not contain NUL';
        $utf8 = 'must be valid UTF-8';
        $reference = "must not start with '\${'; an expression reads a variable by its name alone, without \${...}";
        $bad = [
            ['', $blank],
            [' ', $blank],
            ["\t\n\v\f\r\u{85}\u{A0}\u{1680}\u{2000}\u{200A}\u{2028}\u{2029}\u{202F}\u{205F}\u{3000}", $blank],
            [self::SENTINEL . "\0", $nul],
            // PHP's trim() drops a NUL, Go's TrimSpace does not.
            ["\0", $nul],
            ["\0\${" . self::SENTINEL . '}', $nul],
            ['${' . self::SENTINEL . "}\0", $nul],
            [self::SENTINEL . "\xff", $utf8],
            ["\xff\0", $utf8],
            ['${' . self::SENTINEL . '} == 1', $reference],
            ['${' . self::SENTINEL, $reference],
            ["\u{A0}\n \${" . self::SENTINEL . '}', $reference],
        ];
        foreach ($bad as [$expression, $problem]) {
            foreach ([null, 'kept == 1'] as $earlier) {
                $step = (new Step('A'))->get('https://example.com/');
                if ($earlier !== null) {
                    $set($step, $earlier);
                }
                $before = $step->toArray();

                try {
                    $set($step, $expression);
                    $this->fail('accepted: ' . json_encode($expression, JSON_INVALID_UTF8_SUBSTITUTE));
                } catch (ConfigException $e) {
                    $this->assertSame("step 'A': {$what} {$problem}", $e->getMessage());
                }
                $this->assertSame($before, $step->toArray());
            }
        }
    }

    // --- two methods on one step ---

    /**
     * @return array<string, array{\Closure(Step): Step, \Closure(Step): Step, string}>
     */
    public static function mixes(): array
    {
        $skipIf = static fn (Step $s): Step => $s->skipIf('a');
        $onlyIf = static fn (Step $s): Step => $s->onlyIf('a');
        $repeat = static fn (Step $s): Step => $s->repeat('a', 2);
        $forEach = static fn (Step $s): Step => $s->forEach('id', '${ids}');

        return [
            'skipIf then onlyIf' => [$skipIf, $onlyIf, 'onlyIf() cannot be combined with skipIf(); use one of them'],
            'onlyIf then skipIf' => [$onlyIf, $skipIf, 'skipIf() cannot be combined with onlyIf(); use one of them'],
            'repeat then forEach' => [$repeat, $forEach, 'forEach() cannot be combined with repeat(); use one of them'],
            'forEach then repeat' => [$forEach, $repeat, 'repeat() cannot be combined with forEach(); use one of them'],
        ];
    }

    /**
     * @param \Closure(Step): Step $first
     * @param \Closure(Step): Step $second
     */
    #[DataProvider('mixes')]
    public function testTheSecondOfTwoMethodsThatExcludeEachOtherIsRefusedAndChangesNothing(\Closure $first, \Closure $second, string $message): void
    {
        $step = $first((new Step('A'))->get('https://example.com/'));
        $before = $step->toArray();

        try {
            $second($step);
            $this->fail('both were accepted');
        } catch (ConfigException $e) {
            $this->assertSame("step 'A': " . $message, $e->getMessage());
        }

        $this->assertSame($before, $step->toArray());
        $this->assertSame($before, $first($step)->toArray(), 'the first method can still be called');
    }

    public function testAConditionGoesWithALoopAndOncePerVu(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $scenario->step('A')->get('https://example.com/')->oncePerVu()->skipIf('a')->forEach('id', '${ids}');
        $scenario->step('B')->get('https://example.com/')->onlyIf('a')->repeat('b', 2);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['name', 'request', 'once_per_vu', 'skip_if', 'foreach'], array_keys(self::step($array, 0)));
        $this->assertSame(['name', 'request', 'only_if', 'repeat'], array_keys(self::step($array, 1)));
    }

    // --- repeat() ---

    public function testRepeatTakesFrom1To1000(): void
    {
        foreach ([1, 2, 999, 1000] as $max) {
            $test = VoltTest::create('T');
            $test->scenario('S')->step('A')->get('https://example.com/')->repeat('a', $max);
            $array = $test->toArray();
            $this->assertSame('2.0', $array['schema_version']);
            $this->assertSame(['until' => 'a', 'max' => $max], self::step($array, 0)['repeat']);
        }
        foreach ([0, 1001, -1, PHP_INT_MIN, PHP_INT_MAX] as $max) {
            $step = (new Step('A'))->get('https://example.com/')->repeat('kept', 5);

            try {
                $step->repeat(self::SENTINEL, $max);
                $this->fail("max {$max} was accepted");
            } catch (ConfigException $e) {
                $this->assertSame("step 'A': repeat() max must be from 1 to 1000, got {$max}", $e->getMessage());
            }
            $this->assertSame(['until' => 'kept', 'max' => 5], $step->toArray()['repeat']);
        }
    }

    // --- forEach() ---

    public function testForEachWritesEveryAllowedVarAndInAsGiven(): void
    {
        // 'id' with '${ID}': names are case-sensitive.
        foreach (['id', '_', 'ID_2', '_1', 'Env', 'ENV', 'fakes', 'env_1', 'status', 'body', 'uuid', str_repeat('a', 300)] as $var) {
            foreach (['${ids}', '${ID}', '${-}', '${0}', '${a-b_C9}', '${Fake}', '${expr}', '${env-1}'] as $in) {
                $test = VoltTest::create('T');
                $test->scenario('S')->step('A')->get('https://example.com/')->forEach($var, in: $in);

                $array = $test->toArray();

                $this->assertSame('2.0', $array['schema_version']);
                $this->assertSame(['var' => $var, 'in' => $in], self::step($array, 0)['foreach']);
            }
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function badForEach(): array
    {
        $rule = ' is not a name an expression can read; use ASCII letters, digits and \'_\', not starting with a digit';
        $builtIn = "' is reserved for the \${env.NAME} and \${fake.NAME} built-ins; use another name";
        $in = "in must be exactly one \${name} reference to a list, such as '\${ids}'";
        $reserved = "', which is reserved for the \${env.NAME} and \${fake.NAME} built-ins and is never a list";

        return [
            'empty var' => ['', '${ids}', 'var ""' . $rule],
            'blank var' => [' ', '${ids}', 'var " "' . $rule],
            'var starting with a digit' => ['1id', '${ids}', 'var "1id"' . $rule],
            'var with a dash' => ['product-id', '${ids}', 'var "product-id"' . $rule],
            'var with a dot' => ['env.ID', '${ids}', 'var "env.ID"' . $rule],
            'var as a reference' => ['${id}', '${ids}', 'var "${id}"' . $rule],
            'var with a trailing newline' => ["id\n", '${ids}', 'var "id\n"' . $rule],
            'reserved var with a trailing newline' => ["env\n", '${ids}', 'var "env\n"' . $rule],
            'var with a NUL' => ["id\0", '${ids}', 'var "id\u0000"' . $rule],
            'non-ASCII var' => ['é', '${ids}', 'var "é"' . $rule],
            'non-ASCII digit in var' => ['id٣', '${ids}', 'var "id٣"' . $rule],
            'invalid UTF-8 var' => ["id\xff", '${ids}', "var \"id\u{FFFD}\"" . $rule],
            'env as var' => ['env', '${ids}', "var 'env" . $builtIn],
            'fake as var' => ['fake', '${ids}', "var 'fake" . $builtIn],
            'empty in' => ['id', '', $in],
            'in without the reference' => ['id', self::SENTINEL, $in],
            'in with text around it' => ['id', ' ${' . self::SENTINEL . '}', $in],
            'in with a trailing newline' => ['id', '${' . self::SENTINEL . "}\n", $in],
            'two references in in' => ['id', '${a}${' . self::SENTINEL . '}', $in],
            'in with a filter' => ['id', '${' . self::SENTINEL . '|lower}', $in],
            'in with an expression' => ['id', '${expr: ' . self::SENTINEL . '}', $in],
            'in with a built-in' => ['id', '${env.' . self::SENTINEL . '}', $in],
            'in with an index' => ['id', '${' . self::SENTINEL . '[0]}', $in],
            'in with no name' => ['id', '${}', $in],
            'in with a space in the name' => ['id', '${ ' . self::SENTINEL . '}', $in],
            'in with a non-ASCII name' => ['id', '${é' . self::SENTINEL . '}', $in],
            'in with invalid UTF-8' => ['id', '${' . self::SENTINEL . "\xff}", $in],
            'env as in' => ['id', '${env}', "in reads 'env" . $reserved],
            'fake as in' => ['id', '${fake}', "in reads 'fake" . $reserved],
            'in reading var' => ['id', '${id}', "in reads 'id', the variable var sets; use another name for var"],
        ];
    }

    #[DataProvider('badForEach')]
    public function testForEachRefusesABadVarOrInAndChangesNothing(string $var, string $in, string $message): void
    {
        $step = (new Step('A'))->get('https://example.com/')->forEach('kept', '${list}');

        try {
            $step->forEach($var, in: $in);
            $this->fail('accepted');
        } catch (ConfigException $e) {
            $this->assertSame("step 'A': forEach() " . $message, $e->getMessage());
        }

        $this->assertSame(['var' => 'kept', 'in' => '${list}'], $step->toArray()['foreach']);
    }

    // --- rules that need the scenario or the test ---

    /**
     * @return array<string, array{\Closure(VoltTest): mixed, string}>
     */
    public static function refusedLoops(): array
    {
        $url = 'https://example.com/';
        $runOnce = 'does not apply to a run_once scenario, which does not take loops yet';
        $teardown = 'does not apply to a teardown scenario, which does not take loops yet';
        $extracted = 'forEach() var "id" is extracted by a step of this scenario; use another name';
        $scenarioVar = 'forEach() var "id" is in this scenario\'s vars(); use another name';
        $testVar = 'forEach() var "id" is in the test\'s vars(); use another name';
        $forEach = static fn (VoltTest $t): Step => $t->scenario('S')->step('A')->get($url)->forEach('id', '${ids}');

        return [
            'repeat() then runOnce()' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('A')->get($url)->repeat('a', 2);
                $s->runOnce();
            }, 'repeat ' . $runOnce],
            'runOnce() then repeat()' => [static fn (VoltTest $t) => $t->scenario('S')->runOnce()->step('A')->get($url)->repeat('a', 2), 'repeat ' . $runOnce],
            'forEach() then runOnce()' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('A')->get($url)->forEach('id', '${ids}');
                $s->runOnce();
            }, 'foreach ' . $runOnce],
            'runOnce() then forEach()' => [static fn (VoltTest $t) => $t->scenario('S')->runOnce()->step('A')->get($url)->forEach('id', '${ids}'), 'foreach ' . $runOnce],
            'repeat() then teardown()' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('A')->get($url)->repeat('a', 2);
                $s->teardown();
            }, 'repeat ' . $teardown],
            'teardown() then repeat()' => [static fn (VoltTest $t) => $t->scenario('S')->teardown()->step('A')->get($url)->repeat('a', 2), 'repeat ' . $teardown],
            'forEach() then teardown()' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('A')->get($url)->forEach('id', '${ids}');
                $s->teardown();
            }, 'foreach ' . $teardown],
            'teardown() then forEach()' => [static fn (VoltTest $t) => $t->scenario('S')->teardown()->step('A')->get($url)->forEach('id', '${ids}'), 'foreach ' . $teardown],
            'runOnce() with repeat() on a later step' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S')->runOnce();
                $s->step('Z')->get($url);
                $s->step('A')->get($url)->repeat('a', 2);
            }, 'repeat ' . $runOnce],
            'teardown() with forEach() on a later step' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S')->teardown();
                $s->step('Z')->get($url);
                $s->step('A')->get($url)->forEach('id', '${ids}');
            }, 'foreach ' . $teardown],
            'runOnce() with repeat() on an earlier step' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S')->runOnce();
                $s->step('A')->get($url)->repeat('a', 2);
                $s->step('Z')->get($url);
            }, 'repeat ' . $runOnce],
            'teardown() with forEach() on an earlier step' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S')->teardown();
                $s->step('A')->get($url)->forEach('id', '${ids}');
                $s->step('Z')->get($url);
            }, 'foreach ' . $teardown],
            'extracted by an earlier step' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('Z')->get($url)->extractHeader('id', 'X-Id');
                $s->step('A')->get($url)->forEach('id', '${ids}');
            }, $extracted],
            'extracted before another extractor' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('Z')->get($url)->extractHeader('id', 'X-Id');
                $s->step('Y')->get($url)->extractHeader('token', 'X-Token');
                $s->step('A')->get($url)->forEach('id', '${ids}');
            }, $extracted],
            'extracted by a later step' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('A')->get($url)->forEach('id', '${ids}');
                $s->step('Z')->get($url)->extractHeader('other', 'X-Other')->extractJson('id', 'id', required: true);
            }, $extracted],
            'extracted before another extractor of the same step' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('Z')->get($url)->extractHeader('id', 'X-Id')->extractHeader('token', 'X-Token');
                $s->step('A')->get($url)->forEach('id', '${ids}');
            }, $extracted],
            'extracted by the same step' => [static fn (VoltTest $t) => $forEach($t)->extractRegex('id', '([0-9]+)'), $extracted],
            'extracted, on a second loop' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('X')->get($url)->extractHeader('id', 'X-Id');
                $s->step('Z')->get($url)->forEach('ok', '${ids}');
                $s->step('A')->get($url)->forEach('id', '${ids}');
            }, $extracted],
            'a scenario var set before' => [static fn (VoltTest $t) => $t->scenario('S')->vars(['id' => 'x'])->step('A')->get($url)->forEach('id', '${ids}'), $scenarioVar],
            'a scenario var set after' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S');
                $s->step('A')->get($url)->forEach('id', '${ids}');
                $s->vars(['0' => 'x', 'id' => '']);
            }, $scenarioVar],
            'a scenario var before another' => [static fn (VoltTest $t) => $t->scenario('S')->vars(['id' => 'x', 'z' => 'y'])->step('A')->get($url)->forEach('id', '${ids}'), $scenarioVar],
            'a scenario var, on a first loop' => [static function (VoltTest $t) use ($url): void {
                $s = $t->scenario('S')->vars(['id' => 'x']);
                $s->step('A')->get($url)->forEach('id', '${ids}');
                $s->step('Z')->get($url)->forEach('ok', '${ids}');
            }, $scenarioVar],
            'a test var set before' => [static fn (VoltTest $t) => $forEach($t->vars(['id' => 'x'])), $testVar],
            'a test var set after' => [static function (VoltTest $t) use ($forEach): void {
                $forEach($t);
                $t->vars(['0' => 'x', 'id' => '']);
            }, $testVar],
            'a test var before another' => [static fn (VoltTest $t) => $forEach($t->vars(['id' => 'x', 'z' => 'y'])), $testVar],
            'a second step' => [static function (VoltTest $t) use ($url): void {
                $s = $t->vars(['id' => 'x'])->scenario('S');
                $s->step('Z')->get($url)->forEach('ok', '${ids}');
                $s->step('A')->get($url)->forEach('id', '${ids}');
            }, $testVar],
            'a first step' => [static function (VoltTest $t) use ($url): void {
                $s = $t->vars(['id' => 'x'])->scenario('S');
                $s->step('A')->get($url)->forEach('id', '${ids}');
                $s->step('Z')->get($url)->forEach('ok', '${ids}');
            }, $testVar],
            'a scenario before another' => [static function (VoltTest $t) use ($url, $forEach): void {
                $forEach($t->vars(['id' => 'x']));
                $t->scenario('S2')->step('A')->get($url);
            }, $testVar],
        ];
    }

    /**
     * @param \Closure(VoltTest): mixed $build
     */
    #[DataProvider('refusedLoops')]
    public function testALoopTheScenarioOrTestCannotHaveIsRefusedWhenTheTestIsBuilt(\Closure $build, string $message): void
    {
        $test = VoltTest::create('T');
        // A load scenario, so runOnce() or teardown() on the other is allowed.
        $test->scenario('Load')->step('A')->get('https://example.com/');
        $build($test);
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        foreach ([
            'toArray' => static fn (): array => $test->toArray(),
            'toJson' => static fn (): string => $test->toJson(),
            'run' => static fn (): mixed => $test->run(),
            'cloud' => static fn (): mixed => $test->cloud(apiKey: 'vt_test'),
        ] as $method => $call) {
            try {
                $call();
                $this->fail($method . '() accepted the test');
            } catch (ConfigException $e) {
                $this->assertSame("scenario 'S', step 'A': " . $message, $e->getMessage(), $method . '()');
            }
        }
        $this->assertFalse($processManager->wasProcessStarted());
    }

    public function testNamesOutsideTheScenarioAreNoClash(): void
    {
        $test = VoltTest::create('T')->vars(['ID' => 'x', 'ids' => 'y']);
        $other = $test->scenario('Other')->vars(['id' => 'x']);
        $other->step('A')->get('https://example.com/')->extractHeader('id', 'X-Id');
        $scenario = $test->scenario('S')->vars(['Id' => 'x']);
        $scenario->step('List')->get('https://example.com/')->extractJson('ids', 'items[*].id', pick: Pick::All);
        // Two loops may set the same name.
        $scenario->step('A')->get('https://example.com/${id}')->forEach('id', '${ids}');
        $scenario->step('B')->get('https://example.com/${id}')->forEach('id', '${ids}');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['var' => 'id', 'in' => '${ids}'], self::step($array, 2, scenario: 1)['foreach']);
    }

    public function testARunOnceOrTeardownScenarioTakesConditionsAndAsserts(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Load')->step('A')->get('https://example.com/');
        $test->scenario('Seed')->runOnce()->step('A')->get('https://example.com/')->skipIf('a')->assert('b', 'n');
        $test->scenario('Cleanup')->teardown()->step('A')->get('https://example.com/')->onlyIf('a');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame('a', self::step($array, 0, scenario: 1)['skip_if']);
        $this->assertSame('a', self::step($array, 0, scenario: 2)['only_if']);
    }

    public function testAClashWithAVarNeverShowsAVarsValue(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $value = 'zzSENTINELvarvalue';

        try {
            foreach (['test', 'scenario'] as $level) {
                $test = VoltTest::create('T');
                $scenario = $test->scenario('S');
                $scenario->step('A')->get('https://example.com/')->forEach('id', '${ids}');
                ($level === 'test' ? $test : $scenario)->vars(['id' => $value]);

                try {
                    $test->toArray();
                    $this->fail('the clash was accepted');
                } catch (ConfigException $e) {
                    $this->assertStringNotContainsString($value, $e->getMessage() . $e->getTraceAsString());
                    foreach ($e->getTrace() as $frame) {
                        if (str_starts_with($frame['class'] ?? '', 'VoltTest\\')) {
                            $this->assertStringNotContainsString($value, print_r($frame['args'] ?? [], true));
                        }
                    }
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    // --- assert() ---

    public function testAssertWritesACheckAndLeavesOutTheDefaultOnFail(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('A')->get('https://example.com/')
            ->assert('status == 200', name: 'ok')
            ->checkStatus(200)
            ->assert('duration_ms < 500', name: 'fast', onFail: OnFail::Record)
            ->assert('len(ids) > 0', name: 'has ids', onFail: OnFail::Fail)
            ->assert('body != ""', name: 'has body', onFail: OnFail::Abort);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame([
            ['type' => 'assert', 'expr' => 'status == 200', 'name' => 'ok'],
            ['type' => 'status', 'in' => [200]],
            ['type' => 'assert', 'expr' => 'duration_ms < 500', 'name' => 'fast'],
            ['type' => 'assert', 'expr' => 'len(ids) > 0', 'name' => 'has ids', 'on_fail' => 'fail'],
            ['type' => 'assert', 'expr' => 'body != ""', 'name' => 'has body', 'on_fail' => 'abort'],
        ], self::step($array, 0)['checks']);
    }

    public function testAssertTakesNoNullOnFail(): void
    {
        $step = (new Step('A'))->get('https://example.com/');

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('VoltTest\Step::assert(): Argument #3 ($onFail) must be of type VoltTest\OnFail, null given');

        // @phpstan-ignore argument.type
        $step->assert('status == 200', name: 'ok', onFail: null);
    }

    /**
     * @return array<string, array{\Closure(Step): Step, string}>
     */
    public static function badAssertNames(): array
    {
        $blank = 'assert() name is blank; pass the name the check has in the result';

        return [
            'empty' => [static fn (Step $s): Step => $s->assert(self::SENTINEL, ''), $blank],
            'blank' => [static fn (Step $s): Step => $s->assert(self::SENTINEL, "\u{A0}\t"), $blank],
            'invalid UTF-8' => [static fn (Step $s): Step => $s->assert(self::SENTINEL, "a\xff"), 'assert() name must be valid UTF-8'],
            'used by an assert' => [
                static fn (Step $s): Step => $s->assert(self::SENTINEL, 'taken'),
                'assert(): the label "taken" is already used by checks[0]; set a name: that is unique in the step',
            ],
            'the label of another check' => [
                static fn (Step $s): Step => $s->assert(self::SENTINEL, 'status in [200]'),
                'assert(): the label "status in [200]" is already used by checks[1]; set a name: that is unique in the step',
            ],
            'the label of a required extractor' => [
                static fn (Step $s): Step => $s->assert(self::SENTINEL, 'extract token'),
                'assert(): the label "extract token" is already used by extract[0]; set a name: that is unique in the step',
            ],
        ];
    }

    /**
     * @param \Closure(Step): Step $add
     */
    #[DataProvider('badAssertNames')]
    public function testAssertRefusesABadNameAndChangesNothing(\Closure $add, string $message): void
    {
        $step = (new Step('A'))->get('https://example.com/')->assert('a', 'taken')->checkStatus(200)->extractJson('token', 'token', required: true);
        $before = $step->toArray();

        try {
            $add($step);
            $this->fail('accepted');
        } catch (ConfigException $e) {
            $this->assertSame("step 'A': " . $message, $e->getMessage());
        }

        $this->assertSame($before, $step->toArray());
    }

    // --- fromJson() ---

    public function testABuiltTestIsReadAndWrittenBackUnchanged(): void
    {
        $test = VoltTest::create('T')->vars(['currency' => 'EUR']);
        $scenario = $test->scenario('S');
        $scenario->step('A')->get('https://example.com/')->skipIf(' a == "é" ')->repeat('b // c', 1000)->assert("x\t", 'n', OnFail::Fail);
        $scenario->step('B')->get('https://example.com/')->onlyIf('a < 1.50')->forEach('id', '${ids}')->assert('y', 'n');

        $json = $test->toJson();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertSame($json, VoltTest::fromJson($json)->toJson());
    }

    public function testAnImportedScenarioIsWrittenBackAsReadEvenWhereABuiltOneIsRefused(): void
    {
        $steps = '[{"name":"A","request":{"method":"GET","url":"https://e.example/"},"foreach":{"var":"id","in":"${ids}"},"skip_if":"a","only_if":"b"}]';
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"vars":{"id":"x"},"scenarios":[{"name":"S","steps":' . $steps . '}]}';

        $test = VoltTest::fromJson($json);

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertSame(json_decode($json, true, 512, JSON_THROW_ON_ERROR), json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR));

        // A scenario added to it is checked against the imported vars.
        $test->scenario('Added')->step('B')->get('https://example.com/')->forEach('id', '${ids}');
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Added', step 'B': forEach() var \"id\" is in the test's vars(); use another name");
        $test->toArray();
    }

    // --- helpers ---

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return array<array-key, mixed>
     */
    private static function step(array $definition, int $step, int $scenario = 0): array
    {
        $found = self::at($definition, ['scenarios', $scenario, 'steps', $step]);
        self::assertIsArray($found);

        return $found;
    }

    /**
     * @param list<string|int> $path
     */
    private static function at(mixed $value, array $path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value, (string) $key);
            $value = $value[$key] ?? null;
        }

        return $value;
    }
}
