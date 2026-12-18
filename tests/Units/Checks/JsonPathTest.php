<?php

namespace Tests\Units\Checks;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Checks\JsonPath;
use VoltTest\Exceptions\ConfigException;

/**
 * JSON check paths must follow contract jsonSelectorOK(selector, false) (definition/selector.go).
 * The vectors are the check column of TestJSONSelectorGrammar in contract v0.10.0
 * definition/selector_test.go.
 */
class JsonPathTest extends TestCase
{
    // The one vector where the SDK differs on purpose: the contract accepts invalid UTF-8 in a
    // key, the SDK refuses every string that is not valid UTF-8.
    private const INVALID_UTF8 = "$.a\xff";

    /**
     * @return array<string, array{string, bool}> selector, accepted by the contract as a check path
     */
    public static function contractVectors(): array
    {
        $rows = [
            // Accepted by both.
            ['$.data.items[0].id', true],
            ['data.items[0].id', true],
            ['a', true],
            ['$.a.b[1].c', true],
            ['$.data.items[00].id', true],
            ['$.a[2147483647]', true],
            ['$.top', true],
            ['$.data.k-1[1]', true],
            ['$.data.a:b', true],
            ['$.a@b', true],
            ["$.\u{00E9}", true],
            ['data.$', true],
            ['$.$', true],
            ['$a', true],
            [self::INVALID_UTF8, true],

            // Extractors only.
            ['$.items[*].id', false],
            ['$.items[*]', false],
            ['$.a[*].b[*]', false],
            ['$.a[*].b[1].c', false],
            ['$[0]', false],
            ['$[00]', false],
            ['$[*]', false],
            ['$[*].id', false],
            ['$[0].a[*].b', false],

            // Refused by both.
            ['', false],
            ['$', false],
            ['$.', false],
            ['$..a', false],
            ['$.a.', false],
            ['.a', false],
            ['a..b', false],
            ['$.a..b', false],
            ['*', false],
            ['$.*', false],
            ['$.a.*', false],
            ['$.*[0]', false],
            ['$.items[-1]', false],
            ['$.items[+1]', false],
            ["$.items['a']", false],
            ["$['a']", false],
            ['[0]', false],
            ['[*]', false],
            ['$.items[?(@.id)]', false],
            ['$.a[0][1]', false],
            ['$.a[*][*]', false],
            ['$.a[0]b', false],
            ['$.a[]', false],
            ['$.[0]', false],
            ['$.a.[*]', false],
            ['$.a]', false],
            ['$.a[1', false],
            ['$.a[', false],
            ['$.a[0]]', false],
            ['$.a[[0]', false],
            ['$.a.b:c[0]', false],
            ['$.a@b[0]', false],
            ['$a[0]', false],
            ["$.\u{00E9}[0]", false],
            ['$.a[0x1]', false],
            ["$.a[\u{0663}]", false],
            ['$.a[99999999999999999999]', false],
            ['$[0][1]', false],
            ['$[]', false],
            ['$[-1]', false],
            ['$[0', false],
            ['$[*]*', false],
            [' $.id', false],
            ['$.id ', false],
            ['$.a b', false],
            ["$.a\tb", false],
            ["$.id\n", false],
            ['$.a[ 0]', false],
            ["$.a\u{00A0}b", false],
            ["$.a\u{2028}b", false],
            ["$.a\u{0085}b", false],
        ];
        $vectors = [];
        foreach ($rows as [$selector, $check]) {
            $vectors[(string) json_encode($selector, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)] = [$selector, $check];
        }

        return $vectors;
    }

    #[DataProvider('contractVectors')]
    public function testGrammarMatchesContract(string $selector, bool $check): void
    {
        $this->assertSame($selector === self::INVALID_UTF8 ? false : $check, JsonPath::isValid($selector));
    }

    /**
     * Adding "$." to a path without it never changes the contract's verdict, so normalize()
     * accepts exactly the paths the contract accepts, except invalid UTF-8.
     */
    #[DataProvider('contractVectors')]
    public function testNormalizeMatchesContract(string $selector, bool $check): void
    {
        try {
            $path = JsonPath::normalize('checkJson', $selector);
            $this->assertTrue($check && $selector !== self::INVALID_UTF8, 'accepted');
            $this->assertSame(str_starts_with($selector, '$.') ? $selector : '$.' . $selector, $path);
        } catch (ConfigException $e) {
            $this->assertFalse($check && $selector !== self::INVALID_UTF8, 'refused: ' . $e->getMessage());
        }
    }

    public function testInvalidUtf8IsRefusedFirst(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('checkJson() path must be valid UTF-8');

        JsonPath::normalize('checkJson', self::INVALID_UTF8);
    }

    /**
     * Go's strconv.Atoi on a 64-bit engine: digits only, leading zeros allowed, at most
     * 9223372036854775807.
     */
    public function testIndexUpToInt64(): void
    {
        $this->assertTrue(JsonPath::isValid('$.a[9223372036854775807]'));
        $this->assertTrue(JsonPath::isValid('$.a[0009223372036854775807]'));
        $this->assertTrue(JsonPath::isValid('$.a[' . str_repeat('0', 40) . '1]'));
        $this->assertFalse(JsonPath::isValid('$.a[9223372036854775808]'));
        $this->assertFalse(JsonPath::isValid('$.a[10000000000000000000]'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function refusals(): array
    {
        $grammar = ' is not a supported JSON path: use $.key, $.key[0] or $.a.b[1].c, where a key before [N] '
            . 'uses only letters, digits, _ and - (no white space, wildcards, filters, bracket keys, negative or chained indexes)';

        return [
            'list index' => ['[0].id', 'checkJson() path "[0].id": a check path can\'t start with a list index, like [0].id; start with the key that holds the list, such as "$.items[0].id"'],
            'list index after $' => ['$[0].id', 'checkJson() path "$[0].id": a check path can\'t start with a list index, like [0].id; start with the key that holds the list, such as "$.items[0].id"'],
            'wildcard index' => ['[*]', 'checkJson() path "[*]": a check path can\'t start with a list index, like [0].id; start with the key that holds the list, such as "$.items[0].id"'],
            'whole document' => ['$', 'checkJson() path "$" is the whole document; a check needs a key, such as "$.data"'],
            'empty' => ['', 'checkJson() path ""' . $grammar],
            'wildcard' => ['items[*].id', 'checkJson() path "items[*].id"' . $grammar],
            'space' => ['$.a b', 'checkJson() path "$.a b"' . $grammar],
            'escaped in the message' => ["a\nb", 'checkJson() path "a\nb"' . $grammar],
        ];
    }

    #[DataProvider('refusals')]
    public function testRefusals(string $path, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        JsonPath::normalize('checkJson', $path);
    }
}
