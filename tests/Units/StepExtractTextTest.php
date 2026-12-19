<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\DefinitionJson;
use VoltTest\Exceptions\ConfigException;
use VoltTest\OnFail;
use VoltTest\Pick;
use VoltTest\Step;

/**
 * extractHeader(), extractCookie(), extractRegex() and extractHtml(): the extract entries they
 * write and their refusals (contract v0.10.0 definition/validate.go, Extract in types.go).
 */
class StepExtractTextTest extends TestCase
{
    private const URL = 'https://example.com/';

    private const TOKEN_CHARS = "; use letters, digits and !#\$%&'*+-.^_`|~ only";

    /**
     * @return array<string, array{callable(Step): mixed, string}> the call and the extract entry it writes as JSON
     */
    public static function entries(): array
    {
        return [
            'header' => [
                static fn (Step $s) => $s->extractHeader('sid', 'X-Session-Id'),
                '{"variable_name":"sid","selector":"X-Session-Id","type":"header"}',
            ],
            'header required' => [
                static fn (Step $s) => $s->extractHeader('sid', 'X-Session-Id', required: true),
                '{"variable_name":"sid","selector":"X-Session-Id","type":"header","required":true}',
            ],
            'header required abort' => [
                static fn (Step $s) => $s->extractHeader('sid', 'X-Session-Id', required: true, onFail: OnFail::Abort),
                '{"variable_name":"sid","selector":"X-Session-Id","type":"header","required":true}',
            ],
            'header required fail' => [
                static fn (Step $s) => $s->extractHeader('sid', 'X-Session-Id', required: true, onFail: OnFail::Fail),
                '{"variable_name":"sid","selector":"X-Session-Id","type":"header","required":true,"on_fail":"fail"}',
            ],
            'header required record' => [
                static fn (Step $s) => $s->extractHeader('sid', 'X-Session-Id', true, OnFail::Record),
                '{"variable_name":"sid","selector":"X-Session-Id","type":"header","required":true,"on_fail":"record"}',
            ],
            'cookie' => [
                static fn (Step $s) => $s->extractCookie('session', 'PHPSESSID'),
                '{"variable_name":"session","selector":"PHPSESSID","type":"cookie"}',
            ],
            'cookie required' => [
                static fn (Step $s) => $s->extractCookie('session', 'PHPSESSID', required: true),
                '{"variable_name":"session","selector":"PHPSESSID","type":"cookie","required":true}',
            ],
            'cookie required abort' => [
                static fn (Step $s) => $s->extractCookie('session', 'PHPSESSID', required: true, onFail: OnFail::Abort),
                '{"variable_name":"session","selector":"PHPSESSID","type":"cookie","required":true}',
            ],
            'cookie required fail' => [
                static fn (Step $s) => $s->extractCookie('session', 'PHPSESSID', required: true, onFail: OnFail::Fail),
                '{"variable_name":"session","selector":"PHPSESSID","type":"cookie","required":true,"on_fail":"fail"}',
            ],
            'cookie required record' => [
                static fn (Step $s) => $s->extractCookie('session', 'PHPSESSID', true, OnFail::Record),
                '{"variable_name":"session","selector":"PHPSESSID","type":"cookie","required":true,"on_fail":"record"}',
            ],
            'regex' => [
                static fn (Step $s) => $s->extractRegex('id', 'id=([0-9]+)'),
                '{"variable_name":"id","selector":"id=([0-9]+)","type":"regex"}',
            ],
            'regex with quotes' => [
                static fn (Step $s) => $s->extractRegex('csrf', 'name="_token" value="([^"]+)"'),
                '{"variable_name":"csrf","selector":"name=\"_token\" value=\"([^\"]+)\"","type":"regex"}',
            ],
            'regex pattern as written' => [
                static fn (Step $s) => $s->extractRegex('id', ' id=(\d+) '),
                '{"variable_name":"id","selector":" id=(\\\\d+) ","type":"regex"}',
            ],
            'regex pick first' => [
                static fn (Step $s) => $s->extractRegex('id', 'id=([0-9]+)', Pick::First),
                '{"variable_name":"id","selector":"id=([0-9]+)","type":"regex","pick":"first"}',
            ],
            'regex pick last' => [
                static fn (Step $s) => $s->extractRegex('id', 'id=([0-9]+)', pick: Pick::Last),
                '{"variable_name":"id","selector":"id=([0-9]+)","type":"regex","pick":"last"}',
            ],
            'regex pick random' => [
                static fn (Step $s) => $s->extractRegex('id', 'id=([0-9]+)', pick: Pick::Random),
                '{"variable_name":"id","selector":"id=([0-9]+)","type":"regex","pick":"random"}',
            ],
            'regex pick all' => [
                static fn (Step $s) => $s->extractRegex('ids', 'id=([0-9]+)', pick: Pick::All),
                '{"variable_name":"ids","selector":"id=([0-9]+)","type":"regex","pick":"all"}',
            ],
            'regex required' => [
                static fn (Step $s) => $s->extractRegex('id', 'id=([0-9]+)', required: true),
                '{"variable_name":"id","selector":"id=([0-9]+)","type":"regex","required":true}',
            ],
            'regex required abort' => [
                static fn (Step $s) => $s->extractRegex('id', 'id=([0-9]+)', required: true, onFail: OnFail::Abort),
                '{"variable_name":"id","selector":"id=([0-9]+)","type":"regex","required":true}',
            ],
            'regex required fail' => [
                static fn (Step $s) => $s->extractRegex('id', 'id=([0-9]+)', required: true, onFail: OnFail::Fail),
                '{"variable_name":"id","selector":"id=([0-9]+)","type":"regex","required":true,"on_fail":"fail"}',
            ],
            'regex every option' => [
                static fn (Step $s) => $s->extractRegex('id', 'id=([0-9]+)', Pick::Random, true, OnFail::Record),
                '{"variable_name":"id","selector":"id=([0-9]+)","type":"regex","required":true,"on_fail":"record","pick":"random"}',
            ],
            'html text' => [
                static fn (Step $s) => $s->extractHtml('title', 'h1'),
                '{"variable_name":"title","selector":"h1","type":"html"}',
            ],
            'html attribute, positional as in 1.x' => [
                static fn (Step $s) => $s->extractHtml('id', 'a.product', 'data-id'),
                '{"variable_name":"id","selector":"a.product","attribute":"data-id","type":"html"}',
            ],
            'html attribute named' => [
                static fn (Step $s) => $s->extractHtml('href', 'a.next', attribute: 'href'),
                '{"variable_name":"href","selector":"a.next","attribute":"href","type":"html"}',
            ],
            'html selector and attribute as written' => [
                static fn (Step $s) => $s->extractHtml('v', ' h1 ', ' data-id '),
                '{"variable_name":"v","selector":" h1 ","attribute":" data-id ","type":"html"}',
            ],
            'html pick first' => [
                static fn (Step $s) => $s->extractHtml('name', 'li', pick: Pick::First),
                '{"variable_name":"name","selector":"li","type":"html","pick":"first"}',
            ],
            'html pick last' => [
                static fn (Step $s) => $s->extractHtml('name', 'li', pick: Pick::Last),
                '{"variable_name":"name","selector":"li","type":"html","pick":"last"}',
            ],
            'html pick random' => [
                static fn (Step $s) => $s->extractHtml('name', 'li', pick: Pick::Random),
                '{"variable_name":"name","selector":"li","type":"html","pick":"random"}',
            ],
            'html pick all' => [
                static fn (Step $s) => $s->extractHtml('names', 'li', pick: Pick::All),
                '{"variable_name":"names","selector":"li","type":"html","pick":"all"}',
            ],
            'html attribute pick last' => [
                static fn (Step $s) => $s->extractHtml('id', 'li', 'data-id', Pick::Last),
                '{"variable_name":"id","selector":"li","attribute":"data-id","type":"html","pick":"last"}',
            ],
            'html attribute pick all' => [
                static fn (Step $s) => $s->extractHtml('ids', 'li', attribute: 'data-id', pick: Pick::All),
                '{"variable_name":"ids","selector":"li","attribute":"data-id","type":"html","pick":"all"}',
            ],
            'html required' => [
                static fn (Step $s) => $s->extractHtml('title', 'h1', required: true),
                '{"variable_name":"title","selector":"h1","type":"html","required":true}',
            ],
            'html required abort' => [
                static fn (Step $s) => $s->extractHtml('title', 'h1', required: true, onFail: OnFail::Abort),
                '{"variable_name":"title","selector":"h1","type":"html","required":true}',
            ],
            'html required record' => [
                static fn (Step $s) => $s->extractHtml('title', 'h1', required: true, onFail: OnFail::Record),
                '{"variable_name":"title","selector":"h1","type":"html","required":true,"on_fail":"record"}',
            ],
            'html every option' => [
                static fn (Step $s) => $s->extractHtml('href', 'a.next', 'href', Pick::Last, true, OnFail::Fail),
                '{"variable_name":"href","selector":"a.next","attribute":"href","type":"html","required":true,"on_fail":"fail","pick":"last"}',
            ],
            'variable as written' => [
                static fn (Step $s) => $s->extractHeader(' tök en ', 'X-Id'),
                '{"variable_name":" tök en ","selector":"X-Id","type":"header"}',
            ],
            'cookie variable as written' => [
                static fn (Step $s) => $s->extractCookie(' a ', 'sid'),
                '{"variable_name":" a ","selector":"sid","type":"cookie"}',
            ],
            'regex variable as written' => [
                static fn (Step $s) => $s->extractRegex(' a ', 'x(y)'),
                '{"variable_name":" a ","selector":"x(y)","type":"regex"}',
            ],
            'html variable as written' => [
                static fn (Step $s) => $s->extractHtml(' a ', 'h1'),
                '{"variable_name":" a ","selector":"h1","type":"html"}',
            ],
        ];
    }

