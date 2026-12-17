<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\DefinitionJson;
use VoltTest\RawJson;

class DefinitionJsonTest extends TestCase
{
    private string|false $precision = false;

    protected function setUp(): void
    {
        $this->precision = ini_get('serialize_precision');
    }

    protected function tearDown(): void
    {
        if ($this->precision !== false) {
            ini_set('serialize_precision', $this->precision);
        }
    }

    public function testFloatsKeepTheirShortTextWhateverSerializePrecisionIs(): void
    {
        ini_set('serialize_precision', '17');
        $this->assertSame('19.899999999999999', json_encode(19.9), 'serialize_precision=17 should change json_encode()');

        $this->assertSame('{"price":19.9,"whole":10.0,"third":0.1}', DefinitionJson::encode(['price' => 19.9, 'whole' => 10.0, 'third' => 0.1]));
        $this->assertSame('17', ini_get('serialize_precision'));
    }

    public function testSerializePrecisionIsRestoredWhenEncodingFails(): void
    {
        ini_set('serialize_precision', '17');

        try {
            DefinitionJson::encode(['a' => NAN]);
            $this->fail('NAN was encoded');
        } catch (\JsonException) {
        }

        $this->assertSame('17', ini_get('serialize_precision'));
    }

    public function testWholeFloatsKeepTheirFraction(): void
    {
        $this->assertSame('[10.0,0.0,-1.0,1]', DefinitionJson::encode([10.0, 0.0, -1.0, 1]));
    }

    public function testSlashesAndUnicodeAreNotEscaped(): void
    {
        $this->assertSame('{"url":"https://a.example/é","t":"${x}"}', DefinitionJson::encode(['url' => 'https://a.example/é', 't' => '${x}']));
    }

    public function testPrettyPrint(): void
    {
        $this->assertSame("{\n    \"a\": 1\n}", DefinitionJson::encode(['a' => 1], pretty: true));
        $this->assertSame('{"a":1}', DefinitionJson::encode(['a' => 1]));
    }

    public function testInvalidUtf8Throws(): void
    {
        $this->expectException(\JsonException::class);

        DefinitionJson::encode(["\xB1"]);
    }

    public function testRawJsonIsWrittenAsItsText(): void
    {
        $value = ['a' => new RawJson('{"p":19.90,"o":{}}'), 'b' => [new RawJson('[]'), (object) ['c' => new RawJson('[1e3]')]]];

        $this->assertSame('{"a":{"p":19.90,"o":{}},"b":[[],{"c":[1e3]}]}', DefinitionJson::encode($value));
        $this->assertSame("{\n    \"a\": [12345678901234567890],\n    \"b\": 1\n}", DefinitionJson::encode(['a' => new RawJson('[12345678901234567890]'), 'b' => 1], pretty: true));
    }

    public function testRawJsonOutsideEncodeIsItsDecodedValue(): void
    {
        $this->assertSame('{"a":{"p":19.9,"o":{}}}', json_encode(['a' => new RawJson('{"p":19.90,"o":{}}')], JSON_THROW_ON_ERROR));
    }

    public function testStringsShapedLikeThePlaceholderAreKept(): void
    {
        $guesses = ['volttest-raw-json-' . str_repeat('0', 32) . '-0', '"volttest-raw-json-', 'volttest-raw-json--0'];

        $this->assertSame(
            '{"g":["volttest-raw-json-' . str_repeat('0', 32) . '-0","\"volttest-raw-json-","volttest-raw-json--0"],"r":{"p":1.50}}',
            DefinitionJson::encode(['g' => $guesses, 'r' => new RawJson('{"p":1.50}')])
        );
    }

    public function testStateIsResetWhenEncodingFails(): void
    {
        try {
            DefinitionJson::encode([new RawJson('[1.50]'), NAN]);
            $this->fail('NAN was encoded');
        } catch (\JsonException) {
        }

        $this->assertNull(DefinitionJson::placeholder('[]'));
        $this->assertSame('[1.5]', json_encode(new RawJson('[1.50]'), JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badPlaceholders(): array
    {
        $marker = '"volttest-raw-json-' . str_repeat('a', 32) . '-';

        return [
            'missing' => ['{"a":1}'],
            'repeated' => ['[' . $marker . '0",' . $marker . '0"]'],
            'unknown index' => ['[' . $marker . '1"]'],
            'no index' => ['[' . $marker . '"]'],
        ];
    }

    #[DataProvider('badPlaceholders')]
    public function testEachPlaceholderMustAppearExactlyOnce(string $json): void
    {
        $putBack = new \ReflectionMethod(DefinitionJson::class, 'putBack');

        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage('could not be written back');

        $putBack->invoke(null, $json, ['[1.50]'], str_repeat('a', 32));
    }
}
