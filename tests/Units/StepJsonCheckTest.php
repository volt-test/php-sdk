<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Checks\Check;
use VoltTest\DefinitionJson;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\JsonNumber;
use VoltTest\OnFail;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * JSON and HTML checks. Labels must equal contract Check.Label(); the label vectors are from the
 * contract's definition/check_test.go, TestCheckLabel (see files/contract/SOURCE.md).
 */
class StepJsonCheckTest extends TestCase
{
    private const URL = 'https://example.com/';

    private const WORDS = 'one of below:, atMost:, above:, atLeast: or exactly:';

    /**
     * @return array<string, array{callable(Step): mixed, string, string}> the call, the check it
     *                                                                       writes as JSON and its label
     */
    public static function methods(): array
    {
        return [
            'checkJson int' => [
                static fn (Step $s) => $s->checkJson(path: '$.data.items[0].id', value: 42),
                '{"type":"json","selector":"$.data.items[0].id","equals":42}',
                'json $.data.items[0].id equals 42',
            ],
            'checkJson big int' => [
                static fn (Step $s) => $s->checkJson(path: '$.id', value: 1234567890123456789),
                '{"type":"json","selector":"$.id","equals":1234567890123456789}',
                'json $.id equals 1234567890123456789',
            ],
            'checkJson whole float' => [
                static fn (Step $s) => $s->checkJson(path: '$.n', value: 42.0),
                '{"type":"json","selector":"$.n","equals":42.0}',
                'json $.n equals 42.0',
            ],
            'checkJson float' => [
                static fn (Step $s) => $s->checkJson(path: '$.price', value: 1.5),
                '{"type":"json","selector":"$.price","equals":1.5}',
                'json $.price equals 1.5',
            ],
            'checkJson shortest float' => [
                static fn (Step $s) => $s->checkJson(path: '$.price', value: 19.9),
                '{"type":"json","selector":"$.price","equals":19.9}',
                'json $.price equals 19.9',
            ],
            'checkJson small float' => [
                static fn (Step $s) => $s->checkJson(path: '$.p', value: 1.0e-7),
                '{"type":"json","selector":"$.p","equals":1.0e-7}',
                'json $.p equals 1.0e-7',
            ],
            'checkJson minus zero' => [
                static fn (Step $s) => $s->checkJson(path: '$.z', value: -0.0),
                '{"type":"json","selector":"$.z","equals":-0.0}',
                'json $.z equals -0.0',
            ],
            'checkJson largest exact float' => [
                static fn (Step $s) => $s->checkJson(path: '$.n', value: 9007199254740991.0),
                '{"type":"json","selector":"$.n","equals":9007199254740991.0}',
                'json $.n equals 9007199254740991.0',
            ],
            'checkJson JsonNumber' => [
                static fn (Step $s) => $s->checkJson(path: '$.id', value: new JsonNumber('12345678901234567890')),
                '{"type":"json","selector":"$.id","equals":12345678901234567890}',
                'json $.id equals 12345678901234567890',
            ],
            'checkJson JsonNumber keeps its text' => [
                static fn (Step $s) => $s->checkJson(path: '$.price', value: new JsonNumber('19.90')),
                '{"type":"json","selector":"$.price","equals":19.90}',
                'json $.price equals 19.90',
            ],
            'checkJson true' => [
                static fn (Step $s) => $s->checkJson(path: '$.ok', value: true),
                '{"type":"json","selector":"$.ok","equals":true}',
                'json $.ok equals true',
            ],
            'checkJson false' => [
                static fn (Step $s) => $s->checkJson(path: '$.ok', value: false),
                '{"type":"json","selector":"$.ok","equals":false}',
                'json $.ok equals false',
            ],
            'checkJson string' => [
                static fn (Step $s) => $s->checkJson(path: '$.s', value: '42'),
                '{"type":"json","selector":"$.s","equals":"42"}',
                'json $.s equals "42"',
            ],
            'checkJson empty string' => [
                static fn (Step $s) => $s->checkJson(path: '$.s', value: ''),
                '{"type":"json","selector":"$.s","equals":""}',
                'json $.s equals ""',
            ],
            'checkJson path without $.' => [
                static fn (Step $s) => $s->checkJson(path: 'data.items[0].id', value: 42),
                '{"type":"json","selector":"$.data.items[0].id","equals":42}',
                'json $.data.items[0].id equals 42',
            ],
            'checkJsonExists' => [
                static fn (Step $s) => $s->checkJsonExists(path: '$.data.items[0].id'),
                '{"type":"json","selector":"$.data.items[0].id","exists":true}',
                'json $.data.items[0].id exists',
            ],
            'checkJsonMissing' => [
                static fn (Step $s) => $s->checkJsonMissing(path: 'e'),
                '{"type":"json","selector":"$.e","missing":true}',
                'json $.e missing',
            ],
            'checkJsonType' => [
                static fn (Step $s) => $s->checkJsonType(path: '$.a', type: 'array'),
                '{"type":"json","selector":"$.a","is":"array"}',
                'json $.a is array',
            ],
            'checkJsonType null' => [
                static fn (Step $s) => $s->checkJsonType(path: '$.deleted_at', type: 'null'),
                '{"type":"json","selector":"$.deleted_at","is":"null"}',
                'json $.deleted_at is null',
            ],
            'checkJsonCount' => [
                static fn (Step $s) => $s->checkJsonCount(path: '$.a', above: 0),
                '{"type":"json","selector":"$.a","count":"> 0"}',
                'json $.a count > 0',
            ],
            'checkJsonMatches' => [
                static fn (Step $s) => $s->checkJsonMatches(path: '$.email', pattern: '^[^@]+@example\.com$'),
                '{"type":"json","selector":"$.email","matches":"^[^@]+@example\\\\.com$"}',
                'json $.email matches "^[^@]+@example\\\\.com$"',
            ],
            'checkJsonContains' => [
                static fn (Step $s) => $s->checkJsonContains(path: '$.t', value: 'new'),
                '{"type":"json","selector":"$.t","contains":"new"}',
                'json $.t contains "new"',
            ],
            'checkJsonContains empty string' => [
                static fn (Step $s) => $s->checkJsonContains(path: '$.t', value: ''),
                '{"type":"json","selector":"$.t","contains":""}',
                'json $.t contains ""',
            ],
            'checkJsonContains number' => [
                static fn (Step $s) => $s->checkJsonContains(path: '$.ids', value: 7),
                '{"type":"json","selector":"$.ids","contains":7}',
                'json $.ids contains 7',
            ],
            'checkJsonContains JsonNumber' => [
                static fn (Step $s) => $s->checkJsonContains(path: '$.ids', value: new JsonNumber('1e2')),
                '{"type":"json","selector":"$.ids","contains":1e2}',
                'json $.ids contains 1e2',
            ],
            'checkHtmlExists' => [
                static fn (Step $s) => $s->checkHtmlExists(selector: 'div.price > span'),
                '{"type":"html","selector":"div.price > span","exists":true}',
                'html div.price > span exists',
            ],
            'checkHtmlText' => [
                static fn (Step $s) => $s->checkHtmlText(selector: 'h1', text: '<b>Sale</b>'),
                '{"type":"html","selector":"h1","equals":"<b>Sale</b>"}',
                'html h1 equals "<b>Sale</b>"',
            ],
            'checkHtmlText with &' => [
                static fn (Step $s) => $s->checkHtmlText(selector: 'h1', text: '<b> &'),
                '{"type":"html","selector":"h1","equals":"<b> &"}',
                'html h1 equals "<b> &"',
            ],
            'checkHtmlText empty' => [
                static fn (Step $s) => $s->checkHtmlText(selector: 'p.note', text: ''),
                '{"type":"html","selector":"p.note","equals":""}',
                'html p.note equals ""',
            ],
            'variables are compared as written' => [
                static fn (Step $s) => $s->checkJson(path: '$.user.id', value: '${user_id}'),
                '{"type":"json","selector":"$.user.id","equals":"${user_id}"}',
                'json $.user.id equals "${user_id}"',
            ],
        ];
    }

