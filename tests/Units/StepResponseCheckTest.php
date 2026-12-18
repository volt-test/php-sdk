<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Checks\Check;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\OnFail;
use VoltTest\Step;

/**
 * Header, body, final URL, cookie and timing checks. Labels must equal contract Check.Label().
 */
class StepResponseCheckTest extends TestCase
{
    private const URL = 'https://example.com/';

    private const WORDS = 'one of below:, atMost:, above:, atLeast: or exactly:';

    /**
     * @return array<string, array{callable(Step): mixed, array<string, mixed>, string}> the call,
     *                                                                                     the check it writes and its label
     */
    public static function methods(): array
    {
        return [
            'checkHeader' => [
                static fn (Step $s) => $s->checkHeader(header: 'Authorization', value: 'Bearer abc'),
                ['type' => 'header', 'selector' => 'Authorization', 'equals' => 'Bearer abc'],
                'header Authorization equals',
            ],
            'checkHeader with an empty value' => [
                static fn (Step $s) => $s->checkHeader(header: 'X-Empty', value: ''),
                ['type' => 'header', 'selector' => 'X-Empty', 'equals' => ''],
                'header X-Empty equals',
            ],
            'checkHeaderContains' => [
                static fn (Step $s) => $s->checkHeaderContains(header: 'Content-Type', text: 'json'),
                ['type' => 'header', 'selector' => 'Content-Type', 'contains' => 'json'],
                'header Content-Type contains',
            ],
            'checkHeaderExists' => [
                static fn (Step $s) => $s->checkHeaderExists(header: 'X-Id'),
                ['type' => 'header', 'selector' => 'X-Id', 'exists' => true],
                'header X-Id exists',
            ],
            'checkHeaderMatches' => [
                static fn (Step $s) => $s->checkHeaderMatches(header: 'ETag', pattern: '^"[a-f0-9]+"$'),
                ['type' => 'header', 'selector' => 'ETag', 'matches' => '^"[a-f0-9]+"$'],
                'header ETag matches',
            ],
            'checkBodyEquals' => [
                static fn (Step $s) => $s->checkBodyEquals(body: 'OK'),
                ['type' => 'body', 'equals' => 'OK'],
                'body equals "OK"',
            ],
            'checkBodyEquals with an empty body' => [
                static fn (Step $s) => $s->checkBodyEquals(body: ''),
                ['type' => 'body', 'equals' => ''],
                'body equals ""',
            ],
            'checkBodyContains' => [
                static fn (Step $s) => $s->checkBodyContains(text: 'a "quoted" word'),
                ['type' => 'body', 'contains' => 'a "quoted" word'],
                'body contains "a \"quoted\" word"',
            ],
            'checkBodyContains a space' => [
                static fn (Step $s) => $s->checkBodyContains(text: ' '),
                ['type' => 'body', 'contains' => ' '],
                'body contains " "',
            ],
            'checkBodyNotContains' => [
                static fn (Step $s) => $s->checkBodyNotContains(text: 'error'),
                ['type' => 'body', 'not_contains' => 'error'],
                'body not_contains "error"',
            ],
            'checkBodyMatches' => [
                static fn (Step $s) => $s->checkBodyMatches(pattern: '^\d+$'),
                ['type' => 'body', 'matches' => '^\d+$'],
                'body matches "^\\\\d+$"',
            ],
            'checkBodySize' => [
                static fn (Step $s) => $s->checkBodySize(below: '50kb'),
                ['type' => 'body', 'size' => '< 50kb'],
                'body size < 50kb',
            ],
            'checkBodyEmpty' => [
                static fn (Step $s) => $s->checkBodyEmpty(),
                ['type' => 'body', 'empty' => true],
                'body empty',
            ],
            'checkResponseTime' => [
                static fn (Step $s) => $s->checkResponseTime(below: '500ms'),
                ['type' => 'timing', 'duration' => '< 500ms'],
                'timing duration < 500ms',
            ],
            'checkFinalUrl' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https://example.com/cart'),
                ['type' => 'url', 'equals' => 'https://example.com/cart'],
                'url equals "https://example.com/cart"',
            ],
            'checkFinalUrlContains' => [
                static fn (Step $s) => $s->checkFinalUrlContains(text: '/cart'),
                ['type' => 'url', 'contains' => '/cart'],
                'url contains "/cart"',
            ],
            'checkFinalUrlMatches' => [
                static fn (Step $s) => $s->checkFinalUrlMatches(pattern: '/cart/[0-9]+$'),
                ['type' => 'url', 'matches' => '/cart/[0-9]+$'],
                'url matches "/cart/[0-9]+$"',
            ],
            'checkCookieExists' => [
                static fn (Step $s) => $s->checkCookieExists(cookie: 'session'),
                ['type' => 'cookie', 'selector' => 'session', 'exists' => true],
                'cookie session exists',
            ],
        ];
    }

    /**
     * @param callable(Step): mixed $call
     * @param array<string, mixed> $check
     */
    #[DataProvider('methods')]
    public function testEachMethodWritesItsCheckAndLabel(callable $call, array $check, string $label): void
    {
        $step = $this->step();
        $call($step);

        $this->assertSame([$check], $this->checks($step));
        $this->assertSame([$label], $this->labels($step));
    }

    public function testNameAndOnFailAreWritten(): void
    {
        $step = $this->step()
            ->checkHeaderExists(header: 'X-Id', name: 'has id', onFail: OnFail::Abort)
            ->checkBodyEmpty(name: 'empty', onFail: OnFail::Fail)
            ->checkResponseTime(below: '1s', name: 'fast', onFail: OnFail::Record)
            ->checkCookieExists(cookie: 'sid', onFail: OnFail::Fail);

        $this->assertSame(
            [
                ['type' => 'header', 'selector' => 'X-Id', 'exists' => true, 'name' => 'has id', 'on_fail' => 'abort'],
                ['type' => 'body', 'empty' => true, 'name' => 'empty', 'on_fail' => 'fail'],
                ['type' => 'timing', 'duration' => '< 1s', 'name' => 'fast'],
                ['type' => 'cookie', 'selector' => 'sid', 'exists' => true, 'on_fail' => 'fail'],
            ],
            $this->checks($step)
        );
        $this->assertSame(['has id', 'empty', 'fast', 'cookie sid exists'], $this->labels($step));
    }

    public function testEachWordWritesItsOperator(): void
    {
        $step = $this->step()
            ->checkBodySize(below: '50kb')
            ->checkBodySize(atMost: '50kb')
            ->checkBodySize(above: '50kb')
            ->checkBodySize(atLeast: '50kb')
            ->checkBodySize(exactly: '50kb')
            ->checkResponseTime(below: '1s')
            ->checkResponseTime(atMost: '1s')
            ->checkResponseTime(above: '1s')
            ->checkResponseTime(atLeast: '1s')
            ->checkResponseTime(exactly: '1s');

        $this->assertSame(
            [
                'body size < 50kb', 'body size <= 50kb', 'body size > 50kb', 'body size >= 50kb', 'body size == 50kb',
                'timing duration < 1s', 'timing duration <= 1s', 'timing duration > 1s', 'timing duration >= 1s', 'timing duration == 1s',
            ],
            $this->labels($step)
        );
    }

    public function testZeroIsAValueExceptForBelow(): void
    {
        $step = $this->step()
            ->checkBodySize(above: 0)
            ->checkBodySize(exactly: 0)
            ->checkBodySize(atMost: '0b')
            ->checkBodySize(atLeast: '0')
            ->checkResponseTime(above: '0ms')
            ->checkResponseTime(exactly: Duration::milliseconds(0))
            ->checkResponseTime(atLeast: '0s');

        $this->assertSame(
            ['> 0', '== 0', '<= 0b', '>= 0', '> 0ms', '== 0ms', '>= 0s'],
            array_map(static fn (array $c): mixed => $c['size'] ?? $c['duration'] ?? null, $this->checks($step))
        );
    }

    public function testIntSizesAreBytes(): void
    {
        $this->assertSame(
            [['type' => 'body', 'size' => '<= 1048576']],
            $this->checks($this->step()->checkBodySize(atMost: 1048576))
        );
    }

    public function testDurationsAreWrittenInMilliseconds(): void
    {
        $step = $this->step()
            ->checkResponseTime(below: Duration::of(seconds: 1, milliseconds: 500))
            ->checkResponseTime(atMost: Duration::minutes(2));

        $this->assertSame(['timing duration < 1500ms', 'timing duration <= 120000ms'], $this->labels($step));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedSizes(): array
    {
        return [
            'upper case unit' => ['2KiB'],
            'bytes' => ['10'],
            'whole with a zero fraction' => ['10.0'],
            'b with a zero fraction' => ['1.0b'],
            'kb fraction that comes to whole bytes' => ['1.5kb'],
            'kib fraction' => ['1.5kib'],
            'mb' => ['0.5mb'],
            'gb' => ['1GB'],
            'mib' => ['3mib'],
            'gib' => ['1GiB'],
            'b' => ['100b'],
        ];
    }

    #[DataProvider('acceptedSizes')]
    public function testSizesAccepted(string $size): void
    {
        $this->assertSame(['body size >= ' . $size], $this->labels($this->step()->checkBodySize(atLeast: $size)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedDurations(): array
    {
        return [
            'upper case unit' => ['500MS'],
            'fraction' => ['1.5s'],
            'microseconds' => ['500us'],
            'micro sign' => ["5\u{00B5}s"],
            'greek mu' => ["5\u{03BC}s"],
            'minutes' => ['2m'],
            'fraction of a millisecond' => ['0.5ms'],
        ];
    }

    #[DataProvider('acceptedDurations')]
    public function testDurationsAccepted(string $duration): void
    {
        $this->assertSame(['timing duration <= ' . $duration], $this->labels($this->step()->checkResponseTime(atMost: $duration)));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedFinalUrls(): array
    {
        return [
            'host only' => ['https://example.com'],
            'host and port' => ['http://localhost:8000'],
            'query and fragment' => ['https://example.com/cart?q=1#top'],
            'user info' => ['https://user@example.com/'],
            'upper case host' => ['https://Example.com/Cart'],
            'ip v6 host' => ['http://[::1]:8000/'],
            'at sign in the user info' => ['https://user@name@example.com/'],
            'port only' => ['http://:8000/'],
            'port out of range' => ['https://example.com:99999/'],
            'port after the last colon' => ['http://a:b:80/'],
            'escaped non-ascii host' => ['https://%C3%A9.example/'],
            'ip v6 zone' => ['http://[fe80::1%25en0]:8000/'],
            'ip v4 in ip v6' => ['http://[::ffff:192.0.2.1]/'],
            'bad escape in the query' => ['https://example.com/?q=%zz'],
        ];
    }

    /**
     * Values Go's url.Parse refuses, or that have no host: they could never equal a final URL.
     *
     * @return array<string, array{string}>
     */
    public static function refusedFinalUrls(): array
    {
        return [
            'user info and no host' => ['https://user@/cart'],
            'port not a number' => ['https://shop.example.com:abc/cart'],
            'bad escape in the path' => ['https://shop.example.com/%zz'],
            'bad escape in the fragment' => ['https://shop.example.com/#%zz'],
            'unclosed ip v6 bracket' => ['https://[::1/'],
            'variable as the host' => ['https://${host}/cart'],
            'ascii escape in the host' => ['http://%41'],
            'pipe in the host' => ['http://a|b'],
            'space in the user info' => ['https://u p@example.com/'],
            'bad escape in the user info' => ['https://u%zz@example.com/'],
            'ip v4 in brackets' => ['http://[192.0.2.1]/'],
            'text after the bracket' => ['http://[::1]x/'],
            'bracket inside the host' => ['http://a[::1]/'],
            'empty zone' => ['http://[fe80::1%25]/'],
            'non-ascii escape in the zone' => ['http://[fe80::1%25%c3]/'],
            // Lower-casing the scheme does not make these valid, so the hint is the other method.
            'upper case scheme only' => ['HTTP://'],
            'upper case scheme and a space' => ['HTTP:// x'],
            'upper case scheme and a bad port' => ['HTTPS://shop.example.com:abc/'],
        ];
    }

    #[DataProvider('refusedFinalUrls')]
    public function testFinalUrlsRefused(string $url): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(sprintf(
            'step \'Home\': checkFinalUrl() takes an absolute http(s) URL, got "%1$s"; to check part of the URL, use checkFinalUrlContains(text: "%1$s")',
            $url
        ));

        $this->step()->checkFinalUrl(url: $url);
    }

    #[DataProvider('acceptedFinalUrls')]
    public function testFinalUrlsAccepted(string $url): void
    {
        $this->assertSame([['type' => 'url', 'equals' => $url]], $this->checks($this->step()->checkFinalUrl(url: $url)));
    }

    public function testSameDerivedLabelAcrossTypesIsRefused(): void
    {
        $step = $this->step()->checkBodyContains(text: 'x');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(
            "step 'Home': checkCookieExists(): the label \"body contains \\\"x\\\"\" is already used by checks[0]; set a name: that is unique in the step"
        );

        $step->checkCookieExists(cookie: 'sid', name: 'body contains "x"');
    }

    public function testHeaderChecksThatDifferOnlyInValueNeedNames(): void
    {
        $step = $this->step()
            ->checkHeader(header: 'Authorization', value: 'Bearer a', name: 'a')
            ->checkHeader(header: 'Authorization', value: 'Bearer b', name: 'b')
            ->checkHeader(header: 'Authorization', value: 'Bearer c');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(
            "step 'Home': checkHeader(): the label \"header Authorization equals\" is already used by checks[2]"
        );

        $step->checkHeader(header: 'Authorization', value: 'Bearer d');
    }

    public function testLongNamesAreShortenedInTheDuplicateMessage(): void
    {
        $long = str_repeat('a', 200);
        $step = $this->step()->checkBodyEmpty(name: $long);

        try {
            $step->checkCookieExists(cookie: 'sid', name: $long);
            $this->fail('duplicate accepted');
        } catch (ConfigException $e) {
            $this->assertSame(
                "step 'Home': checkCookieExists(): the label \"" . str_repeat('a', 128) . '..." is already used by checks[0]; set a name: that is unique in the step',
                $e->getMessage()
            );
        }
    }

    public function testLongNamesAreCutOnAUtf8Boundary(): void
    {
        // 127 bytes of 'a' then a 2-byte character: the cut at 128 steps back to 127.
        $long = str_repeat('a', 127) . str_repeat("\u{00E9}", 10);
        $step = $this->step()->checkBodyEmpty(name: $long);

        try {
            $step->checkCookieExists(cookie: 'sid', name: $long);
            $this->fail('duplicate accepted');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('the label "' . str_repeat('a', 127) . '..." is already used', $e->getMessage());
        }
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
        $size = 'checkBodySize() below: must be a whole number of bytes, or a number and a unit '
            . '(b, kb, mb, gb, kib, mib or gib) such as "50kb", got ';
        $time = 'checkResponseTime() below: must be a number and a unit (us, ms, s or m) such as "500ms" or "1.5s", got ';

        return [
            // The five words.
            'no word, size' => [
                static fn (Step $s) => $s->checkBodySize(),
                'checkBodySize() needs ' . self::WORDS,
            ],
            'no word, time' => [
                static fn (Step $s) => $s->checkResponseTime(name: 'fast'),
                'checkResponseTime() needs ' . self::WORDS,
            ],
            'two words' => [
                static fn (Step $s) => $s->checkResponseTime(below: '1s', above: '1ms'),
                'checkResponseTime() takes only ' . self::WORDS . ', got below: and above:',
            ],
            'three words with zeros' => [
                static fn (Step $s) => $s->checkBodySize(below: 10, atMost: 0, exactly: 0),
                'checkBodySize() takes only ' . self::WORDS . ', got below:, atMost: and exactly:',
            ],
            'operator in the value' => [
                static fn (Step $s) => $s->checkBodySize(below: '< 5'),
                'checkBodySize() below: takes the value without an operator, such as "5"; the word sets the operator, got "< 5"',
            ],
            'operator in a time' => [
                static fn (Step $s) => $s->checkResponseTime(atLeast: '>=500ms'),
                'checkResponseTime() atLeast: takes the value without an operator, such as "500ms"; the word sets the operator, got ">=500ms"',
            ],
            // Values that can never pass.
            'below int 0' => [
                static fn (Step $s) => $s->checkBodySize(below: 0),
                'checkBodySize() below: 0 can never pass; use a value above zero',
            ],
            'below 0b' => [
                static fn (Step $s) => $s->checkBodySize(below: '0b'),
                'checkBodySize() below: "0b" can never pass; use a value above zero',
            ],
            'below 0.00kb' => [
                static fn (Step $s) => $s->checkBodySize(below: '0.00kb'),
                'checkBodySize() below: "0.00kb" can never pass; use a value above zero',
            ],
            'below 0ms' => [
                static fn (Step $s) => $s->checkResponseTime(below: '0ms'),
                'checkResponseTime() below: "0ms" can never pass; use a value above zero',
            ],
            'below 0.0s' => [
                static fn (Step $s) => $s->checkResponseTime(below: '0.0s'),
                'checkResponseTime() below: "0.0s" can never pass; use a value above zero',
            ],
            'below a zero Duration' => [
                static fn (Step $s) => $s->checkResponseTime(below: Duration::seconds(0)),
                'checkResponseTime() below: "0ms" can never pass; use a value above zero',
            ],
            // Sizes.
            'negative int size' => [
                static fn (Step $s) => $s->checkBodySize(below: -1),
                'checkBodySize() below: must be 0 or more bytes, got -1',
            ],
            'size with hours' => [static fn (Step $s) => $s->checkBodySize(below: '1h'), $size . '"1h"'],
            'size with a space' => [static fn (Step $s) => $s->checkBodySize(below: '1 kb'), $size . '"1 kb"'],
            'size with a newline' => [static fn (Step $s) => $s->checkBodySize(below: "1kb\n"), $size . '"1kb\n"'],
            'size with arabic-indic digits' => [static fn (Step $s) => $s->checkBodySize(below: "\u{0663}kb"), $size . "\"\u{0663}kb\""],
            'size with a kelvin sign' => [static fn (Step $s) => $s->checkBodySize(below: "1\u{212A}b"), $size . "\"1\u{212A}b\""],
            'negative size string' => [static fn (Step $s) => $s->checkBodySize(below: '-1kb'), $size . '"-1kb"'],
            'empty size' => [static fn (Step $s) => $s->checkBodySize(below: ''), $size . '""'],
            'fraction of a byte' => [
                static fn (Step $s) => $s->checkBodySize(below: '1.5'),
                'checkBodySize() below: must be a whole number of bytes, got "1.5"',
            ],
            'fraction of a byte with b' => [
                static fn (Step $s) => $s->checkBodySize(below: '1.5B'),
                'checkBodySize() below: must be a whole number of bytes, got "1.5B"',
            ],
            'kb fraction of a byte' => [
                static fn (Step $s) => $s->checkBodySize(below: '1.0005kb'),
                'checkBodySize() below: must be a whole number of bytes, got "1.0005kb"',
            ],
            // Durations.
            'hours' => [static fn (Step $s) => $s->checkResponseTime(below: '1h'), $time . '"1h"; write hours as minutes, such as "60m"'],
            'go form' => [static fn (Step $s) => $s->checkResponseTime(below: '1m30s'), $time . '"1m30s"; write one number and one unit, such as "90s"'],
            'space before the unit' => [static fn (Step $s) => $s->checkResponseTime(below: '500 ms'), $time . '"500 ms"; remove the space between the number and its unit'],
            'no unit' => [static fn (Step $s) => $s->checkResponseTime(below: '500'), $time . '"500"; did you mean "500ms"?'],
            'negative' => [static fn (Step $s) => $s->checkResponseTime(below: '-5ms'), $time . '"-5ms"'],
            'exponent' => [static fn (Step $s) => $s->checkResponseTime(below: '1e3ms'), $time . '"1e3ms"'],
            'leading dot' => [static fn (Step $s) => $s->checkResponseTime(below: '.5s'), $time . '".5s"'],
            'nanoseconds' => [static fn (Step $s) => $s->checkResponseTime(below: '5ns'), $time . '"5ns"'],
            'arabic-indic digits' => [static fn (Step $s) => $s->checkResponseTime(below: "\u{0665}\u{0660}\u{0660}ms"), $time . "\"\u{0665}\u{0660}\u{0660}ms\""],
            'trailing newline' => [static fn (Step $s) => $s->checkResponseTime(below: "500ms\n"), $time . '"500ms\n"'],
            'greek capital mu' => [static fn (Step $s) => $s->checkResponseTime(below: "1\u{039C}s"), $time . "\"1\u{039C}s\""],
            'empty duration' => [static fn (Step $s) => $s->checkResponseTime(below: ''), $time . '""'],
            // Empty values that mean no operator, or that every value contains.
            'empty header contains' => [
                static fn (Step $s) => $s->checkHeaderContains(header: 'X', text: ''),
                'checkHeaderContains() text must not be empty',
            ],
            'empty header pattern' => [
                static fn (Step $s) => $s->checkHeaderMatches(header: 'X', pattern: ''),
                'checkHeaderMatches() pattern must not be empty',
            ],
            'empty body contains' => [static fn (Step $s) => $s->checkBodyContains(text: ''), 'checkBodyContains() text must not be empty'],
            'empty body not contains' => [static fn (Step $s) => $s->checkBodyNotContains(text: ''), 'checkBodyNotContains() text must not be empty'],
            'empty body pattern' => [static fn (Step $s) => $s->checkBodyMatches(pattern: ''), 'checkBodyMatches() pattern must not be empty'],
            'empty url contains' => [static fn (Step $s) => $s->checkFinalUrlContains(text: ''), 'checkFinalUrlContains() text must not be empty'],
            'empty url pattern' => [static fn (Step $s) => $s->checkFinalUrlMatches(pattern: ''), 'checkFinalUrlMatches() pattern must not be empty'],
            // Header names.
            'empty header' => [
                static fn (Step $s) => $s->checkHeaderExists(header: ''),
                'checkHeaderExists() header is blank; pass a header name such as "Content-Type"',
            ],
            'blank header' => [
                static fn (Step $s) => $s->checkHeader(header: " \u{3000}", value: 'x'),
                'checkHeader() header is blank; pass a header name such as "Content-Type"',
            ],
            'header with a newline' => [
                static fn (Step $s) => $s->checkHeaderExists(header: "X-Id\n"),
                'checkHeaderExists() header "X-Id\n" is not a header name; use letters, digits and !#$%&\'*+-.^_`|~ only',
            ],
            'header with a colon' => [
                static fn (Step $s) => $s->checkHeaderContains(header: 'Content-Type:', text: 'json'),
                'checkHeaderContains() header "Content-Type:" is not a header name; use letters, digits and !#$%&\'*+-.^_`|~ only',
            ],
            'header with a space' => [
                static fn (Step $s) => $s->checkHeaderMatches(header: 'Content Type', pattern: 'json'),
                'checkHeaderMatches() header "Content Type" is not a header name; use letters, digits and !#$%&\'*+-.^_`|~ only',
            ],
            'non-ASCII header' => [
                static fn (Step $s) => $s->checkHeaderExists(header: "X-\u{00E9}"),
                "checkHeaderExists() header \"X-\u{00E9}\" is not a header name; use letters, digits and !#\$%&'*+-.^_`|~ only",
            ],
            // Cookie names.
            'empty cookie' => [
                static fn (Step $s) => $s->checkCookieExists(cookie: ''),
                'checkCookieExists() cookie is blank; pass a cookie name such as "session"',
            ],
            'blank cookie' => [
                static fn (Step $s) => $s->checkCookieExists(cookie: "\t"),
                'checkCookieExists() cookie is blank; pass a cookie name such as "session"',
            ],
            'cookie with a newline' => [
                static fn (Step $s) => $s->checkCookieExists(cookie: "sid\n"),
                'checkCookieExists() cookie "sid\n" is not a cookie name; use letters, digits and !#$%&\'*+-.^_`|~ only',
            ],
            'cookie with =' => [
                static fn (Step $s) => $s->checkCookieExists(cookie: 'sid=1'),
                'checkCookieExists() cookie "sid=1" is not a cookie name; use letters, digits and !#$%&\'*+-.^_`|~ only',
            ],
            'cookie with a space' => [
                static fn (Step $s) => $s->checkCookieExists(cookie: 'sid '),
                'checkCookieExists() cookie "sid " is not a cookie name; use letters, digits and !#$%&\'*+-.^_`|~ only',
            ],
            // Final URL.
            'path as final url' => [
                static fn (Step $s) => $s->checkFinalUrl(url: '/cart'),
                'checkFinalUrl() takes an absolute http(s) URL, got "/cart"; to check part of the URL, use checkFinalUrlContains(text: "/cart")',
            ],
            'variable as final url' => [
                static fn (Step $s) => $s->checkFinalUrl(url: '${base}/cart'),
                'checkFinalUrl() takes an absolute http(s) URL, got "${base}/cart"; to check part of the URL, use checkFinalUrlContains(text: "${base}/cart")',
            ],
            'scheme only' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https://'),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://"; to check part of the URL, use checkFinalUrlContains(text: "https://")',
            ],
            'ftp url' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'ftp://example.com/'),
                'checkFinalUrl() takes an absolute http(s) URL, got "ftp://example.com/"; to check part of the URL, use checkFinalUrlContains(text: "ftp://example.com/")',
            ],
            'empty final url' => [
                static fn (Step $s) => $s->checkFinalUrl(url: ''),
                'checkFinalUrl() takes an absolute http(s) URL, got ""; to check part of the URL, use checkFinalUrlContains(text: "")',
            ],
            'space as the host' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https:// '),
                'checkFinalUrl() takes an absolute http(s) URL, got "https:// "; to check part of the URL, use checkFinalUrlContains(text: "https:// ")',
            ],
            'query with no host' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https://?x'),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://?x"; to check part of the URL, use checkFinalUrlContains(text: "https://?x")',
            ],
            'path with no host' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https:///cart'),
                'checkFinalUrl() takes an absolute http(s) URL, got "https:///cart"; to check part of the URL, use checkFinalUrlContains(text: "https:///cart")',
            ],
            'space in the host' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https://shop example.com/'),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://shop example.com/"; to check part of the URL, use checkFinalUrlContains(text: "https://shop example.com/")',
            ],
            'control byte in the path' => [
                static fn (Step $s) => $s->checkFinalUrl(url: "https://example.com/cart\n"),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://example.com/cart\\n"; to check part of the URL, use checkFinalUrlContains(text: "https://example.com/cart\\n")',
            ],
            'tab in the query' => [
                static fn (Step $s) => $s->checkFinalUrl(url: "https://example.com/?q=\t"),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://example.com/?q=\\t"; to check part of the URL, use checkFinalUrlContains(text: "https://example.com/?q=\\t")',
            ],
            'upper case scheme' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'HTTP://example.com/'),
                'checkFinalUrl() takes an absolute http(s) URL, got "HTTP://example.com/"; write the scheme in lower case: "http://example.com/"',
            ],
            'mixed case scheme' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'Https://Example.com/Cart'),
                'checkFinalUrl() takes an absolute http(s) URL, got "Https://Example.com/Cart"; write the scheme in lower case: "https://Example.com/Cart"',
            ],
            // Invalid UTF-8 in every string argument.
            'utf8 header' => [static fn (Step $s) => $s->checkHeader(header: "X\xff", value: 'x'), 'checkHeader() header must be valid UTF-8'],
            'utf8 header value' => [static fn (Step $s) => $s->checkHeader(header: 'X', value: "x\xff"), 'checkHeader() value must be valid UTF-8'],
            'utf8 header contains' => [static fn (Step $s) => $s->checkHeaderContains(header: "\xff", text: 'x'), 'checkHeaderContains() header must be valid UTF-8'],
            'utf8 header contains text' => [static fn (Step $s) => $s->checkHeaderContains(header: 'X', text: "\xc3"), 'checkHeaderContains() text must be valid UTF-8'],
            'utf8 header exists' => [static fn (Step $s) => $s->checkHeaderExists(header: "\xff"), 'checkHeaderExists() header must be valid UTF-8'],
            'utf8 header matches' => [static fn (Step $s) => $s->checkHeaderMatches(header: "\xff", pattern: 'x'), 'checkHeaderMatches() header must be valid UTF-8'],
            'utf8 header pattern' => [static fn (Step $s) => $s->checkHeaderMatches(header: 'X', pattern: "\xff"), 'checkHeaderMatches() pattern must be valid UTF-8'],
            'utf8 body equals' => [static fn (Step $s) => $s->checkBodyEquals(body: "\xff"), 'checkBodyEquals() body must be valid UTF-8'],
            'utf8 body contains' => [static fn (Step $s) => $s->checkBodyContains(text: "\xff"), 'checkBodyContains() text must be valid UTF-8'],
            'utf8 body not contains' => [static fn (Step $s) => $s->checkBodyNotContains(text: "\xff"), 'checkBodyNotContains() text must be valid UTF-8'],
            'utf8 body pattern' => [static fn (Step $s) => $s->checkBodyMatches(pattern: "\xff"), 'checkBodyMatches() pattern must be valid UTF-8'],
            'utf8 size' => [static fn (Step $s) => $s->checkBodySize(atMost: "1kb\xff"), 'checkBodySize() atMost: must be valid UTF-8'],
            'utf8 duration' => [static fn (Step $s) => $s->checkResponseTime(exactly: "1\xb5s"), 'checkResponseTime() exactly: must be valid UTF-8'],
            'utf8 final url' => [static fn (Step $s) => $s->checkFinalUrl(url: "https://x/\xff"), 'checkFinalUrl() url must be valid UTF-8'],
            'utf8 url contains' => [static fn (Step $s) => $s->checkFinalUrlContains(text: "\xff"), 'checkFinalUrlContains() text must be valid UTF-8'],
            'utf8 url pattern' => [static fn (Step $s) => $s->checkFinalUrlMatches(pattern: "\xff"), 'checkFinalUrlMatches() pattern must be valid UTF-8'],
            'utf8 cookie' => [static fn (Step $s) => $s->checkCookieExists(cookie: "\xff"), 'checkCookieExists() cookie must be valid UTF-8'],
            'utf8 name' => [static fn (Step $s) => $s->checkBodyEmpty(name: "\xff"), 'checkBodyEmpty() name: must be valid UTF-8'],
            'blank name' => [
                static fn (Step $s) => $s->checkFinalUrlContains(text: '/cart', name: "\u{2028}"),
                'checkFinalUrlContains() name: is blank; leave it out to use the derived label',
            ],
        ];
    }

    /**
     * The definition format reads a ${var} in an expected value as written, so the SDK writes it
     * as given.
     */
    public function testVariablesAreWrittenAsGiven(): void
    {
        $this->assertSame(
            [['type' => 'body', 'contains' => '${token}']],
            $this->checks($this->step()->checkBodyContains(text: '${token}'))
        );
    }

    private function step(): Step
    {
        return (new Step('Home'))->get(self::URL);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function checks(Step $step): array
    {
        $checks = $step->toArray()['checks'] ?? null;
        $this->assertIsArray($checks);

        /** @var list<array<string, mixed>> $checks */
        return $checks;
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
