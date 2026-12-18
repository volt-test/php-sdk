<?php

namespace Tests;

use PHPUnit\Framework\TestCase;
use Tests\Support\LocalServer;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\TestResult;
use VoltTest\VoltTest;

class VoltTestTest extends TestCase
{
    private LocalServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        // Ensure error handlers are registered at the start of each test
        ErrorHandler::register();

        $this->server = new LocalServer();
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        // Clean up error handlers after each test
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testVoltTest()
    {
        $voltTest = VoltTest::create("test");
        $voltTest->load(Load::constant(virtualUsers: 1));

        // Create first scenario
        $scenario1 = $voltTest->scenario("Test Scenario", weight: 100);
        $scenario1->step("Step 1")
            ->get($this->server->url())
            ->thinkTime('1s')
            ->checkStatus(200, name: 'success');

        $scenario1->step("Step 2")
            ->get($this->server->url())
            ->thinkTime('1s')
            ->checkStatus(200, name: 'success');

        $result = $voltTest->run(true);

        $this->assertInstanceOf(TestResult::class, $result);
        $this->assertGreaterThan(0, $result->getTotalRequests(), 'The engine ran no requests; it may have refused the test');
        $this->assertGreaterThan(0, $result->getSuccessRequests());
        $this->assertSame(0, $result->getFailedRequests());

        $avgResponseTime = $result->getAvgResponseTime();
        if ($avgResponseTime !== null) {
            $this->assertStringContainsString('ms', $avgResponseTime, "Average response time should contain 'ms'");
        }
    }
}