    /**
     * @param callable(Step): mixed $call
     */
    #[DataProvider('methods')]
    public function testEachMethodWritesItsCheckAndLabel(callable $call, string $json, string $label): void
    {
        $step = $this->step();
        $call($step);

        $this->assertSame('[' . $json . ']', $this->checksJson($step));
        $this->assertSame([$label], $this->labels($step));
    }

    public function testPathsWithAndWithoutThePrefixWriteTheSameDefinition(): void
    {
        $this->assertSame(
            $this->definition(static fn (Step $s) => $s->checkJsonExists(path: '$.data.items[0].id')),
            $this->definition(static fn (Step $s) => $s->checkJsonExists(path: 'data.items[0].id'))
        );
    }

    public function testNameAndOnFailAreWritten(): void
    {
        $step = $this->step()
            ->checkJson(path: 'id', value: 1, name: 'id is 1', onFail: OnFail::Abort)
            ->checkJsonExists(path: 'id', onFail: OnFail::Fail)
            ->checkJsonCount(path: 'items', atLeast: 1, name: 'has items', onFail: OnFail::Record)
            ->checkHtmlExists(selector: 'h1', name: 'title', onFail: OnFail::Fail)
            ->checkHtmlText(selector: 'h1', text: 'Sale', onFail: OnFail::Abort);

        $this->assertSame(
            '[{"type":"json","selector":"$.id","equals":1,"name":"id is 1","on_fail":"abort"},'
            . '{"type":"json","selector":"$.id","exists":true,"on_fail":"fail"},'
            . '{"type":"json","selector":"$.items","count":">= 1","name":"has items"},'
            . '{"type":"html","selector":"h1","exists":true,"name":"title","on_fail":"fail"},'
            . '{"type":"html","selector":"h1","equals":"Sale","on_fail":"abort"}]',
            $this->checksJson($step)
        );
        $this->assertSame(['id is 1', 'json $.id exists', 'has items', 'title', 'html h1 equals "Sale"'], $this->labels($step));
    }

