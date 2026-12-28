<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Configuration;
use VoltTest\Exceptions\ConfigException;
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
        $this->assertSame([
            'schema_version' => '2.0',
            'name' => 'Test',
            'description' => 'Test Description',
            'virtual_users' => 1,
            'thresholds' => ['failed < 1'],
        ], $this->config->toArray());
    }

    public function testEmptyDescriptionIsLeftOut(): void
    {
        $config = new Configuration('Test');
        $this->assertArrayNotHasKey('description', $config->toArray());
    }

    public function testRunArrayAddsTargetDefaults(): void
    {
        $this->assertSame([
            'schema_version' => '2.0',
            'name' => 'Test',
            'description' => 'Test Description',
            'virtual_users' => 1,
            'target' => ['url' => 'https://example.com', 'idle_timeout' => '30s'],
            'thresholds' => ['failed < 1'],
        ], $this->config->toRunArray());
    }

    public function testRunArrayKeepsSetTarget(): void
    {
        $this->config->setBaseUrl('${BASE}')->setHttp(idleTimeout: '5s');

        $this->assertSame(
            ['url' => 'https://example.com', 'idle_timeout' => '5s', 'base_url' => '${BASE}'],
            $this->config->toRunArray()['target']
        );
        $this->assertSame(['idle_timeout' => '5s', 'base_url' => '${BASE}'], $this->config->toArray()['target']);
    }

    #[DataProvider('validBaseUrlProvider')]
    public function testSetValidBaseUrl(string $url, bool $absolute): void
    {
        $this->config->setBaseUrl($url);

        $expected = $absolute ? ['url' => $url, 'base_url' => $url] : ['base_url' => $url];
        $this->assertSame($expected, $this->config->toArray()['target']);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function validBaseUrlProvider(): array
    {
        return [
            'https' => ['https://example.com', true],
            'port' => ['http://localhost:8000', true],
            'path' => ['https://api.example.com/v1', true],
            'ip' => ['http://192.168.1.1:3000', true],
            'upper-case scheme' => ['HTTPS://example.com', true],
            'variable' => ['${BASE_URL}', false],
            'variable with path' => ['${HOST}/api', false],
        ];
    }

    #[DataProvider('invalidBaseUrlProvider')]
    public function testSetInvalidBaseUrlThrows(string $url): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("target.base_url must");

        $this->config->setBaseUrl($url);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidBaseUrlProvider(): array
    {
        return [
            'empty' => [''],
            'no scheme' => ['not-a-url'],
            'ftp' => ['ftp://example.com'],
            'bare host' => ['example.com'],
            'no host http' => ['http://'],
            'no host https' => ['https://'],
            'query' => ['https://example.com/?q=1'],
            'fragment' => ['https://example.com/#top'],
            'dollar without brace' => ['$BASE'],
        ];
    }

    public function testRefusedBaseUrlKeepsEarlierTarget(): void
    {
        $this->config->setBaseUrl('https://example.com');

        try {
            $this->config->setBaseUrl('ftp://example.com');
            $this->fail('setBaseUrl() accepted ftp://');
        } catch (ConfigException) {
        }

        $this->assertSame(
            ['url' => 'https://example.com', 'base_url' => 'https://example.com'],
            $this->config->toArray()['target']
        );
    }

    #[DataProvider('validIdleTimeoutProvider')]
    public function testSetValidIdleTimeout(string $timeout): void
    {
        $this->config->setHttp(idleTimeout: $timeout);

        $this->assertSame(['idle_timeout' => $timeout], $this->config->toArray()['target']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function validIdleTimeoutProvider(): array
    {
        return [
            '30s' => ['30s'],
            '1s' => ['1s'],
            '1m' => ['1m'],
            '2h' => ['2h'],
            '500ms' => ['500ms'],
        ];
    }

    #[DataProvider('invalidIdleTimeoutProvider')]
    public function testSetInvalidIdleTimeoutThrows(string $timeout): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('http() idleTimeout');

        $this->config->setHttp(idleTimeout: $timeout);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIdleTimeoutProvider(): array
    {
        return [
            'empty' => [''],
            'no unit' => ['1'],
            'no number' => ['s'],
            'bad unit' => ['1x'],
            'word unit' => ['30min'],
            'zero' => ['0'],
        ];
    }

    public function testFluentInterface(): void
    {
        $result = $this->config
            ->setLoad(Load::constant(virtualUsers: 10, duration: '5m', rampUp: '30s'))
            ->setHttp(idleTimeout: '1m');

        $this->assertInstanceOf(Configuration::class, $result);
        $this->assertSame([
            'schema_version' => '2.0',
            'name' => 'Test',
            'description' => 'Test Description',
            'virtual_users' => 10,
            'duration' => '5m',
            'ramp_up' => '30s',
            'target' => ['idle_timeout' => '1m'],
            'thresholds' => ['failed < 1'],
        ], $result->toArray());
    }

    public function testHttpDebug(): void
    {
        $this->assertArrayNotHasKey('http_debug', $this->config->toArray());

        $this->config->setHttp(debug: true);
        $this->assertTrue($this->config->toArray()['http_debug']);
    }
}
