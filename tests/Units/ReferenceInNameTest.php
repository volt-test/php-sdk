<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\File;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * The engine replaces ${...} in values, and uses a name, a CSS selector, an attribute and a JSON path
 * as written. The methods of Step refuse one there; a definition in the format may have it.
 */
class ReferenceInNameTest extends TestCase
{
    /**
     * @return iterable<string, array{\Closure(Step): mixed, string}>
     */
    public static function refused(): iterable
    {
        $text = '; write the form as text, such as body(\'cart%5B${id}%5D%5Bqty%5D=3\', contentType: \'application/x-www-form-urlencoded\')';
        yield 'form()' => [static fn (Step $s) => $s->form(['a' => '1', 'cart[${id}][qty]' => 3]), 'form() field name', 'cart[${id}][qty]', $text];
        yield 'form() with a wrong value' => [static fn (Step $s) => $s->form(['${id}' => []]), 'form() field name', '${id}', $text];

        $json = '; write the body as a JSON string, such as json(\'{"items":{"${id}":2}}\')';
        yield 'json()' => [static fn (Step $s) => $s->json(['${id}' => 2]), 'json() key in body', '${id}', $json];
        yield 'json() with a key in a list' => [
            static fn (Step $s) => $s->json(['items' => [1, ['x-${id}' => 2]]]),
            "json() key in body['items'][1]",
            'x-${id}',
            $json,
        ];
        yield 'json() with a key in an object' => [
            static fn (Step $s) => $s->json(['a' => (object) ['b' => (object) ['${id}' => null]]]),
            "json() key in body['a']['b']",
            '${id}',
            $json,
        ];

        yield 'multipart() field' => [static fn (Step $s) => $s->multipart(['f[${id}]' => 'x']), 'multipart() field name', 'f[${id}]', '; use a fixed name'];
        yield 'multipart() file' => [static fn (Step $s) => $s->multipart(files: ['f[${id}]' => 'a.png']), 'multipart() field name of a file', 'f[${id}]', '; use a fixed name'];

        $selector = '; use a fixed selector, or look for the text with $step->assert("body contains (\'cart[\' + id + \'][qty]\')", name: \'...\')';
        yield 'checkHtmlExists()' => [static fn (Step $s) => $s->checkHtmlExists('#row-${id}'), 'checkHtmlExists() selector', '#row-${id}', $selector];
        yield 'checkHtmlText()' => [static fn (Step $s) => $s->checkHtmlText('#row-${id}', 'x'), 'checkHtmlText() selector', '#row-${id}', $selector];
        yield 'extractHtml()' => [static fn (Step $s) => $s->extractHtml('v', '#row-${id}'), 'extractHtml() selector', '#row-${id}', '; use a fixed selector'];
        yield 'extractHtml() attribute' => [
            static fn (Step $s) => $s->extractHtml('v', 'a', attribute: 'data-${id}'),
            'extractHtml() attribute',
            'data-${id}',
            '; use a fixed attribute name',
        ];

        foreach ([
            'checkJson' => static fn (Step $s, string $path) => $s->checkJson($path, 'x'),
            'checkJsonExists' => static fn (Step $s, string $path) => $s->checkJsonExists($path),
            'checkJsonMissing' => static fn (Step $s, string $path) => $s->checkJsonMissing($path),
            'checkJsonType' => static fn (Step $s, string $path) => $s->checkJsonType($path, 'string'),
            'checkJsonCount' => static fn (Step $s, string $path) => $s->checkJsonCount($path, exactly: 1),
            'checkJsonMatches' => static fn (Step $s, string $path) => $s->checkJsonMatches($path, 'x'),
            'checkJsonContains' => static fn (Step $s, string $path) => $s->checkJsonContains($path, 'x'),
            'extractJson' => static fn (Step $s, string $path) => $s->extractJson('v', $path),
        ] as $method => $call) {
            // The second one is outside the grammar too, but that is not what the message is about.
            foreach (['data.${id}', '[${id}]'] as $path) {
                yield "{$method}('{$path}')" => [static fn (Step $s) => $call($s, $path), "{$method}() path", $path, '; use a fixed path'];
            }
        }
    }