    /**
     * @param callable(Step): mixed $call
     */
    #[DataProvider('entries')]
    public function testEachCallWritesItsEntry(callable $call, string $json): void
    {
        $step = $this->step();
        $call($step);

        $this->assertSame('[' . $json . ']', $this->entriesJson($step));
    }

    public function testEntriesKeepTheOrderOfTheCalls(): void
    {
        $step = $this->step()
            ->extractHtml('a', 'h1')
            ->extractJson('b', 'id')
            ->extractCookie('c', 'sid')
            ->extractRegex('d', 'x(y)')
            ->extractHeader('e', 'X-E');

        $this->assertSame(
            ['a', 'b', 'c', 'd', 'e'],
            array_map(static fn (mixed $e): mixed => is_array($e) ? $e['variable_name'] : null, $this->entriesOf($step))
        );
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
        $this->assertArrayNotHasKey('extract', $step->toArray());
    }

    /**
     * @return array<string, array{callable(Step): mixed, string}>
     */
    public static function refusals(): array
    {
        $refusals = [];
        $calls = [
            'extractHeader' => static fn (Step $s, string $v) => $s->extractHeader($v, 'X-Id'),
            'extractCookie' => static fn (Step $s, string $v) => $s->extractCookie($v, 'sid'),
            'extractRegex' => static fn (Step $s, string $v) => $s->extractRegex($v, 'id=(\d+)'),
            'extractHtml' => static fn (Step $s, string $v) => $s->extractHtml($v, 'h1'),
        ];
        foreach ($calls as $method => $call) {
            foreach (['' => 'empty', " \t\u{3000}" => 'blank'] as $variable => $case) {
                $refusals[$method . ' ' . $case . ' variable'] = [
                    static fn (Step $s) => $call($s, (string) $variable),
                    $method . '() variable is blank; pass the name later steps read as ${name}',
                ];
            }
            $refusals[$method . ' invalid UTF-8 variable'] = [
                static fn (Step $s) => $call($s, "a\xff"),
                $method . '() variable must be valid UTF-8',
            ];
        }

        return $refusals + [
            'header invalid UTF-8' => [
                static fn (Step $s) => $s->extractHeader('a', "X-Id\xff"),
                'extractHeader() header must be valid UTF-8',
            ],
            'header empty' => [
                static fn (Step $s) => $s->extractHeader('a', ''),
                'extractHeader() header is blank; pass a header name such as "Content-Type"',
            ],
            'header blank' => [
                static fn (Step $s) => $s->extractHeader('a', " \u{A0}"),
                'extractHeader() header is blank; pass a header name such as "Content-Type"',
            ],
            'header not a token' => [
                static fn (Step $s) => $s->extractHeader('a', 'X Id'),
                'extractHeader() header "X Id" is not a header name' . self::TOKEN_CHARS,
            ],
            'header padded' => [
                static fn (Step $s) => $s->extractHeader('a', ' X-Id '),
                'extractHeader() header " X-Id " is not a header name' . self::TOKEN_CHARS,
            ],
            'header with a colon' => [
                static fn (Step $s) => $s->extractHeader('a', 'X-Id:'),
                'extractHeader() header "X-Id:" is not a header name' . self::TOKEN_CHARS,
            ],
            'header onFail without required' => [
                static fn (Step $s) => $s->extractHeader('a', 'X-Id', onFail: OnFail::Record),
                'extractHeader() onFail: only applies with required: true',
            ],
            'header onFail abort with required false' => [
                static fn (Step $s) => $s->extractHeader('a', 'X-Id', false, OnFail::Abort),
                'extractHeader() onFail: only applies with required: true',
            ],
            'cookie invalid UTF-8' => [
                static fn (Step $s) => $s->extractCookie('a', "sid\xff"),
                'extractCookie() cookie must be valid UTF-8',
            ],
            'cookie empty' => [
                static fn (Step $s) => $s->extractCookie('a', ''),
                'extractCookie() cookie is blank; pass a cookie name such as "session"',
            ],
            'cookie blank' => [
                static fn (Step $s) => $s->extractCookie('a', "\n"),
                'extractCookie() cookie is blank; pass a cookie name such as "session"',
            ],
            'cookie not a token' => [
                static fn (Step $s) => $s->extractCookie('a', 'sid=1'),
                'extractCookie() cookie "sid=1" is not a cookie name' . self::TOKEN_CHARS,
            ],
            'cookie padded' => [
                static fn (Step $s) => $s->extractCookie('a', "\tsid\n"),
                'extractCookie() cookie "\\tsid\\n" is not a cookie name' . self::TOKEN_CHARS,
            ],
            'cookie onFail without required' => [
                static fn (Step $s) => $s->extractCookie('a', 'sid', onFail: OnFail::Fail),
                'extractCookie() onFail: only applies with required: true',
            ],
            'regex invalid UTF-8' => [
                static fn (Step $s) => $s->extractRegex('a', "id=(\xff)"),
                'extractRegex() pattern must be valid UTF-8',
            ],
            'regex empty' => [
                static fn (Step $s) => $s->extractRegex('a', ''),
                'extractRegex() pattern is blank; pass an RE2 pattern whose first capture group holds the value',
            ],
            'regex blank' => [
                static fn (Step $s) => $s->extractRegex('a', " \t\r\n"),
                'extractRegex() pattern is blank; pass an RE2 pattern whose first capture group holds the value',
            ],
            'regex Unicode blank' => [
                static fn (Step $s) => $s->extractRegex('a', "\u{3000}"),
                'extractRegex() pattern is blank; pass an RE2 pattern whose first capture group holds the value',
            ],
            'regex onFail without required' => [
                static fn (Step $s) => $s->extractRegex('a', 'id=(\d+)', Pick::All, onFail: OnFail::Record),
                'extractRegex() onFail: only applies with required: true',
            ],
            'html invalid UTF-8 selector' => [
                static fn (Step $s) => $s->extractHtml('a', "h1\xff"),
                'extractHtml() selector must be valid UTF-8',
            ],
            'html empty selector' => [
                static fn (Step $s) => $s->extractHtml('a', ''),
                'extractHtml() selector is blank; pass a CSS selector such as "h1"',
            ],
            'html blank selector' => [
                static fn (Step $s) => $s->extractHtml('a', "\u{2028}"),
                'extractHtml() selector is blank; pass a CSS selector such as "h1"',
            ],
            'html invalid UTF-8 attribute' => [
                static fn (Step $s) => $s->extractHtml('a', 'h1', "href\xff"),
                'extractHtml() attribute must be valid UTF-8',
            ],
            'html empty attribute' => [
                static fn (Step $s) => $s->extractHtml('a', 'h1', ''),
                'extractHtml() attribute is blank; leave attribute out to read the text',
            ],
            'html blank attribute' => [
                static fn (Step $s) => $s->extractHtml('a', 'h1', attribute: ' '),
                'extractHtml() attribute is blank; leave attribute out to read the text',
            ],
            'html onFail without required' => [
                static fn (Step $s) => $s->extractHtml('a', 'h1', 'href', Pick::Last, false, OnFail::Record),
                'extractHtml() onFail: only applies with required: true',
            ],
            'variable before header' => [
                static fn (Step $s) => $s->extractHeader('', ''),
                'extractHeader() variable is blank; pass the name later steps read as ${name}',
            ],
            'variable before cookie' => [
                static fn (Step $s) => $s->extractCookie('', ''),
                'extractCookie() variable is blank; pass the name later steps read as ${name}',
            ],
            'variable before pattern' => [
                static fn (Step $s) => $s->extractRegex('', ''),
                'extractRegex() variable is blank; pass the name later steps read as ${name}',
            ],
            'variable before selector' => [
                static fn (Step $s) => $s->extractHtml('', '', ''),
                'extractHtml() variable is blank; pass the name later steps read as ${name}',
            ],
            'selector before attribute' => [
                static fn (Step $s) => $s->extractHtml('a', '', ''),
                'extractHtml() selector is blank; pass a CSS selector such as "h1"',
            ],
            'attribute before onFail' => [
                static fn (Step $s) => $s->extractHtml('a', 'h1', '', onFail: OnFail::Record),
                'extractHtml() attribute is blank; leave attribute out to read the text',
            ],
        ];
    }

