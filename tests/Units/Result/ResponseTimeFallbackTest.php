<?php

namespace Tests\Units\Result;

use PHPUnit\Framework\TestCase;
use VoltTest\Result\Result;
use VoltTest\Result\StepResult;
use VoltTest\Result\Summary;

/**
 * A cloud document can lack "percentiles" for a scope with requests; the flat fields then stand in.
 */
class ResponseTimeFallbackTest extends TestCase
{
    private const FLAT = [
        'total_requests' => 100,
        'max_latency_ms' => 250,
        'p50_latency_ms' => 10,
        'p90_latency_ms' => 20,
        'p95_latency_ms' => 30.5,
        'p99_latency_ms' => 90,
    ];

    public function testFlatFieldsStandInForMissingPercentiles(): void
    {
        foreach ($this->read(self::FLAT) as $scope) {
            $this->assertSame(
                ['10ms', '20ms', '30.5ms', '90ms', '250ms'],
                array_map(strval(...), [$scope->p50, $scope->p90, $scope->p95, $scope->p99, $scope->max])
            );
            $this->assertNull($scope->p75);
            $this->assertNull($scope->p999);
            $this->assertSame(['p50', 'p90', 'p95', 'p99'], array_keys($scope->percentiles));
        }
    }

    public function testZerosAreNoMeasurement(): void
    {
        $zeros = array_fill_keys(array_keys(self::FLAT), 0);
        foreach ([$zeros, ['total_requests' => 5] + $zeros, ['total_requests' => 0] + self::FLAT] as $fields) {
            foreach ($this->read($fields) as $scope) {
                foreach ([$scope->p50, $scope->p90, $scope->p95, $scope->p99, $scope->max] as $value) {
                    $this->assertNull($value);
                }
                $this->assertSame([], $scope->percentiles);
            }
        }
    }

    public function testPercentilesWinOverTheFlatFields(): void
    {
        foreach ($this->read(['percentiles' => ['p95' => 31.25]] + self::FLAT) as $scope) {
            $this->assertSame('31.25ms', (string) $scope->p95);
            $this->assertNull($scope->p50);
            $this->assertNull($scope->max);
        }
    }

    public function testStoppedCloudDocumentWithoutResultsHasNoResponseTimes(): void
    {
        $result = Result::fromEngineOutput((string) file_get_contents(__DIR__ . '/../files/cloud/document-stopped-elsewhere.json'));

        $this->assertNotNull($result);
        $this->assertNull($result->summary->p95);
        $this->assertNull($result->scenario('Zeta')->step('login')->p95);
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array{Summary, StepResult}
     */
    private function read(array $fields): array
    {
        $document = [
            'passed' => true,
            'status' => 'completed',
            'summary' => $fields,
            'scenario_stats' => [['scenario_name' => 'S', 'steps' => [['step_name' => 'T'] + $fields]]],
        ];
        $result = Result::fromEngineOutput(json_encode($document, JSON_THROW_ON_ERROR) . "\n");
        $this->assertNotNull($result);

        return [$result->summary, $result->scenario('S')->step('T')];
    }
}
