<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;

/**
 * runOnce(), teardown() and oncePerVu() against the contract schema: each adds exactly one key,
 * which the schema declares as a boolean. The schema is a byte-for-byte copy from contract v0.11.0
 * (unchanged since v0.10.0, whose folder holds it); a contract bump in the SDK must refresh it.
 */
class LifecycleSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract-v0.10.0/schema/test-definition.schema.json';

    public function testRunOnceAddsTheSchemasRunOnceKey(): void
    {
        $added = self::addedKeys(self::scenario()->toArray(), self::scenario()->runOnce()->toArray());

        $this->assertSame(['run_once' => true], $added);
        $this->assertBooleanProperty('Scenario', 'run_once');
    }

    public function testTeardownAddsTheSchemasTeardownKey(): void
    {
        $added = self::addedKeys(self::scenario()->toArray(), self::scenario()->teardown()->toArray());

        $this->assertSame(['teardown' => true], $added);
        $this->assertBooleanProperty('Scenario', 'teardown');
    }

    public function testOncePerVuAddsTheSchemasOncePerVuKey(): void
    {
        $added = self::addedKeys(self::step()->toArray(), self::step()->oncePerVu()->toArray());

        $this->assertSame(['once_per_vu' => true], $added);
        $this->assertBooleanProperty('Step', 'once_per_vu');
    }

    public function testTheSchemaRefusesUnknownKeys(): void
    {
        // Otherwise a misspelt key would still match the schema.
        $defs = self::schema()['$defs'] ?? null;
        $this->assertIsArray($defs);
        foreach (['Scenario', 'Step'] as $def) {
            $this->assertIsArray($defs[$def]);
            $this->assertFalse($defs[$def]['additionalProperties'] ?? null, $def);
        }
    }

    private function assertBooleanProperty(string $def, string $key): void
    {
        $defs = self::schema()['$defs'] ?? null;
        $this->assertIsArray($defs);
        $this->assertIsArray($defs[$def]);
        $properties = $defs[$def]['properties'] ?? null;
        $this->assertIsArray($properties);
        $this->assertArrayHasKey($key, $properties, "\$defs.{$def}.properties");
        $this->assertIsArray($properties[$key]);
        $this->assertSame('boolean', $properties[$key]['type'] ?? null, "\$defs.{$def}.properties.{$key}.type");
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     *
     * @return array<string, mixed>
     */
    private static function addedKeys(array $before, array $after): array
    {
        self::assertSame($before, array_intersect_key($after, $before), 'no other key changed');

        return array_diff_key($after, $before);
    }

    private static function scenario(): ScenarioBuilder
    {
        $scenario = new ScenarioBuilder('S');
        $scenario->step('A')->get('https://example.com/');

        return $scenario;
    }

    private static function step(): Step
    {
        return (new Step('A'))->get('https://example.com/');
    }

    /**
     * @return array<mixed>
     */
    private static function schema(): array
    {
        $decoded = json_decode((string) file_get_contents(self::SCHEMA), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
