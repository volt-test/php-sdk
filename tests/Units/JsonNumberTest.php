<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\DefinitionJson;
use VoltTest\Exceptions\ConfigException;
use VoltTest\JsonNumber;

class JsonNumberTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function accepted(): array
    {
        return [
            'zero' => ['0'],
            'minus zero' => ['-0'],
            'twenty digits' => ['12345678901234567890'],
            'trailing zero' => ['19.90'],
            'whole with fraction' => ['42.0'],
            'exponent' => ['1e3'],
            'exponent with sign' => ['1E+3'],
            'negative small' => ['-1.5e-7'],
            // Underflow reads as 0, which the definition format allows.
            'underflow' => ['1e-400'],
            'largest float' => ['1.7976931348623157e308'],
            // Still rounds down to the largest float.
            'just under the overflow' => ['1.7976931348623158e308'],
        ];
    }

    #[DataProvider('accepted')]
    public function testAcceptedNumbersAreWrittenAsGiven(string $number): void
    {
        $this->assertSame($number, (new JsonNumber($number))->number);
        $this->assertSame('{"n":' . $number . '}', DefinitionJson::encode(['n' => new JsonNumber($number)]));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function notJsonNumbers(): array
    {
        return [
            'empty' => [''],
            'leading space' => [' 1'],
            'trailing newline' => ["1\n"],
            'leading zero' => ['01'],
            'plus sign' => ['+1'],
            'leading dot' => ['.5'],
            'trailing dot' => ['1.'],
            'bare exponent' => ['1e'],
            'hex' => ['0x10'],
            'nan' => ['NaN'],
            'infinity' => ['Infinity'],
            'underscores' => ['1_000'],
            'arabic-indic digit' => ["\u{0661}"],
            'two signs' => ['--1'],
            'comma' => ['1,5'],
        ];
    }

    #[DataProvider('notJsonNumbers')]
    public function testNotJsonNumbersAreRefused(string $number): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('JsonNumber takes a JSON number such as "12345678901234567890" or "19.90", got ');

        new JsonNumber($number);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function outOfRange(): array
    {
        return [
            'big exponent' => ['1e999'],
            'negative big exponent' => ['-1e400'],
            'just over the overflow' => ['1.7976931348623159e308'],
            '401 digits' => ['1' . str_repeat('0', 400)],
        ];
    }

    #[DataProvider('outOfRange')]
    public function testNumbersBeyondFloatRangeAreRefused(string $number): void
    {
        $this->expectException(ConfigException::class);
        $shown = strlen($number) > 128 ? substr($number, 0, 128) . '...' : $number;
        $this->expectExceptionMessage('JsonNumber "' . $shown . '" is out of range: the definition format reads numbers as 64-bit floats');

        new JsonNumber($number);
    }

    public function testOwnJsonEncodeWritesTheDecodedValue(): void
    {
        $this->assertSame('19.9', json_encode(new JsonNumber('19.90')));
    }
}
