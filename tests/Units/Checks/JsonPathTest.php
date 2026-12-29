<?php

namespace Tests\Units\Checks;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Checks\JsonPath;
use VoltTest\Exceptions\ConfigException;

/**
 * JSON paths must follow contract jsonSelectorOK(selector, extract) (definition/selector.go):
 * false for checks, true for extractors. The vectors are TestJSONSelectorGrammar in the
 * contract's definition/selector_test.go, with its check and extract columns (see
 * files/contract/SOURCE.md).
 */
class JsonPathTest extends TestCase
{
    // The one vector where the SDK differs on purpose: the contract accepts invalid UTF-8 in a
    // key, the SDK refuses every string that is not valid UTF-8.
    private const INVALID_UTF8 = "$.a\xff";

    private const EXTRACT_GRAMMAR = ' is not a supported JSON path: use $.key, $.key[0], $.a.b[1].c, $.items[*].id, $[0] or $[*], '
        . 'where a key before [N] or [*] uses only letters, digits, _ and - (no white space, filters, bracket keys, negative or chained indexes)';

    /**
     * @return array<string, array{string, bool, bool}> selector, accepted by the contract as a
     *                                                 check path, and as an extractor path
     */
    public static function contractVectors(): array
    {
        $rows = [
            // Accepted by both.
            ['$.data.items[0].id', true, true],
            ['data.items[0].id', true, true],
            ['a', true, true],
            ['$.a.b[1].c', true, true],
            ['$.data.items[00].id', true, true],
            ['$.a[2147483647]', true, true],
            ['$.top', true, true],
            ['$.data.k-1[1]', true, true],
            ['$.data.a:b', true, true],
            ['$.a@b', true, true],
            ["$.\u{00E9}", true, true],
            ['data.$', true, true],
            ['$.$', true, true],
            ['$a', true, true],
            [self::INVALID_UTF8, true, true],

            // Extractors only.
            ['$.items[*].id', false, true],
            ['$.items[*]', false, true],
            ['$.a[*].b[*]', false, true],
            ['$.a[*].b[1].c', false, true],
            ['$[0]', false, true],
            ['$[00]', false, true],
            ['$[*]', false, true],
            ['$[*].id', false, true],
            ['$[0].a[*].b', false, true],

            // Refused by both.
            ['', false, false],
            ['$', false, false],
            ['$.', false, false],
            ['$..a', false, false],
            ['$.a.', false, false],
            ['.a', false, false],
            ['a..b', false, false],
            ['$.a..b', false, false],
            ['*', false, false],
            ['$.*', false, false],
            ['$.a.*', false, false],
            ['$.*[0]', false, false],
            ['$.items[-1]', false, false],
            ['$.items[+1]', false, false],
            ["$.items['a']", false, false],
            ["$['a']", false, false],
            ['[0]', false, false],
            ['[*]', false, false],
            ['$.items[?(@.id)]', false, false],
            ['$.a[0][1]', false, false],
            ['$.a[*][*]', false, false],
            ['$.a[0]b', false, false],
            ['$.a[]', false, false],
            ['$.[0]', false, false],
            ['$.a.[*]', false, false],
            ['$.a]', false, false],
            ['$.a[1', false, false],
            ['$.a[', false, false],
            ['$.a[0]]', false, false],
            ['$.a[[0]', false, false],
            ['$.a.b:c[0]', false, false],
            ['$.a@b[0]', false, false],
            ['$a[0]', false, false],
            ["$.\u{00E9}[0]", false, false],
            ['$.a[0x1]', false, false],
            ["$.a[\u{0663}]", false, false],
            ['$.a[99999999999999999999]', false, false],
            ['$[0][1]', false, false],
            ['$[]', false, false],
            ['$[-1]', false, false],
            ['$[0', false, false],
            ['$[*]*', false, false],
            [' $.id', false, false],
            ['$.id ', false, false],
            ['$.a b', false, false],
            ["$.a\tb", false, false],
            ["$.id\n", false, false],
            ['$.a[ 0]', false, false],
            ["$.a\u{00A0}b", false, false],
            ["$.a\u{2028}b", false, false],
            ["$.a\u{0085}b", false, false],
        ];
        $vectors = [];
        foreach ($rows as [$selector, $check, $extract]) {
            $vectors[(string) json_encode($selector, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE)] = [$selector, $check, $extract];
        }

        return $vectors;
    }

