<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Data\Csv;
use VoltTest\Data\Data;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\VoltTest;

/**
 * vars() and Data::json() against the contract schema. The schema is a byte-for-byte copy from
 * contract v0.11.0 (unchanged since v0.10.0, whose folder holds it); a contract bump in the SDK
 * must refresh it.
 */
class VarsDataSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract-v0.10.0/schema/test-definition.schema.json';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testVarsAndDataConfigAreTheOnlyKeysAddedAndAreSchemaKeys(): void
    {
        $plain = VoltTest::create('T');
        $plain->scenario('S')->step('A')->get('https://example.com/');
        $test = VoltTest::create('T')->vars(['currency' => 'EUR']);
        $test->scenario('S')->vars(['0' => '${currency}'])->data(Data::json('users.json'))->step('A')->get('https://example.com/');
        $before = json_decode($plain->toJson(), true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($before);
        $this->assertIsArray($after);
        $this->assertSame('2.0', $after['schema_version']);

        $this->assertSame(['vars'], array_keys(array_diff_key($after, $before)));
        $this->assertSame(
            ['data_config', 'vars'],
            array_keys(array_diff_key(self::dig($after, 'scenarios', 0), self::dig($before, 'scenarios', 0)))
        );
        foreach ([self::dig(self::schema(), 'properties', 'vars'), self::dig(self::schema(), '$defs', 'Scenario', 'properties', 'vars')] as $field) {
            $this->assertSame('object', $field['type'] ?? null);
            $this->assertSame(['type' => 'string'], $field['additionalProperties'] ?? null);
        }
        $this->assertSame('#/$defs/DataConfig', self::dig(self::schema(), '$defs', 'Scenario', 'properties', 'data_config')['$ref'] ?? null);
    }

    public function testVarsTakesExactlyTheNamesTheSchemaTakes(): void
    {
        $names = [
            '', 'a', 'Z', '0', '007', '_', '-', 'a-b_C9', 'env', 'fake', 'Env', 'ENV', 'Fake', 'FAKE', 'env-1', 'envs', 'uuid',
            ' ', 'a b', ' a', 'a ', "a\n", "\na", "env\n", "a\r", "a\t", "a\0", 'a.b', 'env.TOKEN', 'a:b', 'a|b', 'a/b', '${a}',
            'a=b', 'a[0]', 'é', '٣', 'ａ', str_repeat('a', 500),
        ];
        foreach ([self::dig(self::schema(), 'properties', 'vars'), self::dig(self::schema(), '$defs', 'Scenario', 'properties', 'vars')] as $field) {
            $rule = self::dig($field, 'propertyNames');
            $this->assertSame(['not', 'pattern'], array_keys($rule), 'the schema has a name rule this test does not read');
            $this->assertIsString($rule['pattern']);
            foreach ($names as $name) {
                // D: in the schema, $ matches only at the very end.
                $allowed = preg_match('/' . $rule['pattern'] . '/D', $name) === 1 && ! in_array($name, self::dig($rule, 'not', 'enum'), true);
                foreach ([
                    'vars() on the test' => static fn () => VoltTest::create('T')->vars([$name => 'x']),
                    'vars() on a scenario' => static fn () => VoltTest::create('T')->scenario('S')->vars([$name => 'x']),
                ] as $where => $set) {
                    $this->assertSame($allowed, self::accepts($set), $where . ' name ' . json_encode($name));
                }
            }
        }
    }

    public function testTheJsonDataConfigIsAsTheSchemaDescribes(): void
    {
        $def = self::dig(self::schema(), '$defs', 'DataConfig');
        $properties = self::dig($def, 'properties');
        $this->assertFalse($def['additionalProperties'] ?? null);

        $config = Data::json('users.json')->toArray();

        $this->assertSame([], array_diff(array_keys($config), array_keys($properties)), 'a key the schema lacks');
        $this->assertSame(['data_format', 'mode'], self::dig($def, 'required'));
        $this->assertSame(['data_source', 'data_format', 'mode'], array_keys($config));
        $this->assertContains($config['data_format'], self::dig($properties, 'data_format', 'enum'));
        $this->assertSame([Data::SEQUENTIAL, Data::RANDOM, Data::UNIQUE], self::dig($properties, 'mode', 'enum'));
        // The schema ties has_header to csv, the only source that writes it.
        $this->assertSame(['has_header'], array_keys(self::dig($def, 'dependentSchemas')));
        $this->assertArrayNotHasKey('has_header', $config);
        $this->assertArrayHasKey('has_header', Csv::file('users.csv')->toArray());
    }

    /**
     * @param \Closure(): mixed $set
     */
    private static function accepts(\Closure $set): bool
    {
        try {
            $set();

            return true;
        } catch (ConfigException) {
            return false;
        }
    }

    /**
     * The array at $keys under $value, asserting each level is an array.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function dig(array $value, string|int ...$keys): array
    {
        foreach ($keys as $key) {
            $value = $value[$key] ?? null;
            self::assertIsArray($value, (string) $key);
        }

        return $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function schema(): array
    {
        $decoded = json_decode((string) file_get_contents(self::SCHEMA), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
