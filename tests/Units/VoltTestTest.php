<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\ProcessManager;
use VoltTest\TestResult;
use VoltTest\VoltTest;

class VoltTestTest extends TestCase
{
    private VoltTest $voltTest;

    protected function setUp(): void
    {
        $this->voltTest = VoltTest::create('Test Suite', 'Test Description');
    }

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testBasicConfiguration(): void
    {
        $result = $this->voltTest
            ->load(Load::constant(virtualUsers: 10, duration: '1m', rampUp: '10s'))
            ->http(idleTimeout: '30s');

        $this->assertInstanceOf(VoltTest::class, $result);
    }

    public function testHttpDebug(): void
    {
        $this->voltTest->http(debug: true);
        $this->assertTrue($this->voltTest->toArray()['http_debug']);
    }

    public function testInvalidTarget(): void
    {
        $this->expectException(ConfigException::class);
        $this->voltTest->target('invalid-url');
    }

    public function testTargetSetsUrlAndBaseUrl(): void
    {
        $result = $this->voltTest->target('https://api.example.com')->http(idleTimeout: '10s');

        $this->assertInstanceOf(VoltTest::class, $result);
        $this->assertSame([
            'url' => 'https://api.example.com',
            'idle_timeout' => '10s',
            'base_url' => 'https://api.example.com',
        ], $this->voltTest->toArray()['target']);
    }

    public function testTargetWithInvalidUrl(): void
    {
        $this->expectException(ConfigException::class);
        $this->voltTest->target('not-a-url');
    }

    public function testHttpIdleTimeoutInvalid(): void
    {
        $this->expectException(ConfigException::class);
        $this->voltTest->http(idleTimeout: 'invalid');
    }

    public function testScenarioCreation(): void
    {
        $scenario = $this->voltTest->scenario('Login Flow', description: 'Test login functionality');

        $scenario->step('Login')
            ->post('http://example.com/login', '{"username": "test", "password": "test"}')
            ->header('Content-Type', 'application/json')
            ->validateStatus('success', 200);

        $this->assertCount(1, $this->getPrivateProperty($this->voltTest, 'scenarios'));
    }

    public function testScenarioExecution(): void
    {
        // Mock ProcessManager to avoid actual execution
        $mockProcessManager = $this->createMock(ProcessManager::class);
        $mockProcessManager->expects($this->once())
            ->method('execute')
            ->willReturn($this->getSampleOutput());

        $this->setPrivateProperty($this->voltTest, 'processManager', $mockProcessManager);

        // Configure test
        $this->voltTest
            ->load(Load::constant(virtualUsers: 1, duration: '1s'))
            ->http(idleTimeout: '40s');

        // Add a scenario
        $this->voltTest->scenario('Simple Test')
            ->step('Homepage')
            ->get('http://example.com')
            ->validateStatus('success', 200);

        // Run test
        $result = $this->voltTest->run(false);

        $this->assertInstanceOf(TestResult::class, $result);
        $this->assertEquals(100.0, $result->getSuccessRate());
    }

    private function getSampleOutput(): string
    {
        return <<<EOT
Test Metrics Summary:
===================
Duration:     1.5s
Total Reqs:   10
Success Rate: 100.00%
Req/sec:      6.67
Success Requests: 10
Failed Requests: 0

Response Time:
------------
Min:    50ms
Max:    200ms
Avg:    100ms
Median: 95ms
P95:    180ms
P99:    195ms
EOT;
    }

    private function setPrivateProperty($object, string $propertyName, $value): void
    {
        $reflection = new \ReflectionClass(get_class($object));
        $property = $reflection->getProperty($propertyName);
        $property->setValue($object, $value);
    }

    private function getPrivateProperty($object, string $propertyName)
    {
        $reflection = new \ReflectionClass(get_class($object));
        $property = $reflection->getProperty($propertyName);

        return $property->getValue($object);
    }
}