    #[DataProvider('contractVectors')]
    public function testGrammarMatchesContract(string $selector, bool $check, bool $extract): void
    {
        $this->assertSame($selector === self::INVALID_UTF8 ? false : $check, JsonPath::isValid($selector), 'check');
        $this->assertSame($selector === self::INVALID_UTF8 ? false : $extract, JsonPath::isValid($selector, true), 'extract');
    }

    /**
     * Adding "$." to a path without it never changes the contract's verdict, so normalize()
     * accepts exactly the paths the contract accepts, except invalid UTF-8.
     */
    #[DataProvider('contractVectors')]
    public function testNormalizeMatchesContract(string $selector, bool $check, bool $extract): void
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

    public function testExtractIndexUpToInt64(): void
    {
        $this->assertTrue(JsonPath::isValid('$[9223372036854775807]', true));
        $this->assertTrue(JsonPath::isValid('$[0009223372036854775807].id', true));
        $this->assertFalse(JsonPath::isValid('$[9223372036854775808]', true));
        $this->assertFalse(JsonPath::isValid('$.a[9223372036854775808]', true));
        $this->assertTrue(JsonPath::isValid('$.items[*]', true));
        $this->assertSame('$[9223372036854775807]', JsonPath::normalize('extractJson', '[9223372036854775807]', true));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('extractJson() path "items[9223372036854775808]"' . self::EXTRACT_GRAMMAR);

        JsonPath::normalize('extractJson', 'items[9223372036854775808]', true);
    }

    /**
     * @return array<string, array{string, bool, bool}> the contract vectors that start with "$." or "$["
     */
    public static function prefixedContractVectors(): array
    {
        return array_filter(
            self::contractVectors(),
            static fn (array $row): bool => str_starts_with($row[0], '$.') || str_starts_with($row[0], '$[')
        );
    }

    /**
     * A path that starts with "$." or "$[" is kept as written, so normalize() in extract mode
     * accepts it exactly when the contract's extract column does, except invalid UTF-8.
     */
    #[DataProvider('prefixedContractVectors')]
    public function testExtractNormalizeKeepsPrefixedPaths(string $selector, bool $check, bool $extract): void
    {
        try {
            $this->assertSame($selector, JsonPath::normalize('extractJson', $selector, true));
            $this->assertTrue($extract && $selector !== self::INVALID_UTF8, 'accepted');
        } catch (ConfigException $e) {
            $this->assertFalse($extract && $selector !== self::INVALID_UTF8, 'refused: ' . $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string, string|null}> path, the selector written or null when refused
     */
    public static function extractNormalizations(): array
    {
        return [
            'list index' => ['[0]', '$[0]'],
            'list wildcard' => ['[*]', '$[*]'],
            'key of a list index' => ['[0].id', '$[0].id'],
            'key of a list wildcard' => ['[*].id', '$[*].id'],
            'wildcard after a key' => ['items[*].id', '$.items[*].id'],
            'no prefix' => ['data.token', '$.data.token'],
            'prefix' => ['$.data.token', '$.data.token'],
            'document index' => ['$[0]', '$[0]'],
            'key named $' => ['$a', '$.$a'],
            'whole document' => ['$', null],
            'empty' => ['', null],
            'prefix only' => ['$.', null],
            'index after prefix' => ['$.[0]', null],
            'chained index' => ['[0][1]', null],
            'empty index' => ['[]', null],
            'negative index' => ['[-1]', null],
            'unclosed index' => ['[0', null],
            'leading space' => [' $.id', null],
            'space' => ['a b', null],
            'dollar key before index' => ['$a[0]', null],
        ];
    }

    /**
     * The verdict on each written selector is the contract's extract verdict on it.
     */
    #[DataProvider('extractNormalizations')]
    public function testExtractNormalize(string $path, ?string $selector): void
    {
        if ($selector !== null) {
            $this->assertTrue(JsonPath::isValid($selector, true));
            $this->assertSame($selector, JsonPath::normalize('extractJson', $path, true));

            return;
        }
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('extractJson() path ' . json_encode($path, JSON_UNESCAPED_SLASHES) . self::EXTRACT_GRAMMAR);

        JsonPath::normalize('extractJson', $path, true);
    }

    public function testExtractInvalidUtf8IsRefusedFirst(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('extractJson() path must be valid UTF-8');

        JsonPath::normalize('extractJson', "[\xff]", true);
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
