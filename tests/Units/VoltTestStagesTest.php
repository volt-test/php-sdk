<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

class VoltTestStagesTest extends TestCase
{
    private VoltTest $voltTest;

    protected function setUp(): void
    {
        $this->voltTest = VoltTest::create('Stages Test', 'Testing stages');
    }

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- http(timeout:) ---

    public function testHttpReturnsSelf(): void
    {
        $result = $this->voltTest->http(timeout: '60s');

        $this->assertSame($this->voltTest, $result);
    }

    #[DataProvider('validHttpTimeoutProvider')]
    public function testHttpTimeoutWithValidValues(Duration|string $timeout, string $expected): void
    {
        $this->voltTest->http(timeout: $timeout);

        $this->assertSame($expected, $this->voltTest->toArray()['http_timeout']);
    }

    /**
     * @return array<string, array{Duration|string, string}>
     */
    public static function validHttpTimeoutProvider(): array
    {
        return [
            '30s' => ['30s', '30s'],
            '1m' => ['1m', '1m'],
            '1h' => ['1h', '1h'],
            'fraction' => ['1.5h', '1.5h'],
            'compound' => ['1m30s', '1m30s'],
            'Duration' => [Duration::minutes(2), '2m'],
        ];
    }

    #[DataProvider('invalidHttpTimeoutProvider')]
    public function testHttpTimeoutThrowsOnInvalidValues(string $timeout): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('http() timeout must be a positive duration');

        $this->voltTest->http(timeout: $timeout);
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
            'word unit' => ['30min'],
            'negative' => ['-1s'],
            'zero' => ['0s'],
        ];
    }

    // --- http(idleTimeout:) ---

    public function testHttpIdleTimeoutIsTargetIdleTimeout(): void
    {
        $this->voltTest->http(idleTimeout: '2m');

        $this->assertSame(['idle_timeout' => '2m'], $this->voltTest->toArray()['target']);
    }

    public function testHttpIdleTimeoutThrowsOnInvalidFormat(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('http() idleTimeout must be a positive duration');

        $this->voltTest->http(idleTimeout: 'invalid');
    }

    public function testRefusedHttpChangesNothing(): void
    {
        $this->voltTest->http(timeout: '10s', idleTimeout: '20s');

        try {
            $this->voltTest->http(timeout: '15s', idleTimeout: '0s');
            $this->fail('http() accepted idleTimeout 0s');
        } catch (ConfigException) {
        }

        $array = $this->voltTest->toArray();
        $this->assertSame('10s', $array['http_timeout']);
        $this->assertSame(['idle_timeout' => '20s'], $array['target']);
    }

    // --- Stages combined with non-exclusive settings ---

    public function testStagesWithHttpOptions(): void
    {
        $this->voltTest
            ->load(Load::stages()->rampTo(10, over: '2m')->rampTo(50, over: '5m'))
            ->http(timeout: '60s', idleTimeout: '2m', debug: true);

        $array = $this->voltTest->toArray();

        $this->assertSame([
            ['duration' => '2m', 'target' => 10],
            ['duration' => '5m', 'target' => 50],
        ], $array['stages']);
        $this->assertSame('60s', $array['http_timeout']);
        $this->assertTrue($array['http_debug']);
        $this->assertSame(['idle_timeout' => '2m'], $array['target']);
    }
}
