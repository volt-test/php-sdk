<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Scenarios\BuyerScenario;
use Tests\Scenarios\VisitorScenario;
use Tests\Support\LocalServer;
use VoltTest\Engine;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

/**
 * A real run of the engine Composer installed in vendor/bin, against a local `php -S` server:
 * scenario classes and an inline scenario in one test.
 */
#[Group('engine-smoke')]
class EngineScenarioClassSmokeTest extends TestCase
{
    private LocalServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        ErrorHandler::register();

        $this->server = new LocalServer();
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testClassAndInlineScenariosShareTheLoad(): void
    {
        $test = VoltTest::create('Scenario classes')->engine(self::engine())->target($this->server->url());
        // The engine picks a scenario by weight for each iteration. With more than a hundred
        // iterations and near-equal weights, none is left out by chance.
        $test->load(Load::constant(virtualUsers: 3, duration: '2s'));
        $test->scenarios([BuyerScenario::class => 34, VisitorScenario::class => 33]);
        $test->scenario('Admin', weight: 33)->thinkTime('10ms')->step('Dashboard')->get('/admin')->checkStatus(200);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertTrue($result->passed());
        $this->assertCount(3, $result->scenarios);
        foreach (['Buyer' => ['Home', 'Cart'], 'Visitor' => ['Home'], 'Admin' => ['Dashboard']] as $scenario => $steps) {
            foreach ($steps as $step) {
                $this->assertGreaterThan(0, $result->scenario($scenario)->step($step)->requests, "{$scenario}, {$step}");
            }
        }
    }

    /**
     * The engine Composer installed. Fails rather than skips, so a CI job without it can't pass.
     */
    private static function engine(): Engine
    {
        $path = dirname(__DIR__) . '/vendor/bin/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test');
        if (! is_file($path)) {
            self::fail("No engine at {$path}: run composer install to download the engine");
        }

        return Engine::at($path);
    }
}
