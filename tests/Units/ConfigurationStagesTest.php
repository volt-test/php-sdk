<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Configuration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Load\Load;

class ConfigurationStagesTest extends TestCase
{
    private Configuration $config;

    public function setUp(): void
    {
        $this->config = new Configuration('Test', 'Test Description');
    }

    #[DataProvider('validHttpTimeoutProvider')]
    public function testSetHttpTimeout(string $timeout): void
    {
        $this->config->setHttp(timeout: $timeout);

        $this->assertSame($timeout, $this->config->toArray()['http_timeout']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validHttpTimeoutProvider(): array
    {
        return [
            '30s' => ['30s'],
            '1m' => ['1m'],
            '2m' => ['2m'],
            '1h' => ['1h'],
            '250ms' => ['250ms'],
        ];
    }

    #[DataProvider('invalidHttpTimeoutProvider')]
    public function testSetInvalidHttpTimeoutThrows(string $timeout): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("http() timeout must be a positive duration like '30s' or '5m', got '{$timeout}'");

        $this->config->setHttp(timeout: $timeout);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHttpTimeoutProvider(): array
    {
        return [
            'empty' => [''],
            'no unit' => ['10'],
            'no number' => ['s'],
            'bad unit' => ['1x'],
            'negative' => ['-1s'],
            'zero' => ['0s'],
        ];
    }

    public function testHttpTimeoutOmittedWhenNotSet(): void
    {
        $this->assertArrayNotHasKey('http_timeout', $this->config->toArray());
    }

    public function testHttpTimeoutIncludedWithStages(): void
    {
        $this->config
            ->setLoad(Load::stages()->rampTo(100, over: '5m'))
            ->setHttp(timeout: '60s');

        $array = $this->config->toArray();

        $this->assertArrayHasKey('stages', $array);
        $this->assertSame('60s', $array['http_timeout']);
    }
}
