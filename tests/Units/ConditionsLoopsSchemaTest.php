<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Step;
use VoltTest\Steps;
use VoltTest\VoltTest;

/**
 * skipIf(), onlyIf(), repeat(), forEach(), assert() and step groups against the contract schema. The schema is a
 * byte-for-byte copy from contract v0.11.0 (unchanged since v0.10.0, whose folder holds it); a
 * contract bump in the SDK must refresh it.
 */
class ConditionsLoopsSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract-v0.10.0/schema/test-definition.schema.json';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testTheMethodsAddExactlyTheirKeysAndEachIsASchemaKey(): void
    {
        $plain = VoltTest::create('T');
        $test = VoltTest::create('T');
        foreach ([$plain, $test] as $each) {
            $scenario = $each->scenario('S');
            $a = $scenario->step('A')->get('https://example.com/');
            $b = $scenario->step('B')->get('https://example.com/');
        }
        $a->skipIf('a')->repeat('b', 2)->assert('c', 'n');
        $b->onlyIf('a')->forEach('id', '${ids}');
        $before = self::decoded($plain);
        $after = self::decoded($test);

        $this->assertSame('2.0', $after['schema_version']);
        $this->assertSame([], array_diff_key($after, $before));
        $properties = self::dig(self::schema(), '$defs', 'Step', 'properties');
        $added = [];
        foreach ([0, 1] as $i) {
            $from = self::dig($before, 'scenarios', 0, 'steps', $i);
            $to = self::dig($after, 'scenarios', 0, 'steps', $i);
            $this->assertSame($from, array_intersect_key($to, $from), 'no other key changed');
            $added = [...$added, ...array_keys(array_diff_key($to, $from))];
        }
        $this->assertSame(['checks', 'skip_if', 'repeat', 'only_if', 'foreach'], $added);
        $this->assertSame([], array_diff($added, array_keys($properties)), 'a key the schema lacks');
        $this->assertFalse(self::dig(self::schema(), '$defs', 'Step')['additionalProperties'] ?? null);

        $this->assertSame('string', self::dig($properties, 'skip_if')['type'] ?? null);
        $this->assertSame('string', self::dig($properties, 'only_if')['type'] ?? null);
        foreach ([['repeat', 'Repeat', 0], ['foreach', 'Foreach', 1]] as [$key, $def, $i]) {
            $this->assertSame('#/$defs/' . $def, self::dig($properties, $key)['$ref'] ?? null);
            $schema = self::dig(self::schema(), '$defs', $def);
            $this->assertFalse($schema['additionalProperties'] ?? null);
            $written = array_keys(self::dig($after, 'scenarios', 0, 'steps', $i, $key));
            $this->assertSame(array_keys(self::dig($schema, 'properties')), $written);
            $this->assertSame(self::dig($schema, 'required'), $written);
        }
        $check = self::dig(self::schema(), '$defs', 'Check', 'properties');
        $this->assertContains('assert', self::dig($check, 'type', 'enum'));
        $written = array_keys(self::dig($after, 'scenarios', 0, 'steps', 0, 'checks', 0));
        $this->assertSame(['type', 'expr', 'name'], $written);
        $this->assertSame([], array_diff($written, array_keys($check)));
    }

    public function testAStepGroupHasExactlyTheKeysOfTheSchemasStepGroup(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->steps(fn (Steps $s) => $s->repeat('Poll', 'a', 2, fn (Steps $group) => $group->step('A')->get('https://example.com/')));

        $array = self::decoded($test);

        $this->assertSame('2.0', $array['schema_version']);
        $group = self::dig($array, 'scenarios', 0, 'steps', 0);
        $schema = self::dig(self::schema(), '$defs', 'StepGroup');
        $this->assertSame(['name', 'repeat', 'steps'], array_keys($group));
        $this->assertSame(array_keys($group), array_keys(self::dig($schema, 'properties')));
        $this->assertSame(array_keys($group), self::dig($schema, 'required'));
        $this->assertFalse($schema['additionalProperties'] ?? null);
        $this->assertSame('#/$defs/Repeat', self::dig($schema, 'properties', 'repeat')['$ref'] ?? null);
        $this->assertSame(['until', 'max'], array_keys(self::dig($group, 'repeat')));
        $steps = self::dig($schema, 'properties', 'steps');
        $this->assertSame(1, $steps['minItems'] ?? null);
        $this->assertSame('#/$defs/Step', self::dig($steps, 'items', 'allOf', 0)['$ref'] ?? null);
        $this->assertSame(['repeat', 'foreach', 'once_per_vu'], array_keys(self::dig($steps, 'items', 'allOf', 1, 'properties')), 'what a step in a group cannot have');
        $this->assertSame(['name', 'request'], array_keys(self::dig($group, 'steps', 0)));
    }

    public function testBothRepeatMethodsTakeExactlyTheMaxTheSchemaTakes(): void
    {
        $max = self::dig(self::schema(), '$defs', 'Repeat', 'properties', 'max');
        $this->assertSame('integer', $max['type'] ?? null);
        foreach ([PHP_INT_MIN, -1000, -1, 0, 1, 2, 999, 1000, 1001, PHP_INT_MAX] as $value) {
            $allowed = $value >= $max['minimum'] && $value <= $max['maximum'];
            $this->assertSame($allowed, self::accepts(static fn () => (new Step('A'))->repeat('a', $value)), "max {$value}");
            $group = static fn (Steps $s) => $s->repeat('Poll', 'a', $value, static fn (Steps $group) => $group->step('A'));
            $this->assertSame($allowed, self::accepts(static fn () => VoltTest::create('T')->scenario('S')->steps($group)), "group max {$value}");
        }
    }

    public function testForEachTakesExactlyTheVarAndInTheSchemaTakes(): void
    {
        $names = [
            '', 'a', 'Z', '_', '0', '1a', 'a1', 'a-b', '-', 'env', 'fake', 'Env', 'FAKE', 'env_1', 'fakes', "a\n", "env\n", "\na", 'a b', ' a',
            "a\0", 'a.b', 'a|b', 'a:b', 'a[0]', 'é', '٣', 'ａ', 'expr', 'expr: a', '${a}', 'a}', 'a}${b', '{a}', str_repeat('a', 500),
        ];
        $values = [...$names, ...array_map(static fn (string $n): string => '${' . $n . '}', $names), ' ${a}', "\${a}\n", '${a', '$a', '$ {a}', '${a}${b}', 'x${a}'];
        $properties = self::dig(self::schema(), '$defs', 'Foreach', 'properties');
        foreach ([
            'var' => static fn (string $value): Step => (new Step('A'))->forEach($value, '${other}'),
            'in' => static fn (string $value): Step => (new Step('A'))->forEach('other', $value),
        ] as $key => $call) {
            $rule = self::dig($properties, $key);
            $this->assertSame(['description', 'not', 'pattern', 'type'], self::sorted(array_keys($rule)), 'the schema has a rule this test does not read');
            $this->assertIsString($rule['pattern']);
            foreach ($values as $value) {
                // D: in the schema, $ matches only at the very end.
                $allowed = preg_match('/' . $rule['pattern'] . '/D', $value) === 1 && ! in_array($value, self::dig($rule, 'not', 'enum'), true);
                $this->assertSame($allowed, self::accepts(static fn () => $call($value)), $key . ' ' . json_encode($value));
            }
        }
    }

    /**
     * @param \Closure(): mixed $call
     */
    private static function accepts(\Closure $call): bool
    {
        try {
            $call();

            return true;
        } catch (ConfigException) {
            return false;
        }
    }

    /**
     * @param list<array-key> $keys
     *
     * @return list<array-key>
     */
    private static function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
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
    private static function decoded(VoltTest $test): array
    {
        $decoded = json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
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
