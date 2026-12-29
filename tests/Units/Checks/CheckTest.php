<?php

namespace Tests\Units\Checks;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Checks\Blank;
use VoltTest\Checks\Check;
use VoltTest\DefinitionJson;
use VoltTest\JsonNumber;
use VoltTest\OnFail;

/**
 * Labels must equal contract Check.Label() (definition/check.go), so a duplicate fails in PHP.
 * The vectors are copied from the contract's definition/check_test.go (see
 * files/contract/SOURCE.md), TestCheckLabel and TestCheckLabelsUnique. The "Label is total" ones
 * (no type, no operator or two operators) are left out: a Check always has a type and exactly one
 * operator.
 */
class CheckTest extends TestCase
{
    public function testQuoteShortShowsInvisibleCharacters(): void
    {
        // Unicode spaces and format characters show as escapes, DEL as an x escape,
        // and a character above U+FFFF with eight hex digits.
        self::assertSame('"a\\u00a0b"', Check::quoteShort("a\u{00A0}b"));
        self::assertSame('"a\\u200bb"', Check::quoteShort("a\u{200B}b"));
        self::assertSame('"a\\ufeffb"', Check::quoteShort("a\u{FEFF}b"));
        self::assertSame('"a\\x7fb"', Check::quoteShort("a\x7Fb"));
        self::assertSame('"a\\u0085b"', Check::quoteShort("a\u{0085}b"));
        self::assertSame('"a\\u009bb"', Check::quoteShort("a\u{009B}b"));
        self::assertSame('"a\\U000e0001b"', Check::quoteShort("a\u{E0001}b"));
        // A normal space, Arabic, emoji and the ellipsis truncation are unchanged.
        self::assertSame('"a b"', Check::quoteShort('a b'));
        self::assertSame('"مرحبا"', Check::quoteShort('مرحبا'));
        self::assertSame('"😀"', Check::quoteShort('😀'));
        self::assertSame('"' . str_repeat('a', 128) . '..."', Check::quoteShort(str_repeat('a', 200)));
    }