    public function testEachCountWordWritesItsOperator(): void
    {
        $step = $this->step()
            ->checkJsonCount(path: 'a', below: 5)
            ->checkJsonCount(path: 'a', atMost: 5)
            ->checkJsonCount(path: 'a', above: 0)
            ->checkJsonCount(path: 'a', atLeast: 0)
            ->checkJsonCount(path: 'a', exactly: 0);

        $this->assertSame(
            ['json $.a count < 5', 'json $.a count <= 5', 'json $.a count > 0', 'json $.a count >= 0', 'json $.a count == 0'],
            $this->labels($step)
        );
    }

    /**
     * The engine compares numbers by exact decimal value, but labels use the number as written.
     */
    public function testIntAndWholeFloatHaveDifferentLabels(): void
    {
        $step = $this->step()->checkJson(path: 'n', value: 42)->checkJson(path: 'n', value: 42.0);

        $this->assertSame(['json $.n equals 42', 'json $.n equals 42.0'], $this->labels($step));
    }

    public function testIntAndSameJsonNumberShareALabel(): void
    {
        $step = $this->step()->checkJson(path: 'n', value: 42);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(
            "step 'Home': checkJson(): the label \"json \$.n equals 42\" is already used by checks[0]; set a name: that is unique in the step"
        );

        $step->checkJson(path: '$.n', value: new JsonNumber('42'));
    }

    public function testDuplicateAcrossTypesIsRefused(): void
    {
        $step = $this->step()->checkBodyContains(text: 'x');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Home': checkHtmlExists(): the label \"body contains \\\"x\\\"\" is already used by checks[0]");

        $step->checkHtmlExists(selector: 'h1', name: 'body contains "x"');
    }

