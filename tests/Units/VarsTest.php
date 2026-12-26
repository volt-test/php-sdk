<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\ScenarioBuilder;
use VoltTest\VoltTest;

/**
 * vars() on the test and on a scenario.
 */
class VarsTest extends TestCase
{
    private const SENTINEL = 'zzSENTINELvarvalue';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testVarsAreWrittenAtTheTestAndScenarioLevels(): void
    {
        $test = self::test()->vars(['currency' => 'EUR', 'api-version' => '2', 'who' => '${email|lower} ${env.WHO}', 'empty' => '']);
        $test->scenario('S')->vars(['currency' => 'CHF', '_region' => "eu\n"])->step('A')->get('https://example.com/');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals(
            (object) ['currency' => 'EUR', 'api-version' => '2', 'who' => '${email|lower} ${env.WHO}', 'empty' => ''],
            $array['vars']
        );
        $this->assertEquals((object) ['currency' => 'CHF', '_region' => "eu\n"], self::firstScenario($array)['vars']);
    }

    public function testVarsComeRightAfterCookiesAtBothLevels(): void
    {
        $test = self::test()->vars(['a' => '1'])->cookies(['b' => '2']);
        $test->scenario('S')->vars(['c' => '3'])->cookies(['d' => '4'])->step('A')->get('https://example.com/');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $keys = array_keys($array);
        $this->assertSame(['cookies', 'vars', 'scenarios'], array_slice($keys, (int) array_search('cookies', $keys, true)));
        $this->assertSame(['name', 'description', 'steps', 'cookies', 'vars'], array_keys(self::firstScenario($array)));
    }

    public function testVarsReturnTheirObject(): void
    {
        $test = self::test();
        $scenario = $test->scenario('S');

        $this->assertSame($test, $test->vars(['a' => '1']));
        $this->assertSame($scenario, $scenario->vars(['a' => '1']));
        $scenario->step('A')->get('https://example.com/');
        $this->assertSame('2.0', $test->toArray()['schema_version']);
    }

    /**
     * @return array<string, array{callable(VoltTest, ScenarioBuilder, array<array-key, mixed>): mixed, callable(array<array-key, mixed>): mixed}>
     */
    public static function levels(): array
    {
        return [
            'test' => [
                static fn (VoltTest $t, ScenarioBuilder $s, array $vars): VoltTest => $t->vars($vars),
                static fn (array $a): mixed => $a['vars'] ?? null,
            ],
            'scenario' => [
                static fn (VoltTest $t, ScenarioBuilder $s, array $vars): ScenarioBuilder => $s->vars($vars),
                static fn (array $a): mixed => self::firstScenario($a)['vars'] ?? null,
            ],
        ];
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testANumericNameIsWrittenAsAnObjectKey(callable $set, callable $read): void
    {
        [$test, $scenario] = self::parts();
        $set($test, $scenario, ['0' => 'a']);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['0' => 'a'], $read($array));
        $this->assertStringContainsString('"vars":{"0":"a"}', (string) json_encode($array));
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testAnEmptyArrayWritesNothingAndClearsEarlierVars(callable $set, callable $read): void
    {
        [$test, $scenario] = self::parts();
        $set($test, $scenario, []);
        $this->assertStringNotContainsString('vars', $test->toJson());

        $set($test, $scenario, ['a' => '1']);
        $this->assertEquals((object) ['a' => '1'], $read($test->toArray()));
        $set($test, $scenario, []);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertNull($read($array));
        $this->assertStringNotContainsString('vars', $test->toJson());
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testALaterCallReplacesEveryEarlierVar(callable $set, callable $read): void
    {
        [$test, $scenario] = self::parts();
        $set($test, $scenario, ['a' => '1', 'b' => '2']);
        $set($test, $scenario, ['c' => '3']);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['c' => '3'], $read($array));
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testEveryAllowedNameIsWrittenAsGiven(callable $set, callable $read): void
    {
        // env and fake are reserved in this case only, and other built-ins' names are allowed.
        $names = ['a', 'Z', '_', '-', '0', '007', '-1', 'a-b_C9', 'Env', 'ENV', 'Fake', 'environment', 'env-1', 'uuid', 'body_json'];
        $vars = array_combine($names, array_map(static fn (string $name): string => 'value of ' . $name, $names));
        [$test, $scenario] = self::parts();
        $set($test, $scenario, $vars);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) $vars, $read($array));
        $this->assertSame($test->toJson(), VoltTest::fromJson($test->toJson())->toJson());
    }