    /**
     * @return array<string, array{Check, string, string}> check, its JSON, its label
     */
    public static function labelVectors(): array
    {
        $long = str_repeat('a', 200);

        return [
            'status in' => [new Check('status', null, 'in', [200]), '{"type":"status","in":[200]}', 'status in [200]'],
            'status in two' => [new Check('status', null, 'in', [200, 201]), '{"type":"status","in":[200,201]}', 'status in [200,201]'],
            'status not_in' => [new Check('status', null, 'not_in', [500]), '{"type":"status","not_in":[500]}', 'status not_in [500]'],
            'status between' => [new Check('status', null, 'between', [200, 299]), '{"type":"status","between":[200,299]}', 'status between [200,299]'],
            'name' => [
                new Check('status', null, 'in', [200], 'Order placed'),
                '{"type":"status","in":[200],"name":"Order placed"}',
                'Order placed',
            ],
            'padded name' => [
                new Check('status', null, 'in', [200], '  padded  '),
                '{"type":"status","in":[200],"name":"  padded  "}',
                '  padded  ',
            ],
            // Step refuses a blank name; the model follows Go and derives the label.
            'blank name' => [
                new Check('status', null, 'in', [200], '  '),
                '{"type":"status","in":[200],"name":"  "}',
                'status in [200]',
            ],
            'on_fail record' => [
                new Check('status', null, 'in', [200], null, OnFail::Record),
                '{"type":"status","in":[200],"on_fail":"record"}',
                'status in [200]',
            ],
            'long name' => [
                new Check('status', null, 'in', [200], $long),
                '{"type":"status","in":[200],"name":"' . $long . '"}',
                $long,
            ],
            'header equals' => [
                new Check('header', 'Authorization', 'equals', 'Bearer abc'),
                '{"type":"header","selector":"Authorization","equals":"Bearer abc"}',
                'header Authorization equals',
            ],
            'header contains' => [
                new Check('header', 'Content-Type', 'contains', 'json'),
                '{"type":"header","selector":"Content-Type","contains":"json"}',
                'header Content-Type contains',
            ],
            'header matches' => [
                new Check('header', 'ETag', 'matches', 'x'),
                '{"type":"header","selector":"ETag","matches":"x"}',
                'header ETag matches',
            ],
            'header exists' => [
                new Check('header', 'X-Id', 'exists', true),
                '{"type":"header","selector":"X-Id","exists":true}',
                'header X-Id exists',
            ],
            'body equals' => [new Check('body', null, 'equals', 'OK'), '{"type":"body","equals":"OK"}', 'body equals "OK"'],
            'body contains quotes' => [
                new Check('body', null, 'contains', 'a "quoted" word'),
                '{"type":"body","contains":"a \"quoted\" word"}',
                'body contains "a \"quoted\" word"',
            ],
            'body not_contains' => [
                new Check('body', null, 'not_contains', 'error'),
                '{"type":"body","not_contains":"error"}',
                'body not_contains "error"',
            ],
            'body matches' => [
                new Check('body', null, 'matches', '^\d+$'),
                '{"type":"body","matches":"^\\\\d+$"}',
                'body matches "^\\\\d+$"',
            ],
            'body size as written' => [new Check('body', null, 'size', '<  50kb'), '{"type":"body","size":"<  50kb"}', 'body size <  50kb'],
            'body empty' => [new Check('body', null, 'empty', true), '{"type":"body","empty":true}', 'body empty'],
            'json exists' => [
                new Check('json', '$.data.items[0].id', 'exists', true),
                '{"type":"json","selector":"$.data.items[0].id","exists":true}',
                'json $.data.items[0].id exists',
            ],
            'json equals int' => [
                new Check('json', '$.data.items[0].id', 'equals', 42),
                '{"type":"json","selector":"$.data.items[0].id","equals":42}',
                'json $.data.items[0].id equals 42',
            ],
            'json equals big int' => [
                new Check('json', '$.id', 'equals', 1234567890123456789),
                '{"type":"json","selector":"$.id","equals":1234567890123456789}',
                'json $.id equals 1234567890123456789',
            ],
            'json equals float' => [
                new Check('json', '$.n', 'equals', 42.0),
                '{"type":"json","selector":"$.n","equals":42.0}',
                'json $.n equals 42.0',
            ],
            'json equals number literal' => [
                new Check('json', '$.n', 'equals', new JsonNumber('42.0')),
                '{"type":"json","selector":"$.n","equals":42.0}',
                'json $.n equals 42.0',
            ],
            'json equals true' => [
                new Check('json', '$.ok', 'equals', true),
                '{"type":"json","selector":"$.ok","equals":true}',
                'json $.ok equals true',
            ],
            'json equals string' => [
                new Check('json', '$.s', 'equals', '42'),
                '{"type":"json","selector":"$.s","equals":"42"}',
                'json $.s equals "42"',
            ],
            'json missing' => [new Check('json', '$.e', 'missing', true), '{"type":"json","selector":"$.e","missing":true}', 'json $.e missing'],
            'json is' => [new Check('json', '$.a', 'is', 'array'), '{"type":"json","selector":"$.a","is":"array"}', 'json $.a is array'],
            'json count' => [new Check('json', '$.a', 'count', '> 0'), '{"type":"json","selector":"$.a","count":"> 0"}', 'json $.a count > 0'],
            'json contains' => [
                new Check('json', '$.t', 'contains', 'new'),
                '{"type":"json","selector":"$.t","contains":"new"}',
                'json $.t contains "new"',
            ],
            'html equals' => [
                new Check('html', 'h1', 'equals', '<b>Sale</b>'),
                '{"type":"html","selector":"h1","equals":"<b>Sale</b>"}',
                'html h1 equals "<b>Sale</b>"',
            ],
            'html equals with &' => [
                new Check('html', 'h1', 'equals', '<b> &'),
                '{"type":"html","selector":"h1","equals":"<b> &"}',
                'html h1 equals "<b> &"',
            ],
            'html exists' => [
                new Check('html', 'div.price > span', 'exists', true),
                '{"type":"html","selector":"div.price > span","exists":true}',
                'html div.price > span exists',
            ],
            'timing' => [new Check('timing', null, 'duration', '< 500ms'), '{"type":"timing","duration":"< 500ms"}', 'timing duration < 500ms'],
            'url contains' => [new Check('url', null, 'contains', '/cart'), '{"type":"url","contains":"/cart"}', 'url contains "/cart"'],
            'cookie exists' => [
                new Check('cookie', 'session', 'exists', true),
                '{"type":"cookie","selector":"session","exists":true}',
                'cookie session exists',
            ],
            'line separator' => [
                new Check('body', null, 'contains', "line\u{2028}sep"),
                '{"type":"body","contains":"line\u2028sep"}',
                'body contains "line\u2028sep"',
            ],
            'tab' => [new Check('body', null, 'contains', "tab\there"), '{"type":"body","contains":"tab\there"}', 'body contains "tab\there"'],
            'backspace and form feed' => [
                new Check('body', null, 'contains', "a\x08b\x0Cc"),
                '{"type":"body","contains":"a\\bb\\fc"}',
                'body contains "a\\bb\\fc"',
            ],
            'control character' => [
                new Check('body', null, 'not_contains', "a\u{0001}b"),
                '{"type":"body","not_contains":"a\\u0001b"}',
                'body not_contains "a\\u0001b"',
            ],
            'line separator in a pattern' => [
                new Check('url', null, 'matches', "a\u{2028}b"),
                '{"type":"url","matches":"a\\u2028b"}',
                'url matches "a\\u2028b"',
            ],
            // Go leaves DEL as it is.
            'delete' => [
                new Check('body', null, 'equals', "a\u{007F}b"),
                "{\"type\":\"body\",\"equals\":\"a\u{007F}b\"}",
                "body equals \"a\u{007F}b\"",
            ],
            'url equals' => [
                new Check('url', null, 'equals', 'https://example.com/cart?a=1&b=<2>'),
                '{"type":"url","equals":"https://example.com/cart?a=1&b=<2>"}',
                'url equals "https://example.com/cart?a=1&b=<2>"',
            ],
            'header value is never in the label' => [
                new Check('header', 'Set-Cookie', 'matches', 'secret=[0-9]+'),
                '{"type":"header","selector":"Set-Cookie","matches":"secret=[0-9]+"}',
                'header Set-Cookie matches',
            ],
            'long derived label is cut' => [
                new Check('body', null, 'contains', $long),
                '{"type":"body","contains":"' . $long . '"}',
                substr('body contains "' . $long, 0, 128),
            ],
        ];
    }