    /**
     * @param callable(Step): mixed $call
     */
    #[DataProvider('refusals')]
    public function testRefusalsNameTheStep(callable $call, string $message): void
    {
        $step = $this->step();

        try {
            $call($step);
            $this->fail('accepted');
        } catch (ConfigException $e) {
            $this->assertSame("step 'Home': " . $message, $e->getMessage());
        }
        $this->assertArrayNotHasKey('checks', $step->toArray());
    }

    /**
     * @return array<string, array{callable(Step): mixed, string}>
     */
    public static function refusals(): array
    {
        $index = 'a check path can\'t start with a list index, like [0].id; start with the key that holds the list, such as "$.items[0].id"';
        $grammar = ' is not a supported JSON path: use $.key, $.key[0] or $.a.b[1].c, where a key before [N] '
            . 'uses only letters, digits, _ and - (no white space, wildcards, filters, bracket keys, negative or chained indexes)';
        $tooBig = ' is a whole number too large for a float to hold exactly; pass its digits as new JsonNumber(\'...\')';

        return [
            // Paths, on every json method.
            'list index' => [static fn (Step $s) => $s->checkJson(path: '[0].id', value: 1), 'checkJson() path "[0].id": ' . $index],
            'list index after $' => [static fn (Step $s) => $s->checkJsonExists(path: '$[0].id'), 'checkJsonExists() path "$[0].id": ' . $index],
            'whole document' => [
                static fn (Step $s) => $s->checkJsonMissing(path: '$'),
                'checkJsonMissing() path "$" is the whole document; a check needs a key, such as "$.data"',
            ],
            'wildcard' => [static fn (Step $s) => $s->checkJsonType(path: 'items[*].id', type: 'string'), 'checkJsonType() path "items[*].id"' . $grammar],
            'empty path' => [static fn (Step $s) => $s->checkJsonCount(path: '', above: 0), 'checkJsonCount() path ""' . $grammar],
            'filter' => [static fn (Step $s) => $s->checkJsonMatches(path: '$.items[?(@.id)]', pattern: 'x'), 'checkJsonMatches() path "$.items[?(@.id)]"' . $grammar],
            'space' => [static fn (Step $s) => $s->checkJsonContains(path: 'a b', value: 1), 'checkJsonContains() path "a b"' . $grammar],
            'utf8 path' => [static fn (Step $s) => $s->checkJson(path: "$.a\xff", value: 1), 'checkJson() path must be valid UTF-8'],

            // Values.
            'null' => [
                static fn (Step $s) => $s->checkJson(path: 'deleted_at', value: null),
                'checkJson() value can\'t be null; to check for a JSON null, use checkJsonType(path: "deleted_at", type: \'null\')',
            ],
            'null contains' => [
                static fn (Step $s) => $s->checkJsonContains(path: 'tags', value: null),
                'checkJsonContains() value can\'t be null, which no list element equals; to check that one element is null, '
                . 'use checkJsonType(path: "tags[0]", type: \'null\')',
            ],
            'null contains at an index' => [
                static fn (Step $s) => $s->checkJsonContains(path: 'a[0]', value: null),
                'checkJsonContains() value can\'t be null, which no list element equals; to check that one element is null, '
                . 'use checkJsonType() with its path and type: \'null\'',
            ],
            // The SDK refuses a [N] after a key with other characters, so the hint can't name path[0].
            'null contains after a colon key' => [
                static fn (Step $s) => $s->checkJsonContains(path: 'a:b', value: null),
                'checkJsonContains() value can\'t be null, which no list element equals; to check that one element is null, '
                . 'use checkJsonType() with its path and type: \'null\'',
            ],
            'null contains after a non-ascii key' => [
                static fn (Step $s) => $s->checkJsonContains(path: "\u{00E9}", value: null),
                'checkJsonContains() value can\'t be null, which no list element equals; to check that one element is null, '
                . 'use checkJsonType() with its path and type: \'null\'',
            ],
            'nan' => [static fn (Step $s) => $s->checkJson(path: 'n', value: NAN), 'checkJson() value must be a finite number, got NAN'],
            'inf' => [static fn (Step $s) => $s->checkJson(path: 'n', value: INF), 'checkJson() value must be a finite number, got INF'],
            'minus inf' => [static fn (Step $s) => $s->checkJsonContains(path: 'n', value: -INF), 'checkJsonContains() value must be a finite number, got -INF'],
            'minus 1e20' => [static fn (Step $s) => $s->checkJson(path: 'n', value: -1e20), 'checkJson() value -1.0e+20' . $tooBig],
            '2^53' => [static fn (Step $s) => $s->checkJson(path: 'n', value: 9007199254740992.0), 'checkJson() value 9007199254740992.0' . $tooBig],
            '1e300' => [static fn (Step $s) => $s->checkJsonContains(path: 'n', value: 1e300), 'checkJsonContains() value 1.0e+300' . $tooBig],
            'utf8 value' => [static fn (Step $s) => $s->checkJson(path: 'n', value: "\xff"), 'checkJson() value must be valid UTF-8'],
            'utf8 contains' => [static fn (Step $s) => $s->checkJsonContains(path: 'n', value: "\xc3"), 'checkJsonContains() value must be valid UTF-8'],

            // Types.
            'type integer' => [
                static fn (Step $s) => $s->checkJsonType(path: 'n', type: 'integer'),
                'checkJsonType() type must be one of "array", "object", "string", "number", "bool" or "null", got "integer"',
            ],
            'type upper case' => [
                static fn (Step $s) => $s->checkJsonType(path: 'n', type: 'String'),
                'checkJsonType() type must be one of "array", "object", "string", "number", "bool" or "null", got "String"',
            ],
            'type empty' => [
                static fn (Step $s) => $s->checkJsonType(path: 'n', type: ''),
                'checkJsonType() type must be one of "array", "object", "string", "number", "bool" or "null", got ""',
            ],

            // Count words.
            'no word' => [static fn (Step $s) => $s->checkJsonCount(path: 'a'), 'checkJsonCount() needs ' . self::WORDS],
            'two words' => [
                static fn (Step $s) => $s->checkJsonCount(path: 'a', above: 1, below: 10),
                'checkJsonCount() takes only ' . self::WORDS . ', got below: and above:',
            ],
            'three words' => [
                static fn (Step $s) => $s->checkJsonCount(path: 'a', atMost: 1, atLeast: 1, exactly: 1),
                'checkJsonCount() takes only ' . self::WORDS . ', got atMost:, atLeast: and exactly:',
            ],
            'below zero' => [static fn (Step $s) => $s->checkJsonCount(path: 'a', below: 0), 'checkJsonCount() below: 0 can never pass; use a value above zero'],
            'negative' => [static fn (Step $s) => $s->checkJsonCount(path: 'a', atLeast: -1), 'checkJsonCount() atLeast: must be 0 or more, got -1'],

            // Patterns.
            'empty pattern' => [static fn (Step $s) => $s->checkJsonMatches(path: 'a', pattern: ''), 'checkJsonMatches() pattern must not be empty'],
            'utf8 pattern' => [static fn (Step $s) => $s->checkJsonMatches(path: 'a', pattern: "\xff"), 'checkJsonMatches() pattern must be valid UTF-8'],

            // HTML selectors and text.
            'empty html selector' => [static fn (Step $s) => $s->checkHtmlExists(selector: ''), 'checkHtmlExists() selector is blank; pass a CSS selector such as "h1"'],
            'blank html selector' => [
                static fn (Step $s) => $s->checkHtmlText(selector: "\u{3000}", text: 'x'),
                'checkHtmlText() selector is blank; pass a CSS selector such as "h1"',
            ],
            'utf8 html selector' => [static fn (Step $s) => $s->checkHtmlExists(selector: "h1\xff"), 'checkHtmlExists() selector must be valid UTF-8'],
            'utf8 html text' => [static fn (Step $s) => $s->checkHtmlText(selector: 'h1', text: "\xff"), 'checkHtmlText() text must be valid UTF-8'],

            // Names.
            'blank name' => [
                static fn (Step $s) => $s->checkJsonExists(path: 'a', name: ' '),
                'checkJsonExists() name: is blank; leave it out to use the derived label',
            ],
            'utf8 name' => [static fn (Step $s) => $s->checkHtmlExists(selector: 'h1', name: "\xff"), 'checkHtmlExists() name: must be valid UTF-8'],
        ];
    }

