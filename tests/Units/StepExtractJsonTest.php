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
 * extractJson(): the extract entries it writes, its refusals and the label rules it shares with
 * checks (checkLabels in the contract's definition/validate_check.go).
 */
class StepExtractJsonTest extends TestCase
{
    private const URL = 'https://example.com/';

    private const GRAMMAR = ' is not a supported JSON path: use $.key, $.key[0], $.a.b[1].c, $.items[*].id, $[0] or $[*], '
        . 'where a key before [N] or [*] uses only letters, digits, _ and - (no white space, filters, bracket keys, negative or chained indexes)';

    /**
     * @return array<string, array{callable(Step): mixed, string}> the call and the extract entry it writes as JSON
     */
    public static function entries(): array
    {
        return [
            'plain' => [
                static fn (Step $s) => $s->extractJson('token', 'data.token'),
                '{"variable_name":"token","selector":"$.data.token","type":"json"}',
            ],
            'pick first' => [
                static fn (Step $s) => $s->extractJson('id', 'items[*].id', pick: Pick::First),
                '{"variable_name":"id","selector":"$.items[*].id","type":"json","pick":"first"}',
            ],
            'pick last' => [
                static fn (Step $s) => $s->extractJson('id', 'items[*].id', pick: Pick::Last),
                '{"variable_name":"id","selector":"$.items[*].id","type":"json","pick":"last"}',
            ],
            'pick random' => [
                static fn (Step $s) => $s->extractJson('id', 'items[*].id', pick: Pick::Random),
                '{"variable_name":"id","selector":"$.items[*].id","type":"json","pick":"random"}',
            ],
            'pick all' => [
                static fn (Step $s) => $s->extractJson('ids', 'items[*].id', pick: Pick::All),
                '{"variable_name":"ids","selector":"$.items[*].id","type":"json","pick":"all"}',
            ],
            'required' => [
                static fn (Step $s) => $s->extractJson('token', 'data.token', required: true),
                '{"variable_name":"token","selector":"$.data.token","type":"json","required":true}',
            ],
            'required abort' => [
                static fn (Step $s) => $s->extractJson('token', 'data.token', required: true, onFail: OnFail::Abort),
                '{"variable_name":"token","selector":"$.data.token","type":"json","required":true}',
            ],
            'required fail' => [
                static fn (Step $s) => $s->extractJson('token', 'data.token', required: true, onFail: OnFail::Fail),
                '{"variable_name":"token","selector":"$.data.token","type":"json","required":true,"on_fail":"fail"}',
            ],
            'required record' => [
                static fn (Step $s) => $s->extractJson('token', 'data.token', required: true, onFail: OnFail::Record),
                '{"variable_name":"token","selector":"$.data.token","type":"json","required":true,"on_fail":"record"}',
            ],
            'every option' => [
                static fn (Step $s) => $s->extractJson('product_id', 'items[*].id', pick: Pick::Random, required: true, onFail: OnFail::Record),
                '{"variable_name":"product_id","selector":"$.items[*].id","type":"json","required":true,"on_fail":"record","pick":"random"}',
            ],
            'top-level list' => [
                static fn (Step $s) => $s->extractJson('id', '[0].id'),
                '{"variable_name":"id","selector":"$[0].id","type":"json"}',
            ],
            'top-level list wildcard' => [
                static fn (Step $s) => $s->extractJson('id', '[*].id', pick: Pick::Last),
                '{"variable_name":"id","selector":"$[*].id","type":"json","pick":"last"}',
            ],
            'document index with prefix' => [
                static fn (Step $s) => $s->extractJson('id', '$[1]'),
                '{"variable_name":"id","selector":"$[1]","type":"json"}',
            ],
            'variable as written' => [
                static fn (Step $s) => $s->extractJson(' tök en ', 'id'),
                '{"variable_name":" tök en ","selector":"$.id","type":"json"}',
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

    public function testPathsWithAndWithoutThePrefixWriteTheSameDefinition(): void
    {
        $this->assertSame(
            $this->entriesJson($this->step()->extractJson('token', '$.data.token', pick: Pick::All, required: true)),
            $this->entriesJson($this->step()->extractJson('token', 'data.token', pick: Pick::All, required: true))
        );
        $this->assertSame(
            $this->entriesJson($this->step()->extractJson('id', '$[0].id')),
            $this->entriesJson($this->step()->extractJson('id', '[0].id'))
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
        return [
            'empty variable' => [
                static fn (Step $s) => $s->extractJson('', 'id'),
                'extractJson() variable is blank; pass the name later steps read as ${name}',
            ],
            'blank variable' => [
                static fn (Step $s) => $s->extractJson(" \t\u{3000}", 'id'),
                'extractJson() variable is blank; pass the name later steps read as ${name}',
            ],
            'invalid UTF-8 variable' => [
                static fn (Step $s) => $s->extractJson("a\xff", 'id'),
                'extractJson() variable must be valid UTF-8',
            ],
            'invalid UTF-8 path' => [
                static fn (Step $s) => $s->extractJson('a', "id\xff"),
                'extractJson() path must be valid UTF-8',
            ],
            'empty path' => [
                static fn (Step $s) => $s->extractJson('a', ''),
                'extractJson() path ""' . self::GRAMMAR,
            ],
            'whole document' => [
                static fn (Step $s) => $s->extractJson('a', '$'),
                'extractJson() path "$"' . self::GRAMMAR,
            ],
            'filter' => [
                static fn (Step $s) => $s->extractJson('a', 'items[?(@.id)]'),
                'extractJson() path "items[?(@.id)]"' . self::GRAMMAR,
            ],
            'chained index' => [
                static fn (Step $s) => $s->extractJson('a', '[0][1]'),
                'extractJson() path "[0][1]"' . self::GRAMMAR,
            ],
            'onFail record without required' => [
                static fn (Step $s) => $s->extractJson('a', 'id', onFail: OnFail::Record),
                'extractJson() onFail: only applies with required: true',
            ],
            'onFail fail without required' => [
                static fn (Step $s) => $s->extractJson('a', 'id', onFail: OnFail::Fail),
                'extractJson() onFail: only applies with required: true',
            ],
            'onFail abort without required' => [
                static fn (Step $s) => $s->extractJson('a', 'id', required: false, onFail: OnFail::Abort),
                'extractJson() onFail: only applies with required: true',
            ],
        ];
    }

    public function testCheckAfterRequiredExtractorWithTheLabelIsRefused(): void
    {
        $step = $this->step()->extractHeader('sid', 'X-Sid')->extractJson('token', 'token', required: true);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(
            "step 'Home': checkJsonExists(): the label \"extract token\" is already used by extract[1]; set a name: that is unique in the step"
        );

        $step->checkJsonExists('token', name: 'extract token');
    }

    public function testRequiredExtractorAfterCheckWithTheLabelIsRefused(): void
    {
        $step = $this->step()->checkStatus(200)->checkJsonExists('token', name: 'extract token');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(
            "step 'Home': extractJson(): the label \"extract token\" is already used by checks[1]; give that check another name"
        );

        $step->extractJson('token', 'token', required: true);
    }

    public function testSecondRequiredExtractorForAVariableIsRefused(): void
    {
        $step = $this->step()->extractJson('token', 'a', required: true);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(
            "step 'Home': extractJson(): the label \"extract token\" is already used by extract[0]; a step can have one required extractor per variable"
        );

        $step->extractJson('token', 'b', required: true);
    }

    /**
     * The contract compares labels byte for byte and counts only required extractors, so none of
     * these share a label.
     *
     * @return array<string, array{callable(Step): mixed, int}> the calls and how many extract entries they write
     */
    public static function allowedLabels(): array
    {
        return [
            'two extractors for one variable' => [
                static fn (Step $s) => $s->extractJson('token', 'a')->extractJson('token', 'b'),
                2,
            ],
            'required and not required for one variable' => [
                static fn (Step $s) => $s->extractJson('token', 'a', required: true)->extractJson('token', 'b'),
                2,
            ],
            'not required and required for one variable' => [
                static fn (Step $s) => $s->extractJson('token', 'a')->extractJson('token', 'b', required: true),
                2,
            ],
            'not required next to a check with the label' => [
                static fn (Step $s) => $s->checkJsonExists('x', name: 'extract x')->extractJson('x', 'x'),
                1,
            ],
            'check with the label after a not required extractor' => [
                static fn (Step $s) => $s->extractJson('x', 'x')->checkJsonExists('x', name: 'extract x'),
                1,
            ],
            'check label in another case' => [
                static fn (Step $s) => $s->extractJson('token', 'a', required: true)->checkJsonExists('a', name: 'Extract token'),
                1,
            ],
            'variable in another case' => [
                static fn (Step $s) => $s->extractJson('Token', 'a', required: true)->checkJsonExists('a', name: 'extract token'),
                1,
            ],
            'check label in another case before the extractor' => [
                static fn (Step $s) => $s->checkJsonExists('a', name: 'Extract token')->extractJson('token', 'a', required: true),
                1,
            ],
            'check label with two spaces' => [
                static fn (Step $s) => $s->checkJsonExists('a', name: 'extract  token')->extractJson('token', 'a', required: true),
                1,
            ],
            'variable with two spaces' => [
                static fn (Step $s) => $s->extractJson('my  var', 'a', required: true)->checkJsonExists('a', name: 'extract my var'),
                1,
            ],
            'variable with a trailing space' => [
                static fn (Step $s) => $s->extractJson('token', 'a', required: true)->extractJson('token ', 'b', required: true),
                2,
            ],
            'required variables in another case' => [
                static fn (Step $s) => $s->extractJson('token', 'a', required: true)->extractJson('Token', 'b', required: true),
                2,
            ],
            'required variables with two spaces and one' => [
                static fn (Step $s) => $s->extractJson('my  var', 'a', required: true)->extractJson('my var', 'b', required: true),
                2,
            ],
        ];
    }

    /**
     * @param callable(Step): mixed $call
     */
    #[DataProvider('allowedLabels')]
    public function testLabelsAreComparedExactly(callable $call, int $extracts): void
    {
        $step = $this->step();
        $call($step);

        $this->assertCount($extracts, $this->entriesOf($step));
    }

    /**
     * Check paths keep their grammar and messages: no list index at the start, no wildcard.
     */
    public function testCheckPathsAreUnchanged(): void
    {
        try {
            $this->step()->checkJson('[0].id', 1);
            $this->fail('checkJson accepted [0].id');
        } catch (ConfigException $e) {
            $this->assertSame(
                "step 'Home': checkJson() path \"[0].id\": a check path can't start with a list index, like [0].id; "
                . 'start with the key that holds the list, such as "$.items[0].id"',
                $e->getMessage()
            );
        }

        try {
            $this->step()->checkJsonExists('items[*].id');
            $this->fail('checkJsonExists accepted items[*].id');
        } catch (ConfigException $e) {
            $this->assertSame(
                "step 'Home': checkJsonExists() path \"items[*].id\" is not a supported JSON path: use \$.key, \$.key[0] or \$.a.b[1].c, "
                . 'where a key before [N] uses only letters, digits, _ and - (no white space, wildcards, filters, bracket keys, negative or chained indexes)',
                $e->getMessage()
            );
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function removedClasses(): array
    {
        return [
            'JsonExtractor' => ['VoltTest\\Extractors\\JsonExtractor'],
            'InvalidJsonPathException' => ['VoltTest\\Exceptions\\InvalidJsonPathException'],
            'HeaderExtractor' => ['VoltTest\\Extractors\\HeaderExtractor'],
            'CookieExtractor' => ['VoltTest\\Extractors\\CookieExtractor'],
            'RegexExtractor' => ['VoltTest\\Extractors\\RegexExtractor'],
            'HtmlExtractor' => ['VoltTest\\Extractors\\HtmlExtractor'],
            'InvalidRegexException' => ['VoltTest\\Exceptions\\InvalidRegexException'],
        ];
    }

    #[DataProvider('removedClasses')]
    public function testOneXClassIsGone(string $class): void
    {
        $this->assertFalse(class_exists($class), $class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function removedMethods(): array
    {
        return [
            'extractFromJson' => ['extractFromJson'],
            'extractFromCookie' => ['extractFromCookie'],
            'extractFromHeader' => ['extractFromHeader'],
            'extractFromRegex' => ['extractFromRegex'],
            'extractFromHtml' => ['extractFromHtml'],
        ];
    }

    #[DataProvider('removedMethods')]
    public function testOneXMethodIsGone(string $method): void
    {
        $this->assertFalse((new \ReflectionClass(Step::class))->hasMethod($method), $method);
    }

    public function testOneXExtractorInterfaceIsGone(): void
    {
        // class_exists() is false for an interface, so it can't prove this.
        $this->assertFalse(interface_exists('VoltTest\\Extractors\\Extractor'));
    }

    public function testExtractIsTheOnlyExtractorClass(): void
    {
        $files = scandir(dirname(__DIR__, 2) . '/src/Extractors');
        $this->assertIsArray($files);

        $this->assertSame(['Extract.php'], array_values(array_diff($files, ['.', '..'])));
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
