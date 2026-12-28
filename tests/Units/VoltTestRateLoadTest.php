<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Configuration;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

/**
 * Load::rate() and Load::rampingRate() in the definition: a typed load object, with stop_grace flat.
 */
class VoltTestRateLoadTest extends TestCase
{
    private const SCENARIOS = '"scenarios":[{"name":"S","description":"","steps":[{"name":"A","request":{"method":"GET","url":"https://example.com/"}}]}]';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testRateWithEveryArgument(): void
    {
        $json = $this->json(Load::rate(rate: 500, duration: '5m', preallocatedVirtualUsers: 200, maxVirtualUsers: 1000, timeUnit: '1m', stopGrace: '10s'));

        $this->assertSame(
            '{"schema_version":"2.0","name":"T","stop_grace":"10s","load":{"type":"rate","rate":500,"time_unit":"1m","duration":"5m",'
                . '"preallocated_virtual_users":200,"max_virtual_users":1000},"thresholds":["failed < 1"],' . self::SCENARIOS . '}',
            $json
        );
        $this->assertDefinitionKeys($json);
    }

    public function testRateWithOnlyTheRequiredArguments(): void
    {
        $json = $this->json(Load::rate(rate: 10, duration: '2s', preallocatedVirtualUsers: 2));

        $this->assertSame(
            '{"schema_version":"2.0","name":"T","load":{"type":"rate","rate":10,"duration":"2s","preallocated_virtual_users":2},"thresholds":["failed < 1"],' . self::SCENARIOS . '}',
            $json
        );
        $this->assertDefinitionKeys($json);
    }

    public function testRpsEmitsTheSameDefinitionAsRateWithAOneSecondTimeUnit(): void
    {
        $rps = $this->json(Load::rate(rps: 50, duration: '1m', preallocatedVirtualUsers: 10));

        $this->assertSame($this->json(Load::rate(rate: 50, timeUnit: '1s', duration: '1m', preallocatedVirtualUsers: 10)), $rps);
        $this->assertStringContainsString('"load":{"type":"rate","rate":50,"time_unit":"1s","duration":"1m","preallocated_virtual_users":10}', $rps);
        $this->assertDefinitionKeys($rps);
    }

    public function testRampingRateWithEveryArgument(): void
    {
        $json = $this->json(
            Load::rampingRate(preallocatedVirtualUsers: 50, maxVirtualUsers: 400, timeUnit: '1m', stopGrace: '0s')
                ->rampTo(600, over: '2m')
                ->hold('5m')
                ->rampTo(0, over: '1m')
        );

        $this->assertSame(
            '{"schema_version":"2.0","name":"T","stop_grace":"0s","load":{"type":"ramping_rate","time_unit":"1m","stages":['
                . '{"duration":"2m","target":600},{"duration":"5m","target":600},{"duration":"1m","target":0}],'
                . '"preallocated_virtual_users":50,"max_virtual_users":400},"thresholds":["failed < 1"],' . self::SCENARIOS . '}',
            $json
        );
        $this->assertDefinitionKeys($json);
    }

    public function testRampingRateWithOnlyTheRequiredArguments(): void
    {
        $json = $this->json(Load::rampingRate(preallocatedVirtualUsers: 2)->rampTo(20, over: '1s'));

        $this->assertSame(
            '{"schema_version":"2.0","name":"T","load":{"type":"ramping_rate","stages":[{"duration":"1s","target":20}],"preallocated_virtual_users":2},'
                . '"thresholds":["failed < 1"],' . self::SCENARIOS . '}',
            $json
        );
        $this->assertDefinitionKeys($json);
    }

    public function testTheRunAndCloudPayloadsPlaceTheLoadTheSameWay(): void
    {
        $test = VoltTest::create('T')->load(Load::rate(rate: 10, duration: '2s', preallocatedVirtualUsers: 2, stopGrace: '1s'));
        $config = (new \ReflectionProperty(VoltTest::class, 'config'))->getValue($test);
        $this->assertInstanceOf(Configuration::class, $config);

        foreach ([$config->toArray(), $config->toRunArray(), $config->toCloudArray()] as $array) {
            $this->assertSame('2.0', $array['schema_version']);
            $this->assertSame('1s', $array['stop_grace']);
            $this->assertSame(['type' => 'rate', 'rate' => 10, 'duration' => '2s', 'preallocated_virtual_users' => 2], $array['load']);
            $this->assertArrayNotHasKey('virtual_users', $array);
        }
    }

    public function testARateLoadReplacesAConstantLoadAndTheOtherWayRound(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('A')->get('https://example.com/');

        $test->load(Load::constant(virtualUsers: 5, duration: '1m'))->load(Load::rate(rate: 1, duration: '1s', preallocatedVirtualUsers: 1));
        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertArrayHasKey('load', $array);
        $this->assertArrayNotHasKey('virtual_users', $array);
        $this->assertArrayNotHasKey('duration', $array);

        $test->load(Load::constant(virtualUsers: 5, duration: '1m'));
        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertArrayNotHasKey('load', $array);
        $this->assertSame(5, $array['virtual_users']);
    }

    public function testLoadRefusesARampingRateWithNoSteps(): void
    {
        $test = VoltTest::create('T')->load(Load::constant(virtualUsers: 3));

        try {
            $test->load(Load::rampingRate(preallocatedVirtualUsers: 1));
            $this->fail('load() accepted a Load::rampingRate() with no steps');
        } catch (VoltTestException $e) {
            $this->assertStringStartsWith('Load::rampingRate() needs at least one rampTo() or hold() step.', $e->getMessage());
        }

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(3, $array['virtual_users'], 'the earlier load is kept');
    }

    public function testLoadRefusesARampingRateThatStaysAtZero(): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage('Load::rampingRate() never goes above a rate of 0');

        VoltTest::create('T')->load(Load::rampingRate(preallocatedVirtualUsers: 1)->hold('1m'));
    }

    private function json(Load $load): string
    {
        $test = VoltTest::create('T')->load($load);
        $test->scenario('S')->step('A')->get('https://example.com/');

        return json_encode(json_decode($test->toJson()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * schema_version "2.0", and no key at any depth that holds "vus".
     */
    private function assertDefinitionKeys(string $json): void
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame('2.0', $decoded['schema_version'] ?? null);
        $this->assertSame([], self::keysWithVus($decoded));
        $this->assertSame(['max_vus'], self::keysWithVus(['load' => ['stages' => [['max_vus' => 1]]]]), 'the scan must see nested keys');
    }

    /**
     * @param array<mixed> $data
     *
     * @return list<string>
     */
    private static function keysWithVus(array $data): array
    {
        $found = [];
        foreach ($data as $key => $value) {
            if (str_contains(strtolower((string) $key), 'vus')) {
                $found[] = (string) $key;
            }
            if (is_array($value)) {
                $found = [...$found, ...self::keysWithVus($value)];
            }
        }

        return $found;
    }
}
