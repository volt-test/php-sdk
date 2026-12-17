<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\DefinitionJson;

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
}
