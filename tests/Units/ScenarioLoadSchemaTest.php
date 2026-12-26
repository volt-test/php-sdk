<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

/**
 * ScenarioBuilder::load() and startAt() against the contract schema copy (contract v0.11.0, in the
 * v0.10.0 folder; a contract bump in the SDK must refresh it).
 */
class ScenarioLoadSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract-v0.10.0/schema/test-definition.schema.json';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testEveryEmittedScenarioLoadKeyIsALoadPropertyInTheSchemasOrder(): void
    {
        $order = array_keys(self::properties('Load'));
        $emitted = [];

        foreach (self::scenarioLoads() as $type => $load) {
            $this->assertSame($type, $load['type']);
            $keys = array_keys($load);
            $this->assertSame([], array_values(array_diff($keys, $order)), "{$type}: a key the schema lacks");
            $this->assertSame(array_values(array_intersect($order, $keys)), $keys, "{$type}: keys out of the schema's order");
            $emitted = [...$emitted, ...$keys];
        }

        // Every Load key is written by some scenario load type.
        $this->assertSame([], array_values(array_diff($order, $emitted)));
        $this->assertFalse(self::def('Load')['additionalProperties'] ?? null);
    }

    public function testEachTypeIsInTheSchemasEnumAndItsBranchRequiresOnlyKeysItWrites(): void
    {
        $branches = self::def('Load')['anyOf'] ?? null;
        $this->assertIsArray($branches);
        $required = [];
        foreach ($branches as $branch) {
            $this->assertIsArray($branch);
            $type = self::at($branch, 'properties', 'type', 'const');
            $this->assertIsString($type);
            $required[$type] = self::at($branch, 'required');
        }

        $this->assertSame(['rate', 'ramping_rate', 'constant', 'stages'], self::at(self::properties('Load'), 'type', 'enum'));
        foreach (self::scenarioLoads() as $type => $load) {
            $this->assertArrayHasKey($type, $required);
            $this->assertIsArray($required[$type]);
            foreach ($required[$type] as $key) {
                $this->assertIsString($key);
                $this->assertArrayHasKey($key, $load, "{$type}: the required key {$key} is missing");
            }
        }
    }

    public function testScenarioLoadAndStartAtAreScenarioProperties(): void
    {
        $properties = self::properties('Scenario');
        $definition = $this->definition();
        $scenarios = $definition['scenarios'] ?? null;
        $this->assertIsArray($scenarios);

        $this->assertSame('#/$defs/Load', self::at($properties, 'load', '$ref'));
        $this->assertSame('string', self::at($properties, 'start_at', 'type'));
        $this->assertFalse(self::def('Scenario')['additionalProperties'] ?? null);
        foreach ($scenarios as $scenario) {
            $this->assertIsArray($scenario);
            $keys = array_keys($scenario);
            $this->assertSame([], array_values(array_diff($keys, array_keys($properties))), 'a scenario key the schema lacks');
            $this->assertSame(array_values(array_intersect(array_keys($properties), $keys)), $keys, "scenario keys out of the schema's order");
            $this->assertIsString($scenario['start_at'] ?? null);
        }
    }

    public function testScenarioLoadValuesHaveTheSchemaTypes(): void
    {
        $properties = self::properties('Load');

        foreach (self::scenarioLoads() as $type => $load) {
            foreach ($load as $key => $value) {
                $this->assertSame(
                    match (true) {
                        is_int($value) => 'integer',
                        is_string($value) => 'string',
                        default => 'array',
                    },
                    self::at($properties, $key, 'type'),
                    "{$type}.{$key}"
                );
            }
        }
    }

    /**
     * @return array<string, array<array-key, mixed>> Each scenario's load, by type.
     */
    private function scenarioLoads(): array
    {
        $scenarios = $this->definition()['scenarios'] ?? null;
        $this->assertIsArray($scenarios);
        $loads = [];
        foreach ($scenarios as $scenario) {
            $this->assertIsArray($scenario);
            $load = $scenario['load'] ?? null;
            $this->assertIsArray($load);
            $this->assertIsString($load['type'] ?? null);
            $loads[$load['type']] = $load;
        }

        return $loads;
    }

    /**
     * Every scenario load type with every argument set, decoded from toJson().
     *
     * @return array<array-key, mixed>
     */
    private function definition(): array
    {
        $test = VoltTest::create('T');
        $loads = [
            'Constant' => Load::constant(virtualUsers: 2, duration: '1m', stopGrace: '1s'),
            'Stages' => Load::stages(initialVirtualUsers: 1, rampDownGrace: '1s', stopGrace: '1s')->rampTo(2, over: '1m'),
            'Rate' => Load::rate(rate: 5, duration: '1m', preallocatedVirtualUsers: 1, maxVirtualUsers: 2, timeUnit: '1s', stopGrace: '1s'),
            'Ramping' => Load::rampingRate(preallocatedVirtualUsers: 1, maxVirtualUsers: 2, timeUnit: '1s', stopGrace: '1s')->rampTo(5, over: '1m'),
        ];
        foreach ($loads as $name => $load) {
            $test->scenario($name)->load($load)->startAt('10s')->step('A')->get('https://example.com/');
        }
        $decoded = json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame('2.0', $decoded['schema_version']);

        return $decoded;
    }

    /**
     * The value at $path in a tree of arrays and stdClass objects, failing when a step on the way is neither.
     */
    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if ($value instanceof \stdClass) {
                $value = get_object_vars($value)[(string) $key] ?? null;
            } elseif (is_array($value)) {
                $value = $value[$key] ?? null;
            } else {
                self::fail('no value at ' . implode('.', $path));
            }
        }

        return $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function properties(string $def): array
    {
        $properties = self::def($def)['properties'] ?? null;
        self::assertIsArray($properties, "\$defs.{$def}.properties");

        return $properties;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function def(string $def): array
    {
        $schema = json_decode((string) file_get_contents(self::SCHEMA), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);
        $found = self::at($schema, '$defs', $def);
        self::assertIsArray($found, "\$defs.{$def}");

        return $found;
    }
}
