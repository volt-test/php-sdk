<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

/**
 * Load::rate() and Load::rampingRate() against the contract schema. The schema is a byte-for-byte
 * copy from contract v0.11.0 (unchanged since v0.10.0, whose folder holds it); a contract bump in
 * the SDK must refresh it.
 */
class LoadSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract-v0.10.0/schema/test-definition.schema.json';

    // $defs.Load keys a test-level rate load never holds: the scenario-only constant and stages
    // keys, and stop_grace, which the SDK writes at the top level instead.
    private const NOT_IN_TEST_LEVEL_LOAD = ['virtual_users', 'initial_virtual_users', 'ramp_down_grace', 'stop_grace'];

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testEmittedLoadKeysAreTheSchemasLoadKeysLessTheExcludedOnes(): void
    {
        $rate = $this->definition(Load::rate(rate: 5, duration: '1m', preallocatedVirtualUsers: 1, maxVirtualUsers: 2, timeUnit: '1s', stopGrace: '1s'));
        $ramping = $this->definition(Load::rampingRate(preallocatedVirtualUsers: 1, maxVirtualUsers: 2, timeUnit: '1s', stopGrace: '1s')->rampTo(5, over: '1m'));
        $properties = array_keys(self::properties('Load'));

        $emitted = [];
        foreach ([$rate, $ramping] as $definition) {
            $this->assertSame('2.0', $definition['schema_version']);
            $this->assertIsArray($definition['load']);
            $this->assertSame([], array_values(array_diff(array_keys($definition['load']), $properties)), 'a key the schema lacks');
            $emitted = [...$emitted, ...array_keys($definition['load'])];
        }

        $this->assertSame([], array_values(array_diff(self::NOT_IN_TEST_LEVEL_LOAD, $properties)), 'the exclusion list names a key the schema lacks');
        $this->assertSame([], array_values(array_intersect(self::NOT_IN_TEST_LEVEL_LOAD, $emitted)), 'an excluded key is emitted');
        $missing = array_values(array_diff($properties, $emitted, self::NOT_IN_TEST_LEVEL_LOAD));
        $this->assertSame([], $missing, 'a schema key that is neither emitted nor excluded');
    }

    public function testEmittedStageKeysAreTheRateStageKeys(): void
    {
        $definition = $this->definition(Load::rampingRate(preallocatedVirtualUsers: 1)->rampTo(5, over: '1m')->hold('1m'));
        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertIsArray($definition['load']);
        $stages = $definition['load']['stages'] ?? null;
        $this->assertIsArray($stages);

        foreach ($stages as $stage) {
            $this->assertIsArray($stage);
            $this->assertSame(array_keys(self::properties('RateStage')), array_keys($stage));
        }
        $this->assertFalse(self::def('RateStage')['additionalProperties'] ?? null);
    }

    public function testEmittedTypesAreTheTopLevelLoadTypes(): void
    {
        $load = self::topLevelProperties()['load'] ?? null;
        $this->assertIsArray($load);

        $this->assertSame('#/$defs/Load', $load['$ref'] ?? null);
        $this->assertSame(['rate', 'ramping_rate'], self::at($load, 'properties', 'type', 'enum'));
        // The top level refuses load.stop_grace, which is why the SDK writes it flat.
        $this->assertSame(['maxLength' => 0], self::at($load, 'properties', 'stop_grace'));
        $this->assertSame('string', self::at(self::topLevelProperties(), 'stop_grace', 'type'));
        $this->assertFalse(self::def('Load')['additionalProperties'] ?? null);

        $rate = $this->definition(Load::rate(rate: 5, duration: '1m', preallocatedVirtualUsers: 1));
        $ramping = $this->definition(Load::rampingRate(preallocatedVirtualUsers: 1)->rampTo(5, over: '1m'));
        $this->assertSame('2.0', $rate['schema_version']);
        $this->assertSame('2.0', $ramping['schema_version']);
        $this->assertIsArray($rate['load']);
        $this->assertIsArray($ramping['load']);
        $this->assertSame(['rate', 'ramping_rate'], [self::at($rate, 'load', 'type'), self::at($ramping, 'load', 'type')]);
    }

    public function testEmittedValuesHaveTheSchemaTypes(): void
    {
        $properties = self::properties('Load');

        foreach (['rate', 'preallocated_virtual_users', 'max_virtual_users'] as $key) {
            $this->assertSame('integer', self::at($properties, $key, 'type'), $key);
        }
        foreach (['type', 'time_unit', 'duration'] as $key) {
            $this->assertSame('string', self::at($properties, $key, 'type'), $key);
        }
        $this->assertSame('#/$defs/RateStage', self::at($properties, 'stages', 'items', '$ref'));
        $this->assertSame('integer', self::at(self::properties('RateStage'), 'target', 'type'));
        $this->assertSame('string', self::at(self::properties('RateStage'), 'duration', 'type'));
    }

    /**
     * @return array<array-key, mixed>
     */
    private function definition(Load $load): array
    {
        $test = VoltTest::create('T')->load($load);
        $test->scenario('S')->step('A')->get('https://example.com/');
        $decoded = json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    /**
     * The value at $path, failing when a step on the way is not an array.
     *
     * @param array<array-key, mixed> $array
     */
    private static function at(array $array, string ...$path): mixed
    {
        $value = $array;
        foreach ($path as $key) {
            self::assertIsArray($value, implode('.', $path));
            $value = $value[$key] ?? null;
        }

        return $value;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function topLevelProperties(): array
    {
        $properties = self::schema()['properties'] ?? null;
        self::assertIsArray($properties);

        return $properties;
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
        $defs = self::schema()['$defs'] ?? null;
        self::assertIsArray($defs);
        $found = $defs[$def] ?? null;
        self::assertIsArray($found, "\$defs.{$def}");

        return $found;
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
