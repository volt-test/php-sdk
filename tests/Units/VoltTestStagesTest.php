<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

class VoltTestStagesTest extends TestCase
{
    private VoltTest $voltTest;

    protected function setUp(): void
    {
        $this->voltTest = new VoltTest('Stages Test', 'Testing stages');
    }

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- setHttpTimeout ---

    public function testSetHttpTimeoutReturnsSelf(): void
    {
        $result = $this->voltTest->setHttpTimeout('60s');

        $this->assertSame($this->voltTest, $result);
    }

    #[DataProvider('validHttpTimeoutProvider')]
    public function testSetHttpTimeoutWithValidValues(string $timeout): void
    {
        $this->voltTest->setHttpTimeout($timeout);

        $config = $this->getPrivateProperty($this->voltTest, 'config');
        $this->assertEquals($timeout, $config->toArray()['http_timeout']);
    }

    public static function validHttpTimeoutProvider(): array
    {
        return [
            ['30s'],
            ['60s'],
            ['1m'],
            ['5m'],
            ['1h'],
        ];
    }

    #[DataProvider('invalidHttpTimeoutProvider')]
    public function testSetHttpTimeoutThrowsOnInvalidValues(string $timeout): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Invalid HTTP timeout format');

        $this->voltTest->setHttpTimeout($timeout);
    }

    public static function invalidHttpTimeoutProvider(): array
    {
        return [
            [''],
            ['10'],
            ['s'],
            ['1x'],
            ['30min'],
            ['-1s'],
            ['1.5h'],
        ];
    }

    // --- setTarget (idle timeout) ---

    public function testSetTargetReturnsSelf(): void
    {
        $result = $this->voltTest->setTarget('60s');

        $this->assertSame($this->voltTest, $result);
    }

    public function testSetTargetUpdatesIdleTimeout(): void
    {
        $this->voltTest->setTarget('2m');

        $config = $this->getPrivateProperty($this->voltTest, 'config');
        $array = $config->toArray();
        $this->assertEquals('2m', $array['target']['idle_timeout']);
    }

    public function testSetTargetThrowsOnInvalidFormat(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Invalid idle timeout format');

        $this->voltTest->setTarget('invalid');
    }

    // --- Stages combined with non-exclusive settings ---

    public function testStagesWithHttpTimeout(): void
    {
        $this->voltTest
            ->load(Load::stages()->rampTo(10, over: '2m')->rampTo(50, over: '5m'))
            ->setHttpTimeout('60s');

        $config = $this->getPrivateProperty($this->voltTest, 'config');
        $array = $config->toArray();

        $this->assertCount(2, $array['stages']);
        $this->assertEquals('60s', $array['http_timeout']);
    }

    public function testStagesWithTarget(): void
    {
        $this->voltTest
            ->load(Load::stages()->rampTo(100, over: '5m'))
            ->setTarget('2m');

        $config = $this->getPrivateProperty($this->voltTest, 'config');
        $array = $config->toArray();

        $this->assertCount(1, $array['stages']);
        $this->assertEquals('2m', $array['target']['idle_timeout']);
    }

    public function testStagesWithHttpDebug(): void
    {
        $this->voltTest
            ->load(Load::stages()->rampTo(100, over: '5m'))
            ->setHttpDebug(true);

        $config = $this->getPrivateProperty($this->voltTest, 'config');
        $array = $config->toArray();

        $this->assertCount(1, $array['stages']);
        $this->assertTrue($array['http_debug']);
    }

    private function getPrivateProperty(object $object, string $propertyName): mixed
    {
        $reflection = new \ReflectionClass(get_class($object));
        $property = $reflection->getProperty($propertyName);

        return $property->getValue($object);
    }
}
