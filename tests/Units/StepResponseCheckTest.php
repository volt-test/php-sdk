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
     * The hint names a fact about the value and never writes a fixed URL. It never suggests a
     * checkFinalUrlContains() text that could never pass either.
     *
     * @return array<string, array{0: string, 1: string, 2?: string}> the URL, the hint after "; "
     *                                                                or '', and the URL the message
     *                                                                shows when a part is hidden
     */
    public static function refusedFinalUrls(): array
    {
        $variable = 'a ${var} is compared as written, not replaced, so it can\'t stand for the scheme, host or port';
        $escape = 'a % must start a %XX escape, such as %20';
        $space = 'a URL can\'t have white space before its path';
        $slash = 'it has only one slash after the scheme';

        return [
            'user info and no host' => ['https://user@/cart', 'it has no host', 'https:///cart'],
            'port not a number' => ['https://shop.example.com:abc/cart', 'the port must be digits, got "abc"'],
            'port not a number after ip v6' => ['http://[::1]:x/', 'the port must be digits, got "x"'],
            'bad escape in the path' => ['https://shop.example.com/%zz', $escape],
            'bad escape in the fragment' => ['https://shop.example.com/#%zz', 'in the part that is not shown: ' . $escape, 'https://shop.example.com/#...'],
            'bad escape in the user info' => ['https://u%zz@example.com/', 'in the part that is not shown: ' . $escape, 'https://example.com/'],
            'unclosed ip v6 bracket' => ['https://[::1/', ''],
            'variable as the host' => ['https://${host}/cart', $variable . '; to check the path, use checkFinalUrlContains(text: "/cart")'],
            'variable as the port' => ['https://shop.example.com:${port}/cart', $variable . '; to check the path, use checkFinalUrlContains(text: "/cart")'],
            'variable as the host and no path' => ['https://${host}', $variable],
            'variable as the scheme' => ['${scheme}://shop.example.com/cart', $variable],
            'variable and a path with a variable' => ['${base}/orders/${id}', $variable],
            'variable and a query with a variable' => ['${base}/orders?id=${id}', $variable, '${base}/orders?...'],
            // A ${var} in the path is not why these are refused.
            'bad port and a variable in the path' => ['https://shop.example.com:abc/${id}', 'the port must be digits, got "abc"'],
            // A ${var} in the query or fragment is not why these are refused, even before a '/'.
            'bad port and a variable in the query' => ['https://x.com:8a?next=${n}/cart', 'the port must be digits', 'https://x.com:8a?...'],
            'bad port and a variable in the query, no slash' => ['https://x.com:8a?id=${id}', 'the port must be digits', 'https://x.com:8a?...'],
            'bad port and a variable in the fragment' => ['https://x.com:8a#${f}/cart', 'the port must be digits', 'https://x.com:8a#...'],
            'variable in the query and no scheme' => ['shop.example.com?id=${id}/x', 'a ${var} is compared as written, not replaced', 'shop.example.com?...'],
            'variable as the host and a slash in the query' => ['https://${host}?next=/cart', $variable, 'https://${host}?...'],
            // With a scheme added these are accepted but never equal the final URL, so no scheme hint.
            'relative path with a variable' => ['/orders/${id}', 'a ${var} is compared as written, not replaced'],
            'relative path with braces' => ['/cart?q={x}', '', '/cart?...'],
            'relative path with a space' => ['/cart/a b', ''],
            'user info Go escapes and no scheme' => ['a)@shop.example.com/cart', '', 'shop.example.com/cart'],
            'ascii escape in the host' => ['http://%41', ''],
            'pipe in the host' => ['http://a|b', ''],
            // Go does not check escapes in the query, so a bad one there is not the problem.
            'pipe in the host and a bad escape in the query' => ['http://a|b/?q=%zz', '', 'http://a|b/?...'],
            'space in the user info' => ['https://u p@example.com/', 'in the part that is not shown: ' . $space, 'https://example.com/'],
            'no-break space in the user info' => ["https://u\u{00A0}p@example.com/", 'in the part that is not shown: ' . $space, 'https://example.com/'],
            'space in the host and a bad port' => ['http://127.0.0.1 :18x765/cart', $space],
            // Go accepts a non-ASCII space in the host, so the hint names the other problem.
            'no-break space in the host and a bad port' => ["http://127.0.0.1\u{00A0}:18x765/cart", 'the port must be digits, got "18x765"'],
            'user info, no-break space in the host and a bad port' => ["http://user@shop\u{00A0}.x:8a/", 'the port must be digits', "http://shop\u{00A0}.x:8a/"],
            'no-break space in the host and a bad escape' => ["http://shop\u{00A0}.example.com/caf%zz", $escape],
            'ip v4 in brackets' => ['http://[192.0.2.1]/', ''],
            'text after the bracket' => ['http://[::1]x/', ''],
            'bracket inside the host' => ['http://a[::1]/', ''],
            'empty zone' => ['http://[fe80::1%25]/', ''],
            'non-ascii escape in the zone' => ['http://[fe80::1%25%c3]/', ''],
            'no scheme' => ['shop.example.com/cart', 'it has no scheme'],
            'path with non-ascii' => ["/caf\u{00E9}", ''],
            'root path' => ['/', 'it has no scheme or host'],
            'query only' => ['?b', 'it has no scheme or host', '?...'],
            'empty' => ['', 'it has no scheme or host'],
            'port and a path' => [':18765/cart', 'it has no scheme or host'],
            'ip v4 host and no scheme' => ['127.0.0.1:8000/cart', 'it has no scheme'],
            // Two slashes after the host, even an empty one, are more likely a scheme written wrong.
            'two slashes and a host' => ['//example.com/cart', ''],
            'two slashes after the host' => ['shop.example.com//cart', ''],
            'path with a query' => ['/cart?id=5', 'to check part of the URL, use checkFinalUrlContains()', '/cart?...'],
            // Go escapes much of a fragment, so a text with '#' is never suggested.
            'path with a fragment after the query' => ['/cart?a#b', '', '/cart?...'],
            'variable and a fragment after the query' => ['${base}/api?a#b"c', $variable, '${base}/api?...'],
            // Lower-casing the scheme does not make these valid, so the hint names the other problem.
            'upper case scheme only' => ['HTTP://', 'it has no host'],
            'upper case scheme and a space' => ['HTTP:// x', $space],
            'upper case scheme and a bad port' => ['HTTPS://shop.example.com:abc/', 'the port must be digits, got "abc"'],
            // In lower case these are accepted, but Go escapes part of them, so they never equal a final URL.
            'upper case scheme and a path Go escapes' => ["HTTP://127.0.0.1:18765/caf\u{00E9}", ''],
            'upper case scheme and a space in the path' => ['HTTPS://x/a b', ''],
            'upper case scheme and a variable in the path' => ['HTTPS://x/${id}', 'a ${var} is compared as written, not replaced'],
            'upper case scheme' => ['HTTP://example.com/', 'the scheme must be lower case'],
            'upper case scheme and only a port' => ['HTTP://:18765/cart', 'the scheme must be lower case'],
            'upper case scheme and braces in the query' => ['Https://x/q?{a}', '', 'Https://x/q?...'],
            'upper case scheme and a non-ascii host' => ["HTTPS://\u{00E9}.example/", ''],
            'upper case scheme and user info Go escapes' => ['HTTPS://a!@example.com/', '', 'HTTPS://example.com/'],
            'upper case scheme and user info' => ['HTTPS://user:pw@example.com/', 'the scheme must be lower case', 'HTTPS://example.com/'],
            'upper case scheme and an ip v6 host' => ['HTTP://[::1]:8000/cart', 'the scheme must be lower case'],
            // One slash after the scheme: adding https:// would give a host named "https".
            'one slash after the scheme' => ['https:/shop.example.com/cart', $slash],
            'one slash and no path' => ['http:/x', $slash],
            'one slash and a port' => ['http:/shop.example.com:8080/a', $slash],
            'one slash and a path Go escapes' => ['https:/x/a b', ''],
            // With // written these have no host before the port, more likely a typo, so the slash is not named.
            'one slash and only a port' => ['http:/:8080/cart', ''],
            'one slash and an empty port' => ['https:/:?b', '', 'https:/:?...'],
            'one slash, a colon and two slashes' => ['https:/://b', ''],
            'one slash, user info and only a port' => ['http:/u@:8080/x', '', 'http:/:8080/x'],
            'one slash, user info and a host' => ['http:/u@x:80/a', $slash, 'http:/x:80/a'],
            // What is wrong is hidden, or nobody can tell where the password ends.
            'user info with a character Go refuses' => [
                'https://user:p^w@example.com/',
                'in the part that is not shown: a user name or password needs %XX for a character such as ^ or ü',
                'https://example.com/',
            ],
            'a slash in the password' => [
                'https://user:p/w@example.com/',
                'in a password, write "/", "?" and "#" as %2F, %3F and %23',
                'https://...',
            ],
            'one slash and an upper case scheme' => ['HTTPS:/x', ''],
            'one slash after another scheme' => ['ftp:/x', ''],
            'scheme and no slash' => ['https:shop/x', ''],
            'scheme and a number' => ['http:8080/cart', ''],
            'scheme only' => ['https:', ''],
            'empty port and no scheme' => ['localhost:/cart', ''],
            'ip v4 host and an empty port' => ['127.0.0.1:/cart', ''],
            'colon only' => [':', ''],
            // Go reads "localhost" as a scheme here, so the value is not said to have no scheme.
            'host and port and no scheme' => ['localhost:8000/cart', ''],
            // No colon after the scheme: adding https:// would give a host named "https".
            'no colon after the scheme' => ['https//shop.example.com/cart', ''],
            'no colon after http' => ['http//x/a', ''],
            'no colon and an upper case scheme' => ['Https//x/cart', ''],
            'no colon and one slash' => ['http/x', ''],
            // Two slashes after the host are more likely a scheme typo than a path.
            'misspelt scheme and no colon' => ['htps//x/a', ''],
            'dot for the colon' => ['https.//x', ''],
            'host that starts with https' => ['https.example.com/cart', 'it has no scheme'],
        ];
    }

    /**
     * A checkFinalUrlContains() text over 128 bytes would be cut, and a cut text never passes, so
     * the hint drops it.
     *
     * @return array<string, array{string, string}> the URL and the hint after "; "
     */
    public static function longFinalUrlHints(): array
    {
        $variable = 'a ${var} is compared as written, not replaced, so it can\'t stand for the scheme, host or port';
        $path128 = '/' . str_repeat('b', 127);
        $path129 = '/' . str_repeat('b', 128);

        return [
            'variable host, path of 128 bytes' => ['${base}' . $path128, $variable . '; to check the path, use checkFinalUrlContains(text: "' . $path128 . '")'],
            'variable host, path of 129 bytes' => ['${base}' . $path129, $variable . '; to check the path, use checkFinalUrlContains() with it'],
            'variable in the host, path of 129 bytes' => ['https://${h}' . $path129, $variable . '; to check the path, use checkFinalUrlContains() with it'],
            'path of 128 bytes' => [$path128, 'to check part of the URL, use checkFinalUrlContains(text: "' . $path128 . '")'],
            'path of 129 bytes' => [$path129, 'to check part of the URL, use checkFinalUrlContains()'],
        ];
    }

    #[DataProvider('longFinalUrlHints')]
    public function testFinalUrlHintsDropALongSuggestion(string $url, string $hint): void
    {
        try {
            $this->step()->checkFinalUrl(url: $url);
            $this->fail('accepted');
        } catch (ConfigException $e) {
            $this->assertStringEndsWith('; ' . $hint, $e->getMessage());
        }
    }

    #[DataProvider('refusedFinalUrls')]
    public function testFinalUrlsRefused(string $url, string $hint, ?string $shown = null): void
    {
        try {
            $this->step()->checkFinalUrl(url: $url);
            $this->fail('accepted');
        } catch (ConfigException $e) {
            $this->assertSame(
                sprintf('step \'Home\': checkFinalUrl() takes an absolute http(s) URL, got %s%s', Check::quoteShort($shown ?? $url), $hint === '' ? '' : '; ' . $hint),
                $e->getMessage()
            );
        }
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
            'mb fraction of a byte' => [
                static fn (Step $s) => $s->checkBodySize(below: '1.0000001mb'),
                'checkBodySize() below: must be a whole number of bytes, got "1.0000001mb"',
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
                'checkFinalUrl() takes an absolute http(s) URL, got "${base}/cart"; a ${var} is compared as written, not replaced, so it can\'t stand for the scheme, host or port; to check the path, use checkFinalUrlContains(text: "/cart")',
            ],
            'scheme only' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https://'),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://"; it has no host',
            ],
            'ftp url' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'ftp://example.com/'),
                'checkFinalUrl() takes an absolute http(s) URL, got "ftp://example.com/"; only http and https URLs can be a final URL',
            ],
            'empty final url' => [
                static fn (Step $s) => $s->checkFinalUrl(url: ''),
                'checkFinalUrl() takes an absolute http(s) URL, got ""; it has no scheme or host',
            ],
            'space as the host' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https:// '),
                'checkFinalUrl() takes an absolute http(s) URL, got "https:// "; a URL can\'t have white space before its path',
            ],
            'query with no host' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https://?x'),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://?..."; it has no host',
            ],
            'path with no host' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https:///cart'),
                'checkFinalUrl() takes an absolute http(s) URL, got "https:///cart"; it has no host',
            ],
            'space in the host' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'https://shop example.com/'),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://shop example.com/"; a URL can\'t have white space before its path',
            ],
            'control byte in the path' => [
                static fn (Step $s) => $s->checkFinalUrl(url: "https://example.com/cart\n"),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://example.com/cart\\n"; it has a control character, such as a newline or tab',
            ],
            'tab in the query' => [
                static fn (Step $s) => $s->checkFinalUrl(url: "https://example.com/?q=\t"),
                'checkFinalUrl() takes an absolute http(s) URL, got "https://example.com/?..."; in the part that is not shown: it has a control character, such as a newline or tab',
            ],
            'upper case scheme' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'HTTP://example.com/'),
                'checkFinalUrl() takes an absolute http(s) URL, got "HTTP://example.com/"; the scheme must be lower case',
            ],
            'mixed case scheme' => [
                static fn (Step $s) => $s->checkFinalUrl(url: 'Https://Example.com/Cart'),
                'checkFinalUrl() takes an absolute http(s) URL, got "Https://Example.com/Cart"; the scheme must be lower case',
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
