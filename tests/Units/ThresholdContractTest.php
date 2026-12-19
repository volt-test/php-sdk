<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\ThresholdExpression;

/**
 * The SDK's metric lists against the threshold table in the contract README (a byte copy of
 * contract v0.10.0), so a metric added or changed there fails here.
 */
class ThresholdContractTest extends TestCase
{
    private const README = __DIR__ . '/files/contract-v0.10.0/README.md';

    public function testTheReadmeTableHas39MetricsAnd13StepRefused(): void
    {
        $this->assertCount(39, self::contractMetrics());
        $this->assertCount(13, self::contractNotOnAStep());
    }

    public function testMetricsMatchTheContract(): void
    {
        $want = self::contractMetrics();
        $got = ThresholdExpression::METRICS;
        ksort($want);
        ksort($got);

        $this->assertSame($want, $got);
    }

    public function testNotOnAStepMatchesTheContract(): void
    {
        $this->assertSame(self::sorted(self::contractNotOnAStep()), self::sorted(ThresholdExpression::NOT_ON_A_STEP));
    }

    public function testNotMeasuredNamesAreContractMetrics(): void
    {
        $this->assertSame(['bytes_received', 'bytes_sent'], self::sorted(ThresholdExpression::NOT_MEASURED));
        foreach (ThresholdExpression::NOT_MEASURED as $name) {
            $this->assertArrayHasKey($name, self::contractMetrics());
        }
    }

    public function testStepThresholdsTestCoversEveryMetric(): void
    {
        $refused = self::contractNotOnAStep();
        $allowed = array_values(array_diff(array_keys(self::contractMetrics()), $refused));

        $this->assertSame(self::sorted($allowed), self::sorted(array_keys(StepThresholdsTest::ALLOWED)));
        $this->assertSame(self::sorted($refused), self::sorted(array_keys(StepThresholdsTest::REFUSED)));
    }

    /**
     * Metric name => kind, from the table under "## Thresholds".
     *
     * @return array<string, string>
     */
    private static function contractMetrics(): array
    {
        $rows = [];
        $in = false;
        foreach (self::section() as $line) {
            if (! $in) {
                $in = trim($line) === '| Metrics | Kind | Value |';

                continue;
            }
            if (! str_starts_with($line, '|')) {
                break;
            }
            $cells = array_map('trim', explode('|', $line));
            if (str_starts_with($cells[1], '---')) {
                continue;
            }
            preg_match_all('/`([^`]+)`/', $cells[1], $names);
            $rows[] = ['names' => $names[1], 'kind' => $cells[2], 'request' => str_contains($cells[1], '(request duration)')];
        }

        $aggs = [];
        foreach ($rows as $row) {
            if ($row['request']) {
                $aggs = $row['names'];
            }
        }
        self::assertCount(9, $aggs, 'the (request duration) row names the aggregates');

        $metrics = [];
        foreach ($rows as $row) {
            foreach ($row['names'] as $name) {
                $expanded = str_ends_with($name, '_<agg>')
                    ? array_map(static fn (string $agg): string => substr($name, 0, -strlen('<agg>')) . $agg, $aggs)
                    : [$name];
                foreach ($expanded as $metric) {
                    self::assertArrayNotHasKey($metric, $metrics, "{$metric} is listed twice");
                    $metrics[$metric] = $row['kind'];
                }
            }
        }

        return $metrics;
    }

    /**
     * The iteration metrics named in the "Scopes:" paragraph.
     *
     * @return list<string>
     */
    private static function contractNotOnAStep(): array
    {
        $paragraph = '';
        foreach (self::section() as $line) {
            if ($paragraph === '' && ! str_starts_with($line, 'Scopes:')) {
                continue;
            }
            if (trim($line) === '') {
                break;
            }
            $paragraph .= ' ' . trim($line);
        }
        if (preg_match('/except the iteration metrics \(([^)]*)\)/', $paragraph, $match) !== 1) {
            self::fail('the Scopes paragraph names the iteration metrics');
        }
        preg_match_all('/`([^`]+)`/', $match[1], $names);

        // A trailing * is every table name with that prefix: iteration_duration and its _<agg> names.
        $refused = [];
        foreach ($names[1] as $name) {
            if (str_ends_with($name, '*')) {
                $prefix = substr($name, 0, -1);
                $matches = array_filter(array_keys(self::contractMetrics()), static fn (string $m): bool => str_starts_with($m, $prefix));
                self::assertNotEmpty($matches, "{$name} matches no metric");
                array_push($refused, ...$matches);

                continue;
            }
            $refused[] = $name;
        }

        return $refused;
    }

    /**
     * The lines of the README's "## Thresholds" section.
     *
     * @return list<string>
     */
    private static function section(): array
    {
        $text = file_get_contents(self::README);
        self::assertIsString($text);
        $lines = explode("\n", $text);
        $start = array_search('## Thresholds', $lines, true);
        self::assertIsInt($start, 'the README has a "## Thresholds" section');
        $section = [];
        foreach (array_slice($lines, $start + 1) as $line) {
            if (str_starts_with($line, '## ')) {
                break;
            }
            $section[] = $line;
        }

        return $section;
    }

    /**
     * @param array<array-key, string> $names
     *
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        $names = array_values($names);
        sort($names);

        return $names;
    }
}
