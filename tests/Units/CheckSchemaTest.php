<?php

namespace Tests\Units;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\TestCase;
use VoltTest\JsonNumber;
use VoltTest\OnFail;
use VoltTest\Step;

/**
 * The SDK's check types and operators against contract v0.10.0. The files are byte-for-byte
 * copies from that tag: schema/test-definition.schema.json, and checks.json and dynamic_steps.json,
 * which has the assert check, from testdata/v2/valid. A contract bump in the SDK must refresh them.
 */
class CheckSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract-v0.10.0/schema/test-definition.schema.json';

    private const FIXTURES = [
        __DIR__ . '/files/contract-v0.10.0/checks.json',
        __DIR__ . '/files/contract-v0.10.0/dynamic_steps.json',
    ];

    private const CHECK = ['$defs', 'Check', 'properties'];

    // Check keys that are not operators.
    private const NOT_OPERATORS = ['name', 'type', 'selector', 'on_fail'];

    // Operator keys whose zero value reads as absent (contract README "Zero values").
    // equals and contains are values whenever they are written.
    private const ZERO_VALUES = [
        'not_contains' => '', 'matches' => '', 'is' => '', 'count' => '', 'size' => '', 'duration' => '',
        'in' => [], 'not_in' => [], 'between' => [],
    ];

    // Known gap: a new pair that adds no key, enum value or fixture entry is not seen.

    public function testTheSdkMatchesTheContract(): void
    {
        $this->assertSame([], self::differences(self::schema(), self::fixture(), self::sdkPairs(), self::onFailValues(), self::sdkJsonTypes()));
    }

    public function testTheSchemaHasTheEnumBranches(): void
    {
        $properties = self::get(self::schema(), self::CHECK);
        $this->assertIsArray($properties);

        $this->assertSame(['record', 'fail', 'abort'], self::enumBranch($properties, 'on_fail'));
        $this->assertSame(['array', 'object', 'string', 'number', 'bool', 'null'], self::enumBranch($properties, 'is'));
    }

    public function testTheFixturesHave28Pairs(): void
    {
        $differences = [];
        $pairs = self::fixturePairs(self::fixture(), $differences);

        $this->assertSame([], $differences);
        $this->assertCount(28, $pairs);
        $this->assertContains('status between', $pairs, 'the check with zero values reads as between only');
        $this->assertContains('body equals', $pairs, 'equals "" is a value');
        $this->assertContains('json contains', $pairs, 'contains "" is a value');
        $this->assertContains('assert expr', $pairs);
    }

    public function testEveryCheckMethodIsCalledOnce(): void
    {
        $methods = array_filter(
            (new \ReflectionClass(Step::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn (\ReflectionMethod $m): bool => str_starts_with($m->getName(), 'check') || $m->getName() === 'assert'
        );
        $pairs = self::sdkPairs();

        $this->assertCount(28, $methods);
        $this->assertCount(count($methods), $pairs);
        $this->assertCount(count($pairs), array_unique($pairs), 'each check method writes its own type and operator');
    }

    public function testTheSdkJsonTypesAreAccepted(): void
    {
        foreach (self::sdkJsonTypes() as $type) {
            $check = (new Step('S'))->get('https://example.com/')->checkJsonType('$.v', $type)->toArray()['checks'] ?? null;
            $this->assertSame([['type' => 'json', 'selector' => '$.v', 'is' => $type]], $check);
        }
    }

    // --- the comparison must report each kind of difference ---

    public function testAnExtraTypeIsReported(): void
    {
        $schema = self::schema();
        $schema = self::append($schema, [...self::CHECK, 'type', 'enum'], 'grpc');

        $this->assertSame(['type "grpc" is in the contract, not in the SDK'], self::compareWith($schema));
    }

    public function testAnExtraOperatorKeyIsReported(): void
    {
        $schema = self::set(self::schema(), [...self::CHECK, 'starts_with'], ['type' => 'string']);

        $this->assertSame(['operator "starts_with" is in the contract, not in the SDK'], self::compareWith($schema));
    }

    public function testAnExtraOnFailValueIsReported(): void
    {
        $schema = self::schema();
        $schema = self::append($schema, [...self::CHECK, 'on_fail', 'anyOf', self::enumBranchIndex($schema, 'on_fail'), 'enum'], 'retry');

        $this->assertSame(['on_fail "retry" is in the contract, not in the SDK'], self::compareWith($schema));
    }

    public function testAnExtraIsValueIsReported(): void
    {
        $schema = self::schema();
        $schema = self::append($schema, [...self::CHECK, 'is', 'anyOf', self::enumBranchIndex($schema, 'is'), 'enum'], 'integer');

        $this->assertSame(['is "integer" is in the contract, not in the SDK'], self::compareWith($schema));
    }

    public function testAMissingEnumBranchIsReported(): void
    {
        $schema = self::set(self::schema(), [...self::CHECK, 'is', 'anyOf'], [['maxLength' => 0]]);

        $this->assertSame(['is has no anyOf branch with an enum'], self::compareWith($schema));
    }

    public function testAMissingSdkPairIsReported(): void
    {
        // Header checks and equals stay in the SDK, so only the pair comparison can see this.
        $pairs = array_values(array_diff(self::sdkPairs(), ['header equals']));

        $this->assertSame(
            ['pair "header equals" is in the contract, not in the SDK'],
            self::differences(self::schema(), self::fixture(), $pairs, self::onFailValues(), self::sdkJsonTypes())
        );
    }

    public function testAnSdkOnlyPairIsReported(): void
    {
        $pairs = [...self::sdkPairs(), 'url exists'];

        $this->assertSame(
            ['pair "url exists" is in the SDK, not in the contract'],
            self::differences(self::schema(), self::fixture(), $pairs, self::onFailValues(), self::sdkJsonTypes())
        );
    }

    public function testAMissingOnFailCaseIsReported(): void
    {
        $this->assertSame(
            ['on_fail "abort" is in the contract, not in the SDK'],
            self::differences(self::schema(), self::fixture(), self::sdkPairs(), ['record', 'fail'], self::sdkJsonTypes())
        );
    }

    public function testAnSdkOnlyJsonTypeIsReported(): void
    {
        $this->assertSame(
            ['is "integer" is in the SDK, not in the contract'],
            self::differences(self::schema(), self::fixture(), self::sdkPairs(), self::onFailValues(), [...self::sdkJsonTypes(), 'integer'])
        );
    }

    public function testAFixtureCheckWithTwoOperatorsIsReported(): void
    {
        $fixture = self::set(self::fixture(), ['scenarios', 0, 'steps', 0, 'checks', 0, 'not_in'], [500]);

        $this->assertSame(
            ['a fixture check has 2 operators: in, not_in'],
            self::differences(self::schema(), $fixture, self::sdkPairs(), self::onFailValues(), self::sdkJsonTypes())
        );
    }

    public function testAMissingAssertIsReported(): void
    {
        $pairs = array_values(array_diff(self::sdkPairs(), ['assert expr']));

        $this->assertSame(
            [
                'type "assert" is in the contract, not in the SDK',
                'operator "expr" is in the contract, not in the SDK',
                'pair "assert expr" is in the contract, not in the SDK',
            ],
            self::differences(self::schema(), self::fixture(), $pairs, self::onFailValues(), self::sdkJsonTypes())
        );
    }

    // --- the comparison ---

    /**
     * Each difference between the contract and the SDK, as a message. Pairs are "<type> <operator>".
     *
     * @param array<mixed> $schema
     * @param array<mixed> $fixture
     * @param list<string> $sdkPairs
     * @param list<string> $onFail
     * @param list<string> $jsonTypes
     *
     * @return list<string>
     */
    private static function differences(array $schema, array $fixture, array $sdkPairs, array $onFail, array $jsonTypes): array
    {
        $properties = self::get($schema, self::CHECK);
        if (! is_array($properties)) {
            return ['$defs.Check.properties not found'];
        }

        $differences = [];
        $types = self::strings(self::get($properties, ['type', 'enum']));
        if ($types === null) {
            $differences[] = 'type has no enum';
        }
        $onFailEnum = self::enumBranch($properties, 'on_fail');
        if ($onFailEnum === null) {
            $differences[] = 'on_fail has no anyOf branch with an enum';
        }
        $isEnum = self::enumBranch($properties, 'is');
        if ($isEnum === null) {
            $differences[] = 'is has no anyOf branch with an enum';
        }
        $operators = array_diff(array_map(strval(...), array_keys($properties)), self::NOT_OPERATORS);
        $fixturePairs = self::fixturePairs($fixture, $differences);

        $sdkTypes = array_map(static fn (string $pair): string => explode(' ', $pair)[0], $sdkPairs);
        $sdkOperators = array_map(static fn (string $pair): string => explode(' ', $pair)[1] ?? '', $sdkPairs);

        // A list that was not found is reported above, not compared.
        return [
            ...$differences,
            ...($types === null ? [] : self::compare('type', $types, $sdkTypes)),
            ...self::compare('operator', $operators, $sdkOperators),
            ...($onFailEnum === null ? [] : self::compare('on_fail', $onFailEnum, $onFail)),
            ...($isEnum === null ? [] : self::compare('is', $isEnum, $jsonTypes)),
            ...self::compare('pair', $fixturePairs, $sdkPairs),
        ];
    }

    /**
     * @param array<string> $contract
     * @param array<string> $sdk
     *
     * @return list<string>
     */
    private static function compare(string $what, array $contract, array $sdk): array
    {
        $messages = [];
        foreach (array_unique(array_diff($contract, $sdk)) as $value) {
            $messages[] = "{$what} \"{$value}\" is in the contract, not in the SDK";
        }
        foreach (array_unique(array_diff($sdk, $contract)) as $value) {
            $messages[] = "{$what} \"{$value}\" is in the SDK, not in the contract";
        }

        return $messages;
    }

    /**
     * The "<type> <operator>" pairs of every check in the fixtures, zero values skipped. A check
     * without exactly one operator adds a message to $differences.
     *
     * @param array<mixed> $fixture
     * @param list<string> $differences
     *
     * @return list<string>
     */
    private static function fixturePairs(array $fixture, array &$differences): array
    {
        $pairs = [];
        foreach (self::checksIn($fixture) as $check) {
            $operators = [];
            foreach ($check as $key => $value) {
                $key = (string) $key;
                if (in_array($key, self::NOT_OPERATORS, true) || (array_key_exists($key, self::ZERO_VALUES) && $value === self::ZERO_VALUES[$key])) {
                    continue;
                }
                $operators[] = $key;
            }
            if (count($operators) !== 1 || ! is_string($check['type'] ?? null)) {
                $differences[] = 'a fixture check has ' . count($operators) . ' operators: ' . implode(', ', $operators);

                continue;
            }
            $pairs[] = $check['type'] . ' ' . $operators[0];
        }

        return array_values(array_unique($pairs));
    }

    /**
     * Every element of a "checks" list at any depth, outside body_json.
     *
     * @param array<mixed> $node
     *
     * @return list<array<mixed>>
     */
    private static function checksIn(array $node): array
    {
        $checks = [];
        foreach ($node as $key => $child) {
            if (! is_array($child) || $key === 'body_json') {
                continue;
            }
            if ($key === 'checks') {
                $checks = [...$checks, ...array_values(array_filter($child, is_array(...)))];

                continue;
            }
            $checks = [...$checks, ...self::checksIn($child)];
        }

        return $checks;
    }

    /**
     * The enum of the anyOf branch that has one; the other branch is {maxLength: 0}.
     *
     * @param array<mixed> $properties
     *
     * @return list<string>|null
     */
    private static function enumBranch(array $properties, string $property): ?array
    {
        foreach ((array) self::get($properties, [$property, 'anyOf']) as $branch) {
            if (is_array($branch) && array_key_exists('enum', $branch)) {
                return self::strings($branch['enum']);
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $schema
     */
    private static function enumBranchIndex(array $schema, string $property): int
    {
        foreach ((array) self::get($schema, [...self::CHECK, $property, 'anyOf']) as $index => $branch) {
            if (is_array($branch) && array_key_exists('enum', $branch)) {
                return (int) $index;
            }
        }
        Assert::fail("{$property} has no anyOf branch with an enum");
    }

    // --- the SDK side ---

    /**
     * The "<type> <operator>" pair of each check written by a step that calls every check method once.
     *
     * @return list<string>
     */
    private static function sdkPairs(): array
    {
        $step = (new Step('Every check'))->get('https://shop.example.com/cart')
            ->checkStatus([200, 201])
            ->checkStatusNot(500)
            ->checkStatusBetween(200, 299)
            ->checkHeader('Content-Type', 'application/json')
            ->checkHeaderContains('Cache-Control', 'max-age')
            ->checkHeaderExists('X-Request-Id')
            ->checkHeaderMatches('ETag', '^W/"[0-9a-f]+"$')
            ->checkBodyEquals('<p>Sale</p>')
            ->checkBodyContains('Sale')
            ->checkBodyNotContains('Internal Server Error')
            ->checkBodyMatches('(?i)results?: \d+')
            ->checkBodySize(below: '50kb')
            ->checkBodyEmpty()
            ->checkJson('data.price', 1.5)
            ->checkJsonExists('data.id')
            ->checkJsonMissing('error')
            ->checkJsonType('data.items', 'array')
            ->checkJsonCount('data.items', above: 0)
            ->checkJsonMatches('data.slug', '^[a-z0-9-]+$')
            ->checkJsonContains('data.prices', new JsonNumber('19.90'))
            ->checkHtmlExists('form#login input[name=email]')
            ->checkHtmlText('h1', 'Sale')
            ->checkResponseTime(atMost: '500ms')
            ->checkFinalUrl('https://shop.example.com/cart')
            ->checkFinalUrlContains('/cart')
            ->checkFinalUrlMatches('^https://shop\.example\.com/')
            ->checkCookieExists('session_id')
            ->assert('status == 200', name: 'ok');

        $checks = $step->toArray()['checks'] ?? null;
        Assert::assertIsArray($checks);
        $pairs = [];
        foreach ($checks as $check) {
            Assert::assertIsArray($check);
            Assert::assertIsString($check['type'] ?? null);
            $operators = array_values(array_diff(array_map(strval(...), array_keys($check)), self::NOT_OPERATORS));
            Assert::assertCount(1, $operators, json_encode($check, JSON_THROW_ON_ERROR));
            $pairs[] = $check['type'] . ' ' . $operators[0];
        }

        return $pairs;
    }

    /**
     * @return list<string>
     */
    private static function onFailValues(): array
    {
        return array_map(static fn (OnFail $case): string => $case->value, OnFail::cases());
    }

    /**
     * The JSON kinds checkJsonType() accepts.
     *
     * @return list<string>
     */
    private static function sdkJsonTypes(): array
    {
        $constant = (new \ReflectionClass(Step::class))->getReflectionConstant('JSON_TYPES');
        Assert::assertNotFalse($constant, 'Step::JSON_TYPES not found');
        $types = self::strings($constant->getValue());
        Assert::assertNotNull($types, 'Step::JSON_TYPES is not a list of strings');

        return $types;
    }

    // --- helpers ---

    /**
     * @param array<mixed> $schema
     *
     * @return list<string>
     */
    private static function compareWith(array $schema): array
    {
        return self::differences($schema, self::fixture(), self::sdkPairs(), self::onFailValues(), self::sdkJsonTypes());
    }

    /**
     * @return array<mixed>
     */
    private static function schema(): array
    {
        return self::decode(self::SCHEMA);
    }

    /**
     * The definitions of FIXTURES as one, with the scenarios of each in turn.
     *
     * @return array<mixed>
     */
    private static function fixture(): array
    {
        $scenarios = [];
        foreach (self::FIXTURES as $file) {
            $scenarios = [...$scenarios, ...array_values((array) self::get(self::decode($file), ['scenarios']))];
        }

        return ['scenarios' => $scenarios];
    }

    /**
     * @return array<mixed>
     */
    private static function decode(string $file): array
    {
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        Assert::assertIsArray($data, $file);

        return $data;
    }

    /**
     * @param list<string|int> $path
     */
    private static function get(mixed $data, array $path): mixed
    {
        foreach ($path as $key) {
            if (! is_array($data) || ! array_key_exists($key, $data)) {
                return null;
            }
            $data = $data[$key];
        }

        return $data;
    }

    /**
     * $data with the value at $path replaced; every level above it must exist.
     *
     * @param array<mixed> $data
     * @param list<string|int> $path
     *
     * @return array<mixed>
     */
    private static function set(array $data, array $path, mixed $value): array
    {
        $key = array_shift($path);
        Assert::assertNotNull($key);
        if ($path === []) {
            $data[$key] = $value;

            return $data;
        }
        $child = $data[$key] ?? null;
        Assert::assertIsArray($child, "no {$key}");
        $data[$key] = self::set($child, $path, $value);

        return $data;
    }

    /**
     * $data with $value added to the list at $path.
     *
     * @param array<mixed> $data
     * @param list<string|int> $path
     *
     * @return array<mixed>
     */
    private static function append(array $data, array $path, string $value): array
    {
        $list = self::get($data, $path);
        Assert::assertIsArray($list);
        $list[] = $value;

        return self::set($data, $path, $list);
    }

    /**
     * @return list<string>|null null unless $value is a list of strings
     */
    private static function strings(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return null;
        }
        $strings = array_filter($value, is_string(...));

        return count($strings) === count($value) ? array_values($strings) : null;
    }
}