    /**
     * @param \Closure(Step): mixed $call
     */
    #[DataProvider('refused')]
    public function testReferenceThatStaysAsWrittenIsRefused(\Closure $call, string $what, string $name, string $instead): void
    {
        $this->assertSame(
            "step 'Cart': {$what} can't hold \${...}, because it is used as written, got \"{$name}\"{$instead}",
            self::refusal($call)
        );
    }

    /**
     * @return array<string, array{\Closure(Step): mixed, string}>
     */
    public static function notUtf8(): array
    {
        return [
            'selector' => [static fn (Step $s) => $s->checkHtmlExists("\${id}\xff"), 'checkHtmlExists() selector must be valid UTF-8'],
            'attribute' => [static fn (Step $s) => $s->extractHtml('v', 'a', "\${id}\xff"), 'extractHtml() attribute must be valid UTF-8'],
            'path' => [static fn (Step $s) => $s->checkJsonExists("\${id}\xff"), 'checkJsonExists() path must be valid UTF-8'],
        ];
    }

    /**
     * @param \Closure(Step): mixed $call
     */
    #[DataProvider('notUtf8')]
    public function testTextThatIsNotUtf8IsNamedFirst(\Closure $call, string $message): void
    {
        $this->assertSame("step 'Cart': " . $message, self::refusal($call));
    }

    public function testReferencesInValuesAndOtherTextStay(): void
    {
        $step = (new Step('Cart'))->post('https://example.com/${id}');
        $bodies = [
            fn () => $step->form(['a$b' => '${x}', '{c}' => '${x}', '$ {d}' => '1']),
            fn () => $step->json(['a$b' => '${x}', '{c}' => ['${x}'], 3 => (object) ['d$' => '${x}']]),
            fn () => $step->json('{"items":{"${id}":2}}'),
            fn () => $step->body('cart%5B${id}%5D%5Bqty%5D=3', contentType: 'application/x-www-form-urlencoded'),
            fn () => $step->multipart(['a$b' => '${x}'], ['f{c}' => File::bytes('x', filename: '${id}.png')]),
        ];
        foreach ($bodies as $body) {
            $body();
            $this->assertStringContainsString('${', (string) json_encode($step->toArray()['request'] ?? null));
        }

        $step->checkHtmlExists('[name$="x"]')
            ->checkHtmlText('a[href$="{x}"]', '${x}')
            ->extractHtml('a', '[name$="y"]', 'data-x')
            ->extractRegex('b', '${x}')
            ->extractHeader('c', 'X-Id')
            ->checkBodyContains('${ $.provider }')
            ->checkJson('data.a$b', '${x}')
            ->checkJsonContains('data.{c}', '${x}');
        $this->assertCount(5, (array) ($step->toArray()['checks'] ?? null));
    }

    public function testDefinitionMayHaveThem(): void
    {
        $step = [
            'name' => 'Cart',
            'request' => ['method' => 'POST', 'url' => 'https://example.com/', 'body_type' => 'form', 'fields' => ['cart[${id}]' => '3']],
            'extract' => [
                ['variable_name' => 'a', 'type' => 'html', 'selector' => '[name="q[${id}]"]', 'attribute' => 'data-${id}'],
                ['variable_name' => 'b', 'type' => 'json', 'selector' => '$.data.${id}'],
            ],
            'checks' => [
                ['type' => 'html', 'selector' => '[name="q[${id}]"]', 'exists' => true],
                ['type' => 'json', 'selector' => '$.data.${id}', 'missing' => true],
            ],
        ];
        $json = ['name' => 'Pay', 'request' => ['method' => 'POST', 'url' => 'https://example.com/', 'body_type' => 'json', 'body_json' => ['${id}' => ['x${id}' => 2]]]];
        $definition = ['schema_version' => '2.0', 'name' => 'T', 'virtual_users' => 1, 'scenarios' => [['name' => 'S', 'steps' => [$step, $json]]]];

        $written = json_decode(VoltTest::fromJson((string) json_encode($definition))->toJson(), true);

        $this->assertIsArray($written);
        $this->assertSame($definition['scenarios'], $written['scenarios']);
    }

    /**
     * @param \Closure(Step): mixed $call
     */
    private static function refusal(\Closure $call): string
    {
        try {
            $call((new Step('Cart'))->post('https://example.com/'));
        } catch (ConfigException $e) {
            return $e->getMessage();
        }

        return 'accepted';
    }
}