    /**
     * @return array<string, array{string, bool}> the path and whether the hint names path[0]
     */
    public static function nullContainsPaths(): array
    {
        return [
            'key' => ['tags', true],
            'key with the prefix' => ['$.tags', true],
            'nested key' => ['data.tags', true],
            'colon key' => ['a:b', false],
            'colon key with the prefix' => ['$.data.a:b', false],
            'non-ascii key' => ["\u{00E9}", false],
            'index' => ['a[0]', false],
            'path[0] quoted in full' => [str_repeat('a', Check::MAX_LABEL_BYTES - 3), true],
            'path[0] too long to quote in full' => [str_repeat('a', Check::MAX_LABEL_BYTES - 2), false],
        ];
    }

    #[DataProvider('nullContainsPaths')]
    public function testNullContainsHintNamesOnlyAPathTheSdkTakes(string $path, bool $named): void
    {
        try {
            $this->step()->checkJsonContains(path: $path, value: null);
            $this->fail('accepted');
        } catch (ConfigException $e) {
            $message = $e->getMessage();
        }

        $found = preg_match('/checkJsonType\(path: ("(?:[^"\\\\]|\\\\.)*"), type: \'null\'\)/', $message, $m) === 1;
        $this->assertSame($named, $found, $message);
        if ($found) {
            $suggested = json_decode($m[1]);
            $this->assertSame($path . '[0]', $suggested);
            $this->assertSame([['type' => 'json', 'selector' => (str_starts_with($path, '$.') ? '' : '$.') . $path . '[0]', 'is' => 'null']], $this->step()->checkJsonType(path: $suggested, type: 'null')->toArray()['checks']);
        } else {
            $this->assertStringEndsWith("use checkJsonType() with its path and type: 'null'", $message);
        }
    }