    /**
     * A required extractor is a check labelled "extract <variable>", whichever method adds it.
     *
     * @return array<string, array{callable(Step): mixed, string}>
     */
    public static function labelClashes(): array
    {
        return [
            'header after a check' => [
                static fn (Step $s) => $s->checkStatus(200, name: 'extract sid')->extractHeader('sid', 'X-Sid', required: true),
                'extractHeader(): the label "extract sid" is already used by checks[0]; give that check another name',
            ],
            'cookie after a check' => [
                static fn (Step $s) => $s->checkStatus(200, name: 'extract sid')->extractCookie('sid', 'sid', required: true),
                'extractCookie(): the label "extract sid" is already used by checks[0]; give that check another name',
            ],
            'regex after a required json extractor' => [
                static fn (Step $s) => $s->extractJson('id', 'id', required: true)->extractRegex('id', 'id=(\d+)', required: true),
                'extractRegex(): the label "extract id" is already used by extract[0]; a step can have one required extractor per variable',
            ],
            'html after a required regex extractor' => [
                static fn (Step $s) => $s->extractHeader('x', 'X-X')->extractRegex('id', 'id=(\d+)', required: true)
                    ->extractHtml('id', 'h1', required: true),
                'extractHtml(): the label "extract id" is already used by extract[1]; a step can have one required extractor per variable',
            ],
            'check after a required cookie extractor' => [
                static fn (Step $s) => $s->extractCookie('sid', 'sid', required: true)->checkStatus(200, name: 'extract sid'),
                'checkStatus(): the label "extract sid" is already used by extract[0]; set a name: that is unique in the step',
            ],
            'check after a required html extractor' => [
                static fn (Step $s) => $s->extractRegex('t', 'x(y)')->extractHtml('t', 'h1', required: true)->checkStatus(200, name: 'extract t'),
                'checkStatus(): the label "extract t" is already used by extract[1]; set a name: that is unique in the step',
            ],
        ];
    }

