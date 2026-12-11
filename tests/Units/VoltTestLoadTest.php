<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Configuration;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\ProcessManager;
use VoltTest\VoltTest;

class VoltTestLoadTest extends TestCase
{
    private const EMPTY_MESSAGE = 'Load::stages() needs at least one rampTo() or hold() step. '
        . 'rampTo() and hold() return a new object, so use the value they return.';

    private const BASE_KEYS = ['name', 'description', 'target', 'http_debug'];

    private VoltTest $voltTest;

    protected function setUp(): void
    {
        $this->voltTest = new VoltTest('Load Test', 'Testing load');
    }

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testLoadReturnsSelf(): void
    {
        $this->assertSame($this->voltTest, $this->voltTest->load(Load::constant(virtualUsers: 10)));
    }

    public function testConstantLoadIsFlat(): void
    {
        $this->voltTest->load(Load::constant(virtualUsers: 100, duration: '5m', rampUp: '30s', stopGrace: '10s'));

        $array = $this->configArray();
        $this->assertSame([
            'virtual_users' => 100,
            'duration' => '5m',
            'ramp_up' => '30s',
            'stop_grace' => '10s',
        ], $this->loadKeys($array));
        $this->assertArrayNotHasKey('load', $array);
        $this->assertArrayNotHasKey('type', $array);
        $this->assertNoVusKey($array);
    }

    public function testStagesLoadIsFlat(): void
    {
        $this->voltTest->load(
            Load::stages(initialVirtualUsers: 0, rampDownGrace: '15s', stopGrace: '1m')
                ->rampTo(50, over: '1m')
                ->hold('3m')
        );

        $array = $this->configArray();
        $this->assertSame([
            'stages' => [
                ['duration' => '1m', 'target' => 50],
                ['duration' => '3m', 'target' => 50],
            ],
            'initial_virtual_users' => 0,
            'ramp_down_grace' => '15s',
            'stop_grace' => '1m',
        ], $this->loadKeys($array));
        $this->assertArrayNotHasKey('virtual_users', $array);
        $this->assertArrayNotHasKey('load', $array);
        $this->assertArrayNotHasKey('type', $array);
        $this->assertNoVusKey($array);
    }

    public function testNoLoadGivesOneVirtualUser(): void
    {
        $this->assertSame(['virtual_users' => 1], $this->loadKeys($this->configArray()));
    }

    public function testStagesReplacesConstant(): void
    {
        $this->voltTest
            ->load(Load::constant(virtualUsers: 100, duration: '5m', rampUp: '30s'))
            ->load(Load::stages()->rampTo(10, over: '1m'));

        $this->assertSame(
            ['stages' => [['duration' => '1m', 'target' => 10]]],
            $this->loadKeys($this->configArray())
        );
    }

    public function testConstantReplacesStages(): void
    {
        $this->voltTest
            ->load(Load::stages(initialVirtualUsers: 5)->rampTo(10, over: '1m'))
            ->load(Load::constant(virtualUsers: 20));

        $this->assertSame(['virtual_users' => 20], $this->loadKeys($this->configArray()));
    }

    public function testLoadRejectsStagesWithNoSteps(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(self::EMPTY_MESSAGE);

        $this->voltTest->load(Load::stages(initialVirtualUsers: 10));
    }

    public function testRejectedLoadKeepsEarlierLoad(): void
    {
        $this->voltTest->load(Load::constant(virtualUsers: 20));

        try {
            $this->voltTest->load(Load::stages());
            $this->fail('load() accepted a Load::stages() with no steps');
        } catch (VoltTestException) {
        }

        $this->assertSame(['virtual_users' => 20], $this->loadKeys($this->configArray()));
    }

    public function testEmptyStagesFailsBeforeLocalProcess(): void
    {
        $this->injectNeverCalledProcessManager();
        $this->forceEmptyStages();

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(self::EMPTY_MESSAGE);

        $this->voltTest->run();
    }

    public function testEmptyStagesFailsBeforeCloudProcess(): void
    {
        $this->injectNeverCalledProcessManager();
        $this->forceEmptyStages();
        $this->voltTest->cloud('vt_test_key');

        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage(self::EMPTY_MESSAGE);

        $this->voltTest->run();
    }

    private function injectNeverCalledProcessManager(): void
    {
        $processManager = $this->createMock(ProcessManager::class);
        $processManager->expects($this->never())->method('execute');
        $processManager->expects($this->never())->method('executeCloud');

        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($this->voltTest, $processManager);
    }

    /**
     * Puts a Load::stages() with no steps past the load() check, to prove run() still stops it.
     */
    private function forceEmptyStages(): void
    {
        (new \ReflectionProperty(Configuration::class, 'load'))->setValue($this->config(), Load::stages());
    }

    private function config(): Configuration
    {
        $config = (new \ReflectionProperty(VoltTest::class, 'config'))->getValue($this->voltTest);
        $this->assertInstanceOf(Configuration::class, $config);

        return $config;
    }

    /**
     * @return array<mixed>
     */
    private function configArray(): array
    {
        return $this->config()->toArray();
    }

    /**
     * The config keys that come from the load.
     *
     * @param array<mixed> $array
     *
     * @return array<mixed>
     */
    private function loadKeys(array $array): array
    {
        return array_diff_key($array, array_flip(self::BASE_KEYS));
    }

    /**
     * @param array<mixed> $data
     */
    private function assertNoVusKey(array $data): void
    {
        foreach ($data as $key => $value) {
            $this->assertStringNotContainsString('vus', (string) $key);
            if (is_array($value)) {
                $this->assertNoVusKey($value);
            }
        }
    }
}
