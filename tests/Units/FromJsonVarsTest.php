<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\VoltTest;

/**
 * fromJson() and the top-level vars object; scenario vars and a JSON data_config pass through as
 * written.
 */
class FromJsonVarsTest extends TestCase
{
    private const SENTINEL = 'zzSENTINELvarvalue';

    private const SCENARIOS = '"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testTopLevelVarsAreReadAndWrittenBack(): void
    {
        $json = self::definition('{"currency":"EUR","api-version":"${v|default:\"2\"}","0":"x","Env":"y","empty":""}');

        $test = VoltTest::fromJson($json);
        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals(
            (object) ['currency' => 'EUR', 'api-version' => '${v|default:"2"}', '0' => 'x', 'Env' => 'y', 'empty' => ''],
            $array['vars']
        );
        $this->assertSame(
            json_decode($json, true, 512, JSON_THROW_ON_ERROR),
            json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testANumericNameAloneStaysAnObject(): void
    {
        $test = VoltTest::fromJson(self::definition('{"0":"a"}'));

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertStringContainsString('"vars":{"0":"a"}', (string) json_encode($test->toArray()));
    }

    public function testEmptyVarsObjectIsNotSet(): void
    {
        $array = VoltTest::fromJson(self::definition('{}'))->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertArrayNotHasKey('vars', $array);
    }

    public function testALaterVarsCallReplacesTheImportedVars(): void
    {
        $test = VoltTest::fromJson(self::definition('{"a":"1"}'));

        $this->assertArrayNotHasKey('vars', $test->vars([])->toArray());
        $array = $test->vars(['b' => '2'])->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['b' => '2'], $array['vars']);
    }

    public function testImportedVarsReachTheRunPayload(): void
    {
        $test = VoltTest::fromJson(self::definition('{"token":"${env.TOKEN}"}'));
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        $test->run();

        $payload = json_decode($processManager->getWrittenInput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame(['token' => '${env.TOKEN}'], $payload['vars']);
    }

    public function testScenarioVarsAndAJsonDataConfigPassThroughAsWritten(): void
    {
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","scenarios":[{"name":"S",'
            . '"vars":{"currency":"CHF","0":"zero","equals":"1.50","body_json":"b"},'
            . '"data_config":{"data_source":"users.json","data_format":"json","mode":"unique"},"steps":['
            . '{"name":"A","request":{"method":"GET","url":"https://e.example/?c=${currency}&u=${email}"}}]},'
            . '{"name":"Empty","vars":{},"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}';

        $test = VoltTest::fromJson($json);

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        // Decoded as objects, so {} and [] stay apart.
        $this->assertEquals(
            json_decode($json, false, 512, JSON_THROW_ON_ERROR),
            json_decode($test->toJson(), false, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testAVarNamedBodyJsonIsKeptBesideARealBodyJson(): void
    {
        // The step's body is kept as its text, which makes fromJson() read the whole document twice.
        $test = VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":1,"vars":{"body_json":"top"},"scenarios":[{"name":"S",'
            . '"vars":{"body_json":"own"},"steps":[{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"json","body_json":{"n":1.50}}}]}]}');

        $text = $test->toJson();

        $this->assertStringContainsString('"body_json": {"n":1.50}', $text);
        $array = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($array);
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['body_json' => 'top'], $array['vars']);
        $this->assertIsArray($array['scenarios']);
        $this->assertIsArray($array['scenarios'][0]);
        $this->assertSame(['body_json' => 'own'], $array['scenarios'][0]['vars']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusedVars(): array
    {
        return [
            'null' => ['null', 'fromJson(): vars must be an object of variable names to values, got null'],
            'a list' => ['["a"]', 'fromJson(): vars must be an object of variable names to values, got array'],
            'an empty list' => ['[]', 'fromJson(): vars must be an object of variable names to values, got array'],
            'a string' => ['"a=1"', 'fromJson(): vars must be an object of variable names to values, got string'],
            'a number' => ['1', 'fromJson(): vars must be an object of variable names to values, got int'],
            'false' => ['false', 'fromJson(): vars must be an object of variable names to values, got bool'],
            'a null value' => ['{"a":null}', "fromJson(): vars value of 'a' must be a string, got null"],
            'a number value' => ['{"a":1}', "fromJson(): vars value of 'a' must be a string, got int"],
            'a float value' => ['{"a":1.5}', "fromJson(): vars value of 'a' must be a string, got float"],
            'a bool value' => ['{"a":true}', "fromJson(): vars value of 'a' must be a string, got bool"],
            'an object value' => ['{"a":{}}', "fromJson(): vars value of 'a' must be a string, got stdClass"],
            'a list value' => ['{"a":["x"]}', "fromJson(): vars value of 'a' must be a string, got array"],
            'a dot in a name' => [
                '{"env.TOKEN":"x"}',
                'fromJson(): vars name "env.TOKEN" is not a variable name; use ASCII letters, digits, \'_\' and \'-\' only',
            ],
            'an empty name' => ['{"":"x"}', 'fromJson(): vars name "" is not a variable name; use ASCII letters, digits, \'_\' and \'-\' only'],
            'a trailing newline in a name' => [
                '{"a\n":"x"}',
                'fromJson(): vars name "a\n" is not a variable name; use ASCII letters, digits, \'_\' and \'-\' only',
            ],
            'env' => ['{"env":"x"}', "fromJson(): vars name 'env' is reserved for the \${env.NAME} and \${fake.NAME} built-ins; use another name"],
            'fake' => ['{"fake":"x"}', "fromJson(): vars name 'fake' is reserved for the \${env.NAME} and \${fake.NAME} built-ins; use another name"],
        ];
    }

    #[DataProvider('refusedVars')]
    public function testBadVarsAreRefused(string $vars, string $message): void
    {
        try {
            VoltTest::fromJson(self::definition($vars));
            $this->fail('the vars were read');
        } catch (ConfigException $e) {
            $this->assertSame($message, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function repeatedVars(): array
    {
        return [
            // The definition format merges the two objects key by key; json_decode() keeps only the last.
            'two objects' => ['"vars":{"a":"1"},"vars":{"b":"2"}'],
            'the second empty' => ['"vars":{"a":"1"},"vars":{}'],
            'the second escaped' => ['"vars":{"a":"1"},"v\u0061rs":{"b":"2"}'],
            'the first escaped' => ['"\u0076ars":{"a":"1"},"vars":{"b":"2"}'],
        ];
    }

    #[DataProvider('repeatedVars')]
    public function testRepeatedTopLevelVarsAreRefused(string $members): void
    {
        try {
            VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":1,' . $members . ',' . self::SCENARIOS . '}');
            $this->fail('the vars were read');
        } catch (ConfigException $e) {
            $this->assertSame("fromJson(): the top-level key 'vars' appears more than once; keep one vars object", $e->getMessage());
        }
    }

    public function testANameRepeatedInsideVarsKeepsItsLastValue(): void
    {
        // Only a repeated vars object is refused: for a repeated name the definition format also keeps the last value.
        $array = VoltTest::fromJson(self::definition('{"a":"1","a":"2"}'))->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['a' => '2'], $array['vars']);
    }

    public function testVarsKeysInsideAScenarioAreNotARepeatedTopLevelVars(): void
    {
        $step = '{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"json",'
            . '"body_json":{"vars":{"x":1},"vars":{"y":2}}}}';
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"vars":{"a":"1"},'
            . '"scenarios":[{"name":"S","vars":{"s":"1"},"steps":[' . $step . ']}]}';

        $array = VoltTest::fromJson($json)->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['a' => '1'], $array['vars']);
    }

    public function testRepeatedScenarioVarsAreRefused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): the key 'vars' appears more than once in scenarios[0]; keep one");

        VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":1,"scenarios":[{"name":"S","vars":{"a":"1"},"vars":{"b":"2"},'
            . '"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function caseVariants(): array
    {
        return [
            'Vars' => ['"Vars":{"a":"1"}'],
            'VARS' => ['"VARS":{"a":"1"}'],
            'beside vars' => ['"vars":{"a":"1"},"Vars":{"a":"2"}'],
        ];
    }

    #[DataProvider('caseVariants')]
    public function testACaseVariantIsRefusedAsAnUnsupportedKey(string $members): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessageMatches("/^fromJson\(\) does not support the top-level key '(Vars|VARS)' yet$/");

        VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":1,' . $members . ',' . self::SCENARIOS . '}');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function valuesNotEchoed(): array
    {
        return [
            'a list value' => ['{"token":["' . self::SENTINEL . '"]}'],
            'an object value' => ['{"token":{"a":"' . self::SENTINEL . '"}}'],
            'a reserved name' => ['{"env":"' . self::SENTINEL . '"}'],
            'a bad name after it' => ['{"token":"' . self::SENTINEL . '","a b":"' . self::SENTINEL . '"}'],
            'vars itself' => ['"' . self::SENTINEL . '"'],
            'a list of vars' => ['["' . self::SENTINEL . '"]'],
        ];
    }

    #[DataProvider('valuesNotEchoed')]
    public function testMessagesAndTracesNeverHoldAVarsValue(string $vars): void
    {
        $this->assertRefusedWithoutTheValue(self::definition($vars), 'fromJson(): vars ');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function otherRefusals(): array
    {
        return [
            'description' => ['"description":1', 'description'],
            'duration' => ['"duration":5', 'duration'],
            'http_timeout' => ['"http_timeout":true', 'http_timeout'],
            'repeated vars' => ['"vars":{"b":"' . self::SENTINEL . '"}', "'vars' appears more than once"],
        ];
    }

    /**
     * The helpers that read the other top-level keys get them without the vars, so a refusal there
     * never has a var's value in its trace.
     */
    #[DataProvider('otherRefusals')]
    public function testAnotherRefusalNeverHoldsTheVarsInItsTrace(string $member, string $message): void
    {
        $this->assertRefusedWithoutTheValue(
            '{"schema_version":"2.0","name":"T","virtual_users":1,"vars":{"token":"' . self::SENTINEL . '"},' . $member . ',' . self::SCENARIOS . '}',
            $message
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badScenarioVars(): array
    {
        return [
            'null' => ['{"token":"' . self::SENTINEL . '","body_json":"' . self::SENTINEL . '","b":null}', 'scenarios[0].vars.b must not be null'],
            'a float' => ['{"body_json":31337.5}', 'the number at scenarios[0].vars.body_json yet'],
            'body_json inside a var' => [
                '{"a":{"body_json":"' . self::SENTINEL . '"}}',
                'scenarios[0].vars.a.body_json must be a JSON object or array, got string',
            ],
            'body_json inside a list of vars' => [
                '[{"body_json":"' . self::SENTINEL . '"}]',
                'scenarios[0].vars[0].body_json must be a JSON object or array, got string',
            ],
        ];
    }

    /**
     * Scenario vars are kept as written, a var named body_json included; what fromJson() can't
     * keep is refused by path, without a value.
     */
    #[DataProvider('badScenarioVars')]
    public function testScenarioVarsMessagesNeverHoldAValue(string $vars, string $message): void
    {
        try {
            VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":1,"scenarios":[{"name":"S","vars":' . $vars
                . ',"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}');
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertStringNotContainsString(self::SENTINEL, $e->getMessage());
            $this->assertStringNotContainsString('31337', $e->getMessage());
        }
    }

    private function assertRefusedWithoutTheValue(string $json, string $message): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            VoltTest::fromJson($json);
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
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
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    /**
     * A definition text with $vars, written as given, as the top-level vars.
     */
    private static function definition(string $vars): string
    {
        return '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","vars":' . $vars . ',' . self::SCENARIOS . '}';
    }
}
