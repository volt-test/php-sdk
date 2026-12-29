<?php

namespace Tests\Units;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\OnFail;
use VoltTest\Pick;
use VoltTest\Step;

/**
 * The SDK's extractors against the contract. Both files are byte copies (see
 * files/contract/SOURCE.md): the definition schema and checks.json.
 *
 * ContractSchemaTest checks whole definitions with a JSON Schema library. validate() below reads
 * $defs.Extract alone, so an error says where and what, such as "extract.selector: does not match
 * \S", and it fails on a keyword it doesn't know, so a rule added to the schema is not skipped.
 */
class ExtractSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract/schema/test-definition.schema.json';

    private const FIXTURE = __DIR__ . '/files/contract/checks.json';

    private const EXTRACT = ['$defs', 'Extract'];

    // The variable and selector each extract method is called with.
    private const SAMPLES = [
        'extractJson' => ['v', 'data.id'],
        'extractHeader' => ['v', 'X-Request-Id'],
        'extractCookie' => ['v', 'session'],
        'extractRegex' => ['v', 'id=(\d+)'],
        'extractHtml' => ['v', 'a.product'],
    ];

    // Values the contract reads as absent (contract README "Zero values").
    private const ZERO_VALUES = ['attribute' => '', 'required' => false, 'on_fail' => '', 'pick' => ''];

    // Known gap: checks.json has no cookie extractor; cookie is covered by the type enum and
    // testEverySdkOutputIsValid only.

    public function testTheSdkMatchesTheContract(): void
    {
        $this->assertSame([], self::differences(self::schema(), self::fixture(), self::sdk(), self::build(...)));
    }

    public function testTheExtractMethodsHaveSamples(): void
    {
        $methods = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            array_filter(
                (new \ReflectionClass(Step::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
                static fn (\ReflectionMethod $m): bool => str_starts_with($m->getName(), 'extract')
            )
        );
        sort($methods);
        $samples = array_keys(self::SAMPLES);
        sort($samples);

        $this->assertSame($samples, $methods);
        $this->assertSame(
            ['extractCookie' => 'cookie', 'extractHeader' => 'header', 'extractHtml' => 'html', 'extractJson' => 'json', 'extractRegex' => 'regex'],
            self::sortedByKey(array_flip(self::sdkMethods()))
        );
    }

    public function testTheSchemaHasTheEnums(): void
    {
        $extract = self::get(self::schema(), self::EXTRACT);
        $this->assertIsArray($extract);

        $this->assertSame(['json', 'regex', 'header', 'cookie', 'html'], self::get($extract, ['properties', 'type', 'enum']));
        $this->assertSame(['random', 'first', 'last', 'all'], self::enumBranch($extract, 'pick'));
        $this->assertSame(['record', 'fail', 'abort'], self::enumBranch($extract, 'on_fail'));
        $this->assertSame(['json', 'regex', 'html'], self::pickTargets($extract));
        $this->assertTrue(self::contractOnFailNeedsRequired($extract));
    }

    public function testTheSdkSide(): void
    {
        $sdk = self::sdk();

        $this->assertSame(['json', 'regex', 'html'], $sdk['pickTypes']);
        $this->assertTrue($sdk['onFailNeedsRequired']);
        $this->assertEqualsCanonicalizing(['variable_name', 'selector', 'attribute', 'type', 'required', 'on_fail', 'pick'], $sdk['keys']);
    }

    public function testTheFixtureHas12Extracts(): void
    {
        $entries = array_map(self::describe(...), array_map(self::normalize(...), self::extractsIn(self::fixture())));

        $this->assertSame([
            'regex pick=last',
            'regex required on_fail=record pick=all',
            'json required',
            'json required on_fail=record',
            'header',
            'json',
            'json required pick=all',
            'json pick=random',
            'json pick=first',
            'json pick=last',
            'html attribute pick=random',
            'html pick=all',
        ], $entries);
    }

    public function testFixtureEntriesAreNormalized(): void
    {
        $entries = self::extractsIn(self::fixture());

        $this->assertSame(
            ['variable_name' => 'etag', 'selector' => 'ETag', 'type' => 'header'],
            self::normalize($entries[4]),
            'required false, on_fail "" and pick "" read as absent'
        );
        $this->assertSame('$.data.items[0].id', self::normalize($entries[2])['selector'] ?? null, '"$." is added to a json selector');
        $this->assertSame('$.data.items[*].id', self::normalize($entries[6])['selector'] ?? null, 'a "$." selector is kept');
        $this->assertSame('first', self::normalize($entries[8])['pick'] ?? null, 'pick "first" is a value');
    }

    public function testTheOnFailRefusalIsTheSdks(): void
    {
        foreach (self::SAMPLES as $method => $sample) {
            foreach (OnFail::cases() as $onFail) {
                try {
                    self::call($method, [...$sample, 'onFail' => $onFail]);
                    $this->fail("{$method}() took onFail: without required: true");
                } catch (ConfigException $e) {
                    $this->assertSame("step 'S': {$method}() onFail: only applies with required: true", $e->getMessage());
                }
            }
        }
    }

    // --- every SDK output against the schema ---

    public function testEverySdkOutputIsValid(): void
    {
        $extract = self::extractSchema(self::schema());
        $outputs = self::sdkOutputs();

        $this->assertCount(110, $outputs);
        foreach ($outputs as $label => $output) {
            $this->assertSame([], self::validate($output, $extract, 'extract'), $label);
        }
    }

    public function testEveryFixtureExtractIsValid(): void
    {
        $extract = self::extractSchema(self::schema());

        foreach (self::extractsIn(self::fixture()) as $entry) {
            $this->assertSame([], self::validate($entry, $extract, 'extract'), json_encode($entry, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @return array<string, array{array<mixed>, string}>
     */
    public static function invalidEntries(): array
    {
        $base = ['variable_name' => 'v', 'selector' => 'X-Id', 'type' => 'header'];

        return [
            'pick on header' => [[...$base, 'pick' => 'first'], 'extract: matches no anyOf branch'],
            'on_fail without required' => [[...$base, 'on_fail' => 'record'], 'extract: matches no anyOf branch'],
            'on_fail with required false' => [[...$base, 'required' => false, 'on_fail' => 'abort'], 'extract: matches no anyOf branch'],
            'blank selector' => [[...$base, 'selector' => ' '], 'extract.selector: does not match \S'],
            'missing variable_name' => [['selector' => 'X-Id', 'type' => 'header'], 'extract: variable_name is missing'],
            'unknown key' => [[...$base, 'default' => 'x'], 'extract: default is not allowed'],
            'unknown type' => [[...$base, 'type' => 'xml'], 'extract.type: "xml" is not in the enum'],
            'unknown pick' => [['variable_name' => 'v', 'selector' => 'a', 'type' => 'html', 'pick' => 'middle'], 'extract.pick: matches no anyOf branch'],
            'required not a bool' => [[...$base, 'required' => 'yes'], 'extract.required: is not boolean'],
        ];
    }

    /**
     * @param array<mixed> $entry
     */
    #[DataProvider('invalidEntries')]
    public function testTheValidatorRefuses(array $entry, string $error): void
    {
        $this->assertContains($error, self::validate($entry, self::extractSchema(self::schema()), 'extract'));
    }

    public function testTheValidatorReadsDependentSchemas(): void
    {
        $entry = ['variable_name' => 'v', 'selector' => 'X-Id', 'type' => 'header', 'pick' => 'first'];
        $schema = self::extractSchema(self::schema());
        $this->assertSame(['extract: matches no anyOf branch'], self::validate($entry, $schema, 'extract'));

        $dependent = self::get($schema, ['dependentSchemas']);
        $this->assertIsArray($dependent);
        unset($dependent['pick']);

        $this->assertSame([], self::validate($entry, self::set($schema, ['dependentSchemas'], $dependent), 'extract'));
    }

    public function testTheValidatorFailsOnAnUnknownKeyword(): void
    {
        $schema = self::set(self::extractSchema(self::schema()), ['properties', 'selector', 'minLength'], 1);

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('unsupported keyword minLength');
        self::validate(['variable_name' => 'v', 'selector' => 'X-Id', 'type' => 'header'], $schema, 'extract');
    }

    // --- the comparison must report each kind of difference ---

    public function testAnExtraTypeIsReported(): void
    {
        $schema = self::append(self::schema(), [...self::EXTRACT, 'properties', 'type', 'enum'], 'xml');

        $this->assertSame(['type "xml" is in the contract, not in the SDK'], self::compareWith($schema));
    }

    public function testAnSdkOnlyTypeIsReported(): void
    {
        $sdk = self::sdk();
        $sdk['types'][] = 'xml';

        $this->assertSame(['type "xml" is in the SDK, not in the contract'], self::compareWithSdk($sdk));
    }

    public function testAnExtraPickValueIsReported(): void
    {
        $schema = self::schema();
        $schema = self::append($schema, [...self::EXTRACT, 'properties', 'pick', 'anyOf', self::enumBranchIndex($schema, 'pick'), 'enum'], 'middle');

        $this->assertSame(['pick "middle" is in the contract, not in the SDK'], self::compareWith($schema));
    }

    public function testAnSdkOnlyPickValueIsReported(): void
    {
        $sdk = self::sdk();
        $sdk['pick'][] = 'middle';

        $this->assertSame(['pick "middle" is in the SDK, not in the contract'], self::compareWithSdk($sdk));
    }

    public function testAMissingOnFailCaseIsReported(): void
    {
        $sdk = self::sdk();
        $sdk['onFail'] = ['record', 'fail'];

        $this->assertSame(['on_fail "abort" is in the contract, not in the SDK'], self::compareWithSdk($sdk));
    }

    public function testAnExtraOnFailValueIsReported(): void
    {
        $schema = self::schema();
        $schema = self::append($schema, [...self::EXTRACT, 'properties', 'on_fail', 'anyOf', self::enumBranchIndex($schema, 'on_fail'), 'enum'], 'retry');

        $this->assertSame(['on_fail "retry" is in the contract, not in the SDK'], self::compareWith($schema));
    }

    public function testAnSdkOnlyPickTargetIsReported(): void
    {
        $sdk = self::sdk();
        $sdk['pickTypes'][] = 'header';

        $this->assertSame(['pick target "header" is in the SDK, not in the contract'], self::compareWithSdk($sdk));
    }

    public function testAPickTargetTheContractDropsIsReported(): void
    {
        $schema = self::schema();
        $path = [...self::EXTRACT, 'dependentSchemas', 'pick', 'anyOf', self::pickTargetBranchIndex($schema), 'properties', 'type', 'enum'];
        $schema = self::set($schema, $path, ['json', 'regex']);

        // The html pick entries in checks.json still build: the fixture is not checked against the schema here.
        $this->assertSame(['pick target "html" is in the SDK, not in the contract'], self::compareWith($schema));
    }

    public function testAnExtraPropertyIsReported(): void
    {
        $schema = self::set(self::schema(), [...self::EXTRACT, 'properties', 'default'], ['type' => 'string']);

        $this->assertSame(['property "default" is in the contract, not in the SDK'], self::compareWith($schema));
    }

    public function testAnSdkOnlyPropertyIsReported(): void
    {
        $sdk = self::sdk();
        $sdk['keys'][] = 'default';

        $this->assertSame(['property "default" is in the SDK, not in the contract'], self::compareWithSdk($sdk));
    }

    public function testADroppedOnFailDependencyIsReported(): void
    {
        $schema = self::schema();
        $dependent = self::get($schema, [...self::EXTRACT, 'dependentSchemas']);
        $this->assertIsArray($dependent);
        unset($dependent['on_fail']);
        $schema = self::set($schema, [...self::EXTRACT, 'dependentSchemas'], $dependent);

        $this->assertSame(['the contract takes on_fail without required: true; the SDK refuses it'], self::compareWith($schema));
    }

    public function testAnSdkThatTakesOnFailAloneIsReported(): void
    {
        $sdk = self::sdk();
        $sdk['onFailNeedsRequired'] = false;

        $this->assertSame(['the SDK takes on_fail without required: true; the contract refuses it'], self::compareWithSdk($sdk));
    }

    public function testAFixtureExtractTheSdkCannotBuildIsReported(): void
    {
        $fixture = self::set(self::fixture(), ['scenarios', 0, 'steps', 3, 'extract', 2, 'pick'], 'first');

        $this->assertSame(
            ['checks.json extract "etag": extractHeader() has no pick parameter'],
            self::differences(self::schema(), $fixture, self::sdk(), self::build(...))
        );
    }

    public function testAFixtureExtractTheSdkRefusesIsReported(): void
    {
        $fixture = self::set(self::fixture(), ['scenarios', 0, 'steps', 3, 'extract', 0, 'required'], false);

        $this->assertSame(
            ["checks.json extract \"first_id\": extractJson() refuses it: step 'S': extractJson() onFail: only applies with required: true"],
            self::differences(self::schema(), self::set($fixture, ['scenarios', 0, 'steps', 3, 'extract', 0, 'on_fail'], 'fail'), self::sdk(), self::build(...))
        );
    }

    public function testAFixtureExtractTheSdkWritesDifferentlyIsReported(): void
    {
        // An SDK that dropped pick from what it writes.
        $build = static function (array $entry): array|string {
            $built = self::build($entry);
            if (is_array($built)) {
                unset($built['pick']);
            }

            return $built;
        };

        $differences = self::differences(self::schema(), self::fixture(), self::sdk(), $build);

        $this->assertCount(8, $differences);
        $this->assertSame(
            'checks.json extract "last_count" is written by the SDK as {"variable_name":"last_count","selector":"results?: (\\\\d+)","type":"regex"}',
            $differences[0]
        );
    }

    // --- the comparison ---

    /**
     * Each difference between the contract and the SDK, as a message.
     *
     * @param array<mixed> $schema
     * @param array<mixed> $fixture
     * @param array{types: list<string>, pick: list<string>, onFail: list<string>, pickTypes: list<string>, keys: list<string>, onFailNeedsRequired: bool} $sdk
     * @param \Closure(array<mixed>): (array<string, mixed>|string) $build an SDK extract entry, or why there is none
     *
     * @return list<string>
     */
    private static function differences(array $schema, array $fixture, array $sdk, \Closure $build): array
    {
        $extract = self::get($schema, self::EXTRACT);
        if (! is_array($extract)) {
            return ['$defs.Extract not found'];
        }

        $differences = [];
        $types = self::strings(self::get($extract, ['properties', 'type', 'enum']));
        if ($types === null) {
            $differences[] = 'type has no enum';
        }
        $pick = self::enumBranch($extract, 'pick');
        if ($pick === null) {
            $differences[] = 'pick has no anyOf branch with an enum';
        }
        $onFail = self::enumBranch($extract, 'on_fail');
        if ($onFail === null) {
            $differences[] = 'on_fail has no anyOf branch with an enum';
        }
        $pickTargets = self::pickTargets($extract);
        if ($pickTargets === null) {
            $differences[] = 'dependentSchemas.pick has no anyOf branch with a type enum';
        }
        $properties = self::get($extract, ['properties']);
        $keys = is_array($properties) ? array_map(strval(...), array_keys($properties)) : [];

        $needsRequired = self::contractOnFailNeedsRequired($extract);
        if ($needsRequired !== $sdk['onFailNeedsRequired']) {
            $differences[] = $needsRequired
                ? 'the SDK takes on_fail without required: true; the contract refuses it'
                : 'the contract takes on_fail without required: true; the SDK refuses it';
        }

        foreach (self::extractsIn($fixture) as $entry) {
            $name = is_string($entry['variable_name'] ?? null) ? $entry['variable_name'] : '?';
            $built = $build($entry);
            if (is_string($built)) {
                $differences[] = "checks.json extract \"{$name}\": {$built}";

                continue;
            }
            if (self::sortedByKey($built) !== self::sortedByKey(self::normalize($entry))) {
                $differences[] = "checks.json extract \"{$name}\" is written by the SDK as " . json_encode($built, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
        }

        // A list that was not found is reported above, not compared.
        return [
            ...$differences,
            ...($types === null ? [] : self::compare('type', $types, $sdk['types'])),
            ...($pick === null ? [] : self::compare('pick', $pick, $sdk['pick'])),
            ...($onFail === null ? [] : self::compare('on_fail', $onFail, $sdk['onFail'])),
            ...($pickTargets === null ? [] : self::compare('pick target', $pickTargets, $sdk['pickTypes'])),
            ...self::compare('property', $keys, $sdk['keys']),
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
     * Whether the schema refuses every on_fail value without required: true, as validate() reads it.
     *
     * @param array<mixed> $extract
     */
    private static function contractOnFailNeedsRequired(array $extract): bool
    {
        foreach (self::enumBranch($extract, 'on_fail') ?? [] as $value) {
            $entry = ['variable_name' => 'v', 'selector' => 'data.id', 'type' => 'json', 'on_fail' => $value];
            if (self::validate($entry, $extract, 'extract') === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * The types dependentSchemas.pick allows pick on.
     *
     * @param array<mixed> $extract
     *
     * @return list<string>|null
     */
    private static function pickTargets(array $extract): ?array
    {
        foreach ((array) self::get($extract, ['dependentSchemas', 'pick', 'anyOf']) as $branch) {
            $types = self::strings(self::get($branch, ['properties', 'type', 'enum']));
            if ($types !== null) {
                return $types;
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $schema
     */
    private static function pickTargetBranchIndex(array $schema): int
    {
        foreach ((array) self::get($schema, [...self::EXTRACT, 'dependentSchemas', 'pick', 'anyOf']) as $index => $branch) {
            if (self::get($branch, ['properties', 'type', 'enum']) !== null) {
                return (int) $index;
            }
        }
        Assert::fail('dependentSchemas.pick has no anyOf branch with a type enum');
    }

    /**
     * The enum of the anyOf branch that has one; the other branch is {maxLength: 0}.
     *
     * @param array<mixed> $extract
     *
     * @return list<string>|null
     */
    private static function enumBranch(array $extract, string $property): ?array
    {
        foreach ((array) self::get($extract, ['properties', $property, 'anyOf']) as $branch) {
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
        foreach ((array) self::get($schema, [...self::EXTRACT, 'properties', $property, 'anyOf']) as $index => $branch) {
            if (is_array($branch) && array_key_exists('enum', $branch)) {
                return (int) $index;
            }
        }
        Assert::fail("{$property} has no anyOf branch with an enum");
    }

    // --- checks.json ---

    /**
     * Every element of an "extract" list at any depth, outside body_json.
     *
     * @param array<mixed> $node
     *
     * @return list<array<mixed>>
     */
    private static function extractsIn(array $node): array
    {
        $extracts = [];
        foreach ($node as $key => $child) {
            if (! is_array($child) || $key === 'body_json') {
                continue;
            }
            if ($key === 'extract') {
                $extracts = [...$extracts, ...array_values(array_filter($child, is_array(...)))];

                continue;
            }
            $extracts = [...$extracts, ...self::extractsIn($child)];
        }

        return $extracts;
    }

    /**
     * A fixture entry as the SDK would write it: zero values dropped and "$." added to a json
     * selector that has no "$".
     *
     * @param array<mixed> $entry
     *
     * @return array<string, mixed>
     */
    private static function normalize(array $entry): array
    {
        $normalized = [];
        foreach ($entry as $key => $value) {
            $key = (string) $key;
            if (array_key_exists($key, self::ZERO_VALUES) && $value === self::ZERO_VALUES[$key]) {
                continue;
            }
            $normalized[$key] = $value;
        }
        $selector = $normalized['selector'] ?? null;
        if (($normalized['type'] ?? null) === 'json' && is_string($selector) && ! str_starts_with($selector, '$')) {
            $normalized['selector'] = '$.' . $selector;
        }

        return $normalized;
    }

    /**
     * "<type>" and its options, such as "json required on_fail=record".
     *
     * @param array<string, mixed> $entry
     */
    private static function describe(array $entry): string
    {
        $parts = [is_string($entry['type'] ?? null) ? $entry['type'] : '?'];
        foreach (['attribute', 'required', 'on_fail', 'pick'] as $key) {
            if (! array_key_exists($key, $entry)) {
                continue;
            }
            $parts[] = in_array($key, ['attribute', 'required'], true) ? $key : $key . '=' . (is_string($entry[$key]) ? $entry[$key] : '?');
        }

        return implode(' ', $parts);
    }

    /**
     * The extract entry the SDK writes for a fixture entry, by calling the method for its type.
     *
     * @param array<mixed> $entry
     *
     * @return array<string, mixed>|string the entry, or why the SDK can't write it
     */
    private static function build(array $entry): array|string
    {
        $type = $entry['type'] ?? null;
        $method = is_string($type) ? (self::sdkMethods()[$type] ?? null) : null;
        if ($method === null) {
            return 'no SDK method writes type ' . json_encode($type, JSON_THROW_ON_ERROR);
        }
        $args = [$entry['variable_name'] ?? null, $entry['selector'] ?? null];
        $normalized = self::normalize($entry);
        if (isset($normalized['attribute'])) {
            $args['attribute'] = $normalized['attribute'];
        }
        if (isset($normalized['pick'])) {
            $pick = is_string($normalized['pick']) ? Pick::tryFrom($normalized['pick']) : null;
            if ($pick === null) {
                return 'pick ' . json_encode($normalized['pick'], JSON_THROW_ON_ERROR) . ' is not a Pick case';
            }
            $args['pick'] = $pick;
        }
        if (isset($normalized['required'])) {
            $args['required'] = $normalized['required'];
        }
        if (isset($normalized['on_fail'])) {
            $onFail = is_string($normalized['on_fail']) ? OnFail::tryFrom($normalized['on_fail']) : null;
            if ($onFail === null) {
                return 'on_fail ' . json_encode($normalized['on_fail'], JSON_THROW_ON_ERROR) . ' is not an OnFail case';
            }
            $args['onFail'] = $onFail;
        }
        $parameters = self::parameters($method);
        foreach (array_keys($args) as $name) {
            if (is_string($name) && ! in_array($name, $parameters, true)) {
                return "{$method}() has no {$name} parameter";
            }
        }

        try {
            return self::call($method, $args);
        } catch (ConfigException $e) {
            return "{$method}() refuses it: " . $e->getMessage();
        }
    }

    // --- the SDK side ---

    /**
     * @return array{types: list<string>, pick: list<string>, onFail: list<string>, pickTypes: list<string>, keys: list<string>, onFailNeedsRequired: bool}
     */
    private static function sdk(): array
    {
        $methods = self::sdkMethods();
        $keys = [];
        foreach (self::sdkOutputs() as $output) {
            $keys = [...$keys, ...array_keys($output)];
        }

        return [
            'types' => array_keys($methods),
            'pick' => array_map(static fn (Pick $case): string => $case->value, Pick::cases()),
            'onFail' => array_map(static fn (OnFail $case): string => $case->value, OnFail::cases()),
            'pickTypes' => array_keys(array_filter($methods, static fn (string $m): bool => in_array('pick', self::parameters($m), true))),
            'keys' => array_values(array_unique($keys)),
            'onFailNeedsRequired' => self::sdkOnFailNeedsRequired(),
        ];
    }

    /**
     * Each extract method by the type it writes.
     *
     * @return array<string, string>
     */
    private static function sdkMethods(): array
    {
        $methods = [];
        foreach (self::SAMPLES as $method => $sample) {
            $type = self::call($method, $sample)['type'] ?? null;
            Assert::assertIsString($type, $method);
            $methods[$type] = $method;
        }

        return $methods;
    }

    /**
     * Whether every extract method refuses every onFail: without required: true.
     */
    private static function sdkOnFailNeedsRequired(): bool
    {
        foreach (self::SAMPLES as $method => $sample) {
            foreach (OnFail::cases() as $onFail) {
                try {
                    self::call($method, [...$sample, 'onFail' => $onFail]);

                    return false;
                } catch (ConfigException) {
                }
            }
        }

        return true;
    }

    /**
     * What each extract method writes for every attribute (present or not), pick (each case or
     * none) and required (false, true, true with each OnFail) it takes.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function sdkOutputs(): array
    {
        $requiredOptions = [[], ['required' => true]];
        foreach (OnFail::cases() as $onFail) {
            $requiredOptions[] = ['required' => true, 'onFail' => $onFail];
        }

        $outputs = [];
        foreach (self::SAMPLES as $method => $sample) {
            $parameters = self::parameters($method);
            $attributes = in_array('attribute', $parameters, true) ? [[], ['attribute' => 'href']] : [[]];
            $picks = [[]];
            if (in_array('pick', $parameters, true)) {
                foreach (Pick::cases() as $pick) {
                    $picks[] = ['pick' => $pick];
                }
            }
            foreach ($attributes as $attribute) {
                foreach ($picks as $pick) {
                    foreach ($requiredOptions as $required) {
                        $args = [...$sample, ...$attribute, ...$pick, ...$required];
                        $label = $method . '(' . json_encode(array_map(static fn (mixed $a): mixed => $a instanceof \UnitEnum ? $a->name : $a, $args), JSON_THROW_ON_ERROR) . ')';
                        $outputs[$label] = self::call($method, $args);
                    }
                }
            }
        }

        return $outputs;
    }

    /**
     * The one extract entry a fresh step writes after $method(...$args).
     *
     * @param array<mixed> $args
     *
     * @return array<string, mixed>
     */
    private static function call(string $method, array $args): array
    {
        $step = (new Step('S'))->get('https://example.com/');
        $callable = [$step, $method];
        Assert::assertIsCallable($callable);
        $callable(...$args);
        $extract = $step->toArray()['extract'] ?? null;
        Assert::assertIsArray($extract);
        Assert::assertCount(1, $extract);
        $entry = $extract[0];
        Assert::assertIsArray($entry);

        $typed = [];
        foreach ($entry as $key => $value) {
            $typed[(string) $key] = $value;
        }

        return $typed;
    }

    /**
     * @return list<string>
     */
    private static function parameters(string $method): array
    {
        return array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(Step::class, $method))->getParameters()
        );
    }

    // --- a JSON Schema reader for $defs.Extract ---

    /**
     * The errors of $value against $schema, for the keywords $defs.Extract uses. Fails the test
     * on any other keyword, so a schema that needs more is not read as valid.
     *
     * @param array<mixed> $schema
     *
     * @return list<string>
     */
    private static function validate(mixed $value, array $schema, string $at): array
    {
        $isObject = is_array($value) && ($value === [] || ! array_is_list($value));
        $errors = [];
        foreach ($schema as $keyword => $rule) {
            switch ($keyword) {
                case 'description':
                    break;
                case 'type':
                    $ok = match ($rule) {
                        'string' => is_string($value),
                        'boolean' => is_bool($value),
                        'object' => $isObject,
                        default => Assert::fail("{$at}: unsupported type " . json_encode($rule, JSON_THROW_ON_ERROR)),
                    };
                    if (! $ok) {
                        $errors[] = "{$at}: is not {$rule}";
                    }

                    break;
                case 'enum':
                    Assert::assertIsArray($rule);
                    if (! in_array($value, $rule, true)) {
                        $errors[] = "{$at}: " . json_encode($value, JSON_THROW_ON_ERROR) . ' is not in the enum';
                    }

                    break;
                case 'const':
                    if ($value !== $rule) {
                        $errors[] = "{$at}: is not " . json_encode($rule, JSON_THROW_ON_ERROR);
                    }

                    break;
                case 'pattern':
                    Assert::assertIsString($rule);
                    if (is_string($value) && preg_match('/' . str_replace('/', '\/', $rule) . '/u', $value) !== 1) {
                        $errors[] = "{$at}: does not match {$rule}";
                    }

                    break;
                case 'maxLength':
                    Assert::assertIsInt($rule);
                    if (is_string($value) && mb_strlen($value, 'UTF-8') > $rule) {
                        $errors[] = "{$at}: is longer than {$rule}";
                    }

                    break;
                case 'anyOf':
                    Assert::assertIsArray($rule);
                    $matched = false;
                    foreach ($rule as $branch) {
                        Assert::assertIsArray($branch);
                        if (self::validate($value, $branch, $at) === []) {
                            $matched = true;

                            break;
                        }
                    }
                    if (! $matched) {
                        $errors[] = "{$at}: matches no anyOf branch";
                    }

                    break;
                case 'properties':
                    Assert::assertIsArray($rule);
                    if ($isObject) {
                        foreach ($rule as $name => $property) {
                            Assert::assertIsArray($property);
                            if (array_key_exists($name, $value)) {
                                $errors = [...$errors, ...self::validate($value[$name], $property, "{$at}.{$name}")];
                            }
                        }
                    }

                    break;
                case 'required':
                    Assert::assertIsArray($rule);
                    if ($isObject) {
                        foreach ($rule as $name) {
                            Assert::assertIsString($name);
                            if (! array_key_exists($name, $value)) {
                                $errors[] = "{$at}: {$name} is missing";
                            }
                        }
                    }

                    break;
                case 'additionalProperties':
                    Assert::assertFalse($rule, "{$at}: unsupported additionalProperties");
                    $known = self::get($schema, ['properties']);
                    Assert::assertIsArray($known);
                    if ($isObject) {
                        foreach (array_keys($value) as $name) {
                            if (! array_key_exists($name, $known)) {
                                $errors[] = "{$at}: {$name} is not allowed";
                            }
                        }
                    }

                    break;
                case 'dependentSchemas':
                    Assert::assertIsArray($rule);
                    if ($isObject) {
                        foreach ($rule as $name => $dependent) {
                            Assert::assertIsArray($dependent);
                            if (array_key_exists($name, $value)) {
                                $errors = [...$errors, ...self::validate($value, $dependent, $at)];
                            }
                        }
                    }

                    break;
                default:
                    Assert::fail("{$at}: unsupported keyword {$keyword}");
            }
        }

        return $errors;
    }

    // --- helpers ---

    /**
     * @param array<mixed> $schema
     *
     * @return list<string>
     */
    private static function compareWith(array $schema): array
    {
        return self::differences($schema, self::fixture(), self::sdk(), self::build(...));
    }

    /**
     * @param array{types: list<string>, pick: list<string>, onFail: list<string>, pickTypes: list<string>, keys: list<string>, onFailNeedsRequired: bool} $sdk
     *
     * @return list<string>
     */
    private static function compareWithSdk(array $sdk): array
    {
        return self::differences(self::schema(), self::fixture(), $sdk, self::build(...));
    }

    /**
     * @param array<mixed> $schema
     *
     * @return array<mixed>
     */
    private static function extractSchema(array $schema): array
    {
        $extract = self::get($schema, self::EXTRACT);
        Assert::assertIsArray($extract);

        return $extract;
    }

    /**
     * @template T
     *
     * @param array<T> $data
     *
     * @return array<T>
     */
    private static function sortedByKey(array $data): array
    {
        ksort($data);

        return $data;
    }

    /**
     * @return array<mixed>
     */
    private static function schema(): array
    {
        return self::decode(self::SCHEMA);
    }

    /**
     * @return array<mixed>
     */
    private static function fixture(): array
    {
        return self::decode(self::FIXTURE);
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
