<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Configuration;
use VoltTest\Exceptions\VoltTestException;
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
        $this->config->setHttpTimeout($timeout);

        $array = $this->config->toArray();
        $this->assertEquals($timeout, $array['http_timeout']);
    }

    public static function validHttpTimeoutProvider(): array
    {
        return [
            ['30s'],
            ['1m'],
            ['60s'],
            ['2m'],
            ['1h'],
        ];
    }

    #[DataProvider('invalidHttpTimeoutProvider')]
    public function testSetInvalidHttpTimeoutThrows(string $timeout): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Invalid HTTP timeout format. Use <number>[s|m|h]');

        $this->config->setHttpTimeout($timeout);
    }

    public static function invalidHttpTimeoutProvider(): array
    {
        return [
            [''],
            ['10'],
            ['s'],
            ['1x'],
            ['-1s'],
        ];
    }

    public function testHttpTimeoutOmittedWhenNotSet(): void
    {
        $array = $this->config->toArray();

        $this->assertArrayNotHasKey('http_timeout', $array);
    }

    public function testHttpTimeoutIncludedWithStages(): void
    {
        $this->config
            ->setLoad(Load::stages()->rampTo(100, over: '5m'))
            ->setHttpTimeout('60s');

        $array = $this->config->toArray();

        $this->assertArrayHasKey('stages', $array);
        $this->assertEquals('60s', $array['http_timeout']);
    }
}