    /**
     * @param callable(Step): mixed $call
     */
    #[DataProvider('labelClashes')]
    public function testRequiredLabelsAreUniqueAcrossMethods(callable $call, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Home': " . $message);

        $call($this->step());
    }

    public function testNotRequiredExtractorsOfOneVariableAreAllKept(): void
    {
        $step = $this->step()
            ->checkStatus(200, name: 'extract v')
            ->extractHeader('v', 'X-V')
            ->extractCookie('v', 'v')
            ->extractRegex('v', 'v=(\d+)')
            ->extractHtml('v', 'h1', 'title');

        $this->assertCount(4, $this->entriesOf($step));
    }

    /**
     * The contract refuses pick on header and cookie extractors; the methods don't take it.
     *
     * @return array<string, array{string, bool}>
     */
    public static function pickParameters(): array
    {
        return [
            'extractHeader' => ['extractHeader', false],
            'extractCookie' => ['extractCookie', false],
            'extractRegex' => ['extractRegex', true],
            'extractHtml' => ['extractHtml', true],
            'extractJson' => ['extractJson', true],
        ];
    }

    #[DataProvider('pickParameters')]
    public function testPickIsAParameterOnlyWhereTheContractTakesIt(string $method, bool $takesPick): void
    {
        $names = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            (new \ReflectionMethod(Step::class, $method))->getParameters()
        );