    #[DataProvider('labelVectors')]
    public function testLabelMatchesContract(Check $check, string $json, string $label): void
    {
        $this->assertSame($label, $check->label());
        $this->assertSame($json, DefinitionJson::encode($check->toArray()));
    }

    public function testCutLandsOnAUtf8Boundary(): void
    {
        for ($pad = 0; $pad < 4; $pad++) {
            $label = (new Check('body', null, 'contains', str_repeat('x', $pad) . str_repeat("\u{00E9}\u{20AC}\u{1F600}", 40)))->label();

            $this->assertLessThanOrEqual(128, strlen($label), "pad $pad");
            $this->assertGreaterThanOrEqual(125, strlen($label), "pad $pad");
            $this->assertSame(1, preg_match('//u', $label), "pad $pad: invalid UTF-8");
        }
    }

    public function testOnFailDefaultsByType(): void
    {
        $this->assertSame(['type' => 'status', 'in' => [200]], (new Check('status', null, 'in', [200], null, OnFail::Fail))->toArray());
        $this->assertSame(
            ['type' => 'status', 'in' => [200], 'on_fail' => 'abort'],
            (new Check('status', null, 'in', [200], null, OnFail::Abort))->toArray()
        );
        $this->assertSame(['type' => 'body', 'empty' => true], (new Check('body', null, 'empty', true, null, OnFail::Record))->toArray());
        $this->assertSame(
            ['type' => 'body', 'empty' => true, 'on_fail' => 'fail'],
            (new Check('body', null, 'empty', true, null, OnFail::Fail))->toArray()
        );
    }

    public function testEmptySelectorIsNotWritten(): void
    {
        $check = new Check('body', '', 'equals', 'x');

        $this->assertSame(['type' => 'body', 'equals' => 'x'], $check->toArray());
        $this->assertSame('body equals "x"', $check->label());
    }

    public function testKeyOrder(): void
    {
        $this->assertSame(
            ['type', 'selector', 'equals', 'name', 'on_fail'],
            array_keys((new Check('json', '$.a', 'equals', 1, 'n', OnFail::Abort))->toArray())
        );
    }

    #[DataProvider('blankStrings')]
    public function testBlank(string $text, bool $blank): void
    {
        $this->assertSame($blank, Blank::is($text));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function blankStrings(): array
    {
        return [
            'empty' => ['', true],
            'spaces' => ['  ', true],
            'tab and newlines' => ["\t\n\r\v\f", true],
            'next line' => ["\u{0085}", true],
            'no-break space' => ["\u{00A0}", true],
            'line separator' => ["\u{2028}", true],
            'ideographic space' => ["\u{3000}", true],
            'zero width space' => ["\u{200B}", false],
            // Unicode 6.3 moved it out of the spaces; Go's unicode.IsSpace says no.
            'mongolian vowel separator' => ["\u{180E}", false],
            'byte order mark' => ["\u{FEFF}", false],
            'text' => [' a ', false],
            // preg_match fails on invalid UTF-8; callers check UTF-8 first.
            'invalid UTF-8' => ["\xff", true],
        ];
    }

    /**
     * Every code point Blank::is() accepts on its own is one Go's unicode.IsSpace accepts, and
     * none else. The list was printed by Go 1.23 and 1.27 and is the same in both.
     */
    public function testBlankMatchesGoUnicodeIsSpace(): void
    {
        $go = [
            0x09, 0x0A, 0x0B, 0x0C, 0x0D, 0x20, 0x85, 0xA0, 0x1680,
            ...range(0x2000, 0x200A),
            0x2028, 0x2029, 0x202F, 0x205F, 0x3000,
        ];
        $php = [];
        for ($cp = 0; $cp <= 0x10FFFF; $cp++) {
            if ($cp >= 0xD800 && $cp <= 0xDFFF) {
                continue;
            }
            if (Blank::is(self::utf8($cp))) {
                $php[] = $cp;
            }
        }

        $this->assertSame($go, $php);
    }

    private static function utf8(int $cp): string
    {
        return match (true) {
            $cp < 0x80 => chr($cp),
            $cp < 0x800 => chr(0xC0 | $cp >> 6) . chr(0x80 | $cp & 0x3F),
            $cp < 0x10000 => chr(0xE0 | $cp >> 12) . chr(0x80 | $cp >> 6 & 0x3F) . chr(0x80 | $cp & 0x3F),
            default => chr(0xF0 | $cp >> 18) . chr(0x80 | $cp >> 12 & 0x3F) . chr(0x80 | $cp >> 6 & 0x3F) . chr(0x80 | $cp & 0x3F),
        };
    }
}