    /**
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function badVars(): array
    {
        $rule = ' is not a variable name; use ASCII letters, digits, \'_\' and \'-\' only';
        $reserved = "' is reserved for the \${env.NAME} and \${fake.NAME} built-ins; use another name";

        return [
            'an empty name' => [['' => 'x'], 'vars() name ""' . $rule],
            'a space in the name' => [['a b' => 'x'], 'vars() name "a b"' . $rule],
            'a dot in the name' => [['env.TOKEN' => 'x'], 'vars() name "env.TOKEN"' . $rule],
            'a reference as the name' => [['${a}' => 'x'], 'vars() name "${a}"' . $rule],
            'a trailing newline in the name' => [["a\n" => 'x'], 'vars() name "a\n"' . $rule],
            'a trailing newline after a reserved name' => [["env\n" => 'x'], 'vars() name "env\n"' . $rule],
            'a NUL in the name' => [["a\0" => 'x'], 'vars() name "a\u0000"' . $rule],
            'a non-ASCII letter' => [['é' => 'x'], 'vars() name "é"' . $rule],
            'a non-ASCII digit' => [['٣' => 'x'], 'vars() name "٣"' . $rule],
            'env' => [['env' => 'x'], "vars() name 'env" . $reserved],
            'fake' => [['fake' => 'x'], "vars() name 'fake" . $reserved],
            'an int value' => [['a' => 1], "vars() value of 'a' must be a string, got int"],
            'a float value' => [['a' => 1.5], "vars() value of 'a' must be a string, got float"],
            'a bool value' => [['a' => true], "vars() value of 'a' must be a string, got bool"],
            'a null value' => [['a' => null], "vars() value of 'a' must be a string, got null"],
            'an array value' => [['a' => ['x']], "vars() value of 'a' must be a string, got array"],
            'a second value' => [['a' => 'x', '1' => 2], "vars() value of '1' must be a string, got int"],
        ];
    }

    /**
     * @param array<array-key, mixed> $vars
     */
    #[DataProvider('badVars')]
    public function testTestVarsAreRefused(array $vars, string $message): void
    {
        try {
            self::test()->vars($vars);
            $this->fail('the vars were accepted');
        } catch (ConfigException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /**
     * @param array<array-key, mixed> $vars
     */
    #[DataProvider('badVars')]
    public function testScenarioVarsAreRefusedNamingTheScenario(array $vars, string $message): void
    {
        try {
            self::test()->scenario('S')->vars($vars);
            $this->fail('the vars were accepted');
        } catch (ConfigException $e) {
            $this->assertSame("scenario 'S': " . $message, $e->getMessage());
        }
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testARefusedCallKeepsTheEarlierVars(callable $set, callable $read): void
    {
        [$test, $scenario] = self::parts();
        $set($test, $scenario, ['a' => '1']);

        try {
            $set($test, $scenario, ['b' => '2', 'env' => '3']);
            $this->fail('the vars were accepted');
        } catch (ConfigException) {
        }

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['a' => '1'], $read($array));
    }

    /**
     * @return array<string, array{array<array-key, mixed>}>
     */
    public static function valuesNotEchoed(): array
    {
        return [
            'an array value' => [['token' => [self::SENTINEL]]],
            'an object value' => [['token' => (object) ['a' => self::SENTINEL]]],
            'a bad name' => [['a b' => self::SENTINEL]],
            'a reserved name' => [['env' => self::SENTINEL]],
            'a bad name after it' => [['token' => self::SENTINEL, 'a b' => self::SENTINEL]],
        ];
    }

    /**
     * @param array<array-key, mixed> $vars
     */
    #[DataProvider('valuesNotEchoed')]
    public function testMessagesAndTracesNeverHoldAVarsValue(array $vars): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ([
                static fn () => self::test()->vars($vars),
                static fn () => self::test()->scenario('S')->vars($vars),
            ] as $call) {
                try {
                    $call();
                    $this->fail('the vars were accepted');
                } catch (ConfigException $e) {
                    $this->assertStringContainsString('vars()', $e->getMessage());
                    $arguments = '';
                    for ($error = $e; $error !== null; $error = $error->getPrevious()) {
                        $this->assertStringNotContainsString(self::SENTINEL, $error->getMessage() . $error->getTraceAsString());
                        foreach ($error->getTrace() as $frame) {
                            if (! str_starts_with($frame['class'] ?? '', 'Tests\\') && ! str_starts_with($frame['class'] ?? '', 'PHPUnit\\')) {
                                $arguments .= print_r($frame['args'] ?? [], true);
                            }
                        }
                    }
                    $this->assertStringNotContainsString(self::SENTINEL, $arguments);
                    $this->assertStringContainsString('SensitiveParameterValue', $arguments, 'The trace has no arguments to check');
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    public function testTheRunPayloadHasTheVarsAtBothLevels(): void
    {
        $test = self::test()->vars(['t' => '1']);
        $test->scenario('S')->vars(['s' => '${t}'])->step('A')->get('https://example.com/?s=${s}');
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        $test->run();

        $payload = json_decode($processManager->getWrittenInput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame(['t' => '1'], $payload['vars']);
        $this->assertSame(['s' => '${t}'], self::firstScenario($payload)['vars']);
    }

    private static function test(): VoltTest
    {
        return VoltTest::create('T');
    }

    /**
     * A test with one scenario that has a step.
     *
     * @return array{VoltTest, ScenarioBuilder}
     */
    private static function parts(): array
    {
        $test = self::test();
        $scenario = $test->scenario('S');
        $scenario->step('A')->get('https://example.com/');

        return [$test, $scenario];
    }

    /**
     * @param array<array-key, mixed> $definition
     *
     * @return array<array-key, mixed>
     */
    private static function firstScenario(array $definition): array
    {
        self::assertIsArray($definition['scenarios']);
        self::assertIsArray($definition['scenarios'][0]);

        return $definition['scenarios'][0];
    }
}
