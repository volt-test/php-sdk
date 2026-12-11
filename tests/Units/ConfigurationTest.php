<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Configuration;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;

class ConfigurationTest extends TestCase
{
    private Configuration $config;

    public function setUp(): void
    {
        $this->config = new Configuration('Test', 'Test Description');
    }

    public function testConstructorAndDefaults(): void
    {
        $configArray = $this->config->toArray();

        $this->assertEquals('Test', $configArray['name']);
        $this->assertEquals('Test Description', $configArray['description']);
        $this->assertEquals(1, $configArray['virtual_users']);
        $this->assertArrayNotHasKey('duration', $configArray);
        $this->assertArrayNotHasKey('ramp_up', $configArray);
        $this->assertArrayNotHasKey('stages', $configArray);
        $this->assertFalse($configArray['http_debug']);
        $this->assertEquals([
            'url' => 'https://example.com',
            'idle_timeout' => '30s',
        ], $configArray['target']);
    }

    public function testEmptyDescription(): void
    {
        $config = new Configuration('Test');
        $this->assertEquals('', $config->toArray()['description']);
    }

    #[DataProvider('validTargetProvider')]
    public function testSetValidTarget(string $timeout): void
    {
        $this->config->setTarget($timeout);

        $configArray = $this->config->toArray();
        $expectedTarget = [
            'url' => 'https://example.com',
            'idle_timeout' => $timeout,
        ];

        $this->assertEquals($expectedTarget, $configArray['target']);
    }

    public static function validTargetProvider(): array
    {
        return [
            ['30s'],
            ['1s'],
            ['1m'],
            ['60s'],
            ['1m'],
            ['2h'],
        ];
    }

    #[DataProvider('invalidTargetUrlProvider')]
    public function testSetInvalidTargetUrl(string $url): void
    {
        $this->expectException(VoltTestException::class);
        $this->config->setTarget($url);
    }

    public static function invalidTargetUrlProvider(): array
    {
        return [
            [''],
            ['not-a-url'],
            ['ftp://example.com'],
            ['example.com'],
            ['http://'],
            ['https://'],
        ];
    }

    #[DataProvider('invalidTargetTimeoutProvider')]
    public function testSetInvalidTargetTimeout(string $timeout): void
    {
        $this->expectException(VoltTestException::class);
        $this->config->setTarget($timeout);
    }

    public static function invalidTargetTimeoutProvider(): array
    {
        return [
            [''],
            ['1'],
            ['s'],
            ['1x'],
            ['30min'],
            ['1hour'],
            ['-1s'],
            ['1.5h'],
        ];
    }

    #[DataProvider('validTargetUrlProvider')]
    public function testSetValidTargetUrl(string $url): void
    {
        $this->config->setTargetUrl($url);

        $configArray = $this->config->toArray();
        $this->assertEquals($url, $configArray['target']['url']);
    }

    public static function validTargetUrlProvider(): array
    {
        return [
            ['https://example.com'],
            ['http://localhost:8000'],
            ['https://api.example.com'],
            ['http://192.168.1.1:3000'],
            ['https://sub.domain.example.com'],
        ];
    }

    #[DataProvider('invalidTargetUrlSetProvider')]
    public function testSetInvalidTargetUrlThrowsException(string $url): void
    {
        $this->expectException(VoltTestException::class);
        $this->config->setTargetUrl($url);
    }

    public static function invalidTargetUrlSetProvider(): array
    {
        return [
            [''],
            ['not-a-url'],
            ['ftp://example.com'],
            ['example.com'],
        ];
    }

    #[DataProvider('validIdleTimeoutProvider')]
    public function testSetValidIdleTimeout(string $timeout): void
    {
        $this->config->setIdleTimeout($timeout);

        $configArray = $this->config->toArray();
        $this->assertEquals($timeout, $configArray['target']['idle_timeout']);
    }

    public static function validIdleTimeoutProvider(): array
    {
        return [
            ['30s'],
            ['1s'],
            ['1m'],
            ['60s'],
            ['2h'],
        ];
    }

    #[DataProvider('invalidIdleTimeoutProvider')]
    public function testSetInvalidIdleTimeoutThrowsException(string $timeout): void
    {
        $this->expectException(VoltTestException::class);
        $this->config->setIdleTimeout($timeout);
    }

    public static function invalidIdleTimeoutProvider(): array
    {
        return [
            [''],
            ['1'],
            ['s'],
            ['1x'],
            ['30min'],
        ];
    }

    public function testSetTargetDelegatesToSetIdleTimeout(): void
    {
        $this->config->setTarget('15s');

        $configArray = $this->config->toArray();
        $this->assertEquals('15s', $configArray['target']['idle_timeout']);
    }

    public function testFluentInterface(): void
    {
        $result = $this->config
            ->setLoad(Load::constant(virtualUsers: 10, duration: '5m', rampUp: '30s'))
            ->setTarget('1m');

        $this->assertInstanceOf(Configuration::class, $result);

        $configArray = $result->toArray();
        $this->assertEquals(10, $configArray['virtual_users']);
        $this->assertEquals('5m', $configArray['duration']);
        $this->assertEquals('30s', $configArray['ramp_up']);
        $this->assertEquals([
            'url' => 'https://example.com',
            'idle_timeout' => '1m',
        ], $configArray['target']);
    }

    public function testHttpDebug(): void
    {
        $this->config->setHttpDebug(true);
        $configArray = $this->config->toArray();
        $this->assertTrue($configArray['http_debug']);
    }
}