        $this->assertSame($takesPick, in_array('pick', $names, true), $method . '(' . implode(', ', $names) . ')');
    }

    public function testParameterOrder(): void
    {
        $order = [];
        foreach (['extractHeader', 'extractCookie', 'extractRegex', 'extractHtml'] as $method) {
            $order[$method] = array_map(
                static fn (\ReflectionParameter $p): string => $p->getName(),
                (new \ReflectionMethod(Step::class, $method))->getParameters()
            );
        }

        $this->assertSame([
            'extractHeader' => ['variable', 'header', 'required', 'onFail'],
            'extractCookie' => ['variable', 'cookie', 'required', 'onFail'],
            'extractRegex' => ['variable', 'pattern', 'pick', 'required', 'onFail'],
            'extractHtml' => ['variable', 'selector', 'attribute', 'pick', 'required', 'onFail'],
        ], $order);
    }

    private function step(): Step
    {
        return (new Step('Home'))->get(self::URL);
    }

    /**
     * @return array<mixed>
     */
    private function entriesOf(Step $step): array
    {
        $extract = $step->toArray()['extract'] ?? null;
        $this->assertIsArray($extract);

        return $extract;
    }

    private function entriesJson(Step $step): string
    {
        return DefinitionJson::encode($this->entriesOf($step));
    }
}