    public function testDefinitionKeepsExactNumbers(): void
    {
        $test = VoltTest::create('Checks');

        try {
            $test->scenario('Browse')->step('Home')->get(self::URL)
                ->checkJson(path: 'price', value: new JsonNumber('19.90'))
                ->checkJson(path: 'total', value: 42.0)
                ->checkJsonContains(path: 'ids', value: new JsonNumber('12345678901234567890'));
            $json = $test->toJson();
        } finally {
            ErrorHandler::unregister();
        }

        $this->assertStringContainsString('"equals": 19.90', $json);
        $this->assertStringContainsString('"equals": 42.0', $json);
        $this->assertStringContainsString('"contains": 12345678901234567890', $json);
    }

    private function step(): Step
    {
        return (new Step('Home'))->get(self::URL);
    }

    /**
     * A JsonNumber is written by DefinitionJson, so the checks are compared as written JSON.
     */
    private function checksJson(Step $step): string
    {
        $checks = $step->toArray()['checks'] ?? null;
        $this->assertIsArray($checks);

        return DefinitionJson::encode($checks);
    }

    /**
     * @param callable(Step): mixed $build
     */
    private function definition(callable $build): string
    {
        $test = VoltTest::create('Paths');

        try {
            $build($test->scenario('Browse')->step('Home')->get(self::URL));

            return $test->toJson();
        } finally {
            ErrorHandler::unregister();
        }
    }

    /**
     * @return list<string>
     */
    private function labels(Step $step): array
    {
        /** @var list<Check> $checks */
        $checks = (new \ReflectionProperty(Step::class, 'checks'))->getValue($step);

        return array_map(static fn (Check $c): string => $c->label(), $checks);
    }
}
