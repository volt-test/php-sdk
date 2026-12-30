<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Threshold;
use VoltTest\ThresholdExpression;

/**
 * The SDK's metric lists and Threshold factories against the threshold table in the contract
 * README (a byte copy, see files/contract/SOURCE.md), so a metric added or changed there fails
 * here.
 */
class ThresholdContractTest extends TestCase
{
    private const README = __DIR__ . '/files/contract/README.md';

    private const WORDS = ['below', 'atMost', 'above', 'atLeast', 'exactly'];

    // More of these is better, so a value without a word means at least.
    private const AT_LEAST_FIRST = ['checkRate', 'requests', 'iterations', 'rps'];

    // The value type each kind's factory takes, as reflection prints it.
    private const KIND_TYPES = [
        'duration' => 'VoltTest\\Duration|string|null',
        'rate' => '?string',
        'count' => '?int',
        'throughput' => 'int|float|null',
        'size' => 'string|int|null',
    ];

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

    public function testThresholdHasMakeAndOneFactoryPerMetric(): void
    {
        $want = array_map(self::factory(...), array_keys(self::contractMetrics()));
        $want[] = 'make';
        $got = [];
        foreach ((new \ReflectionClass(Threshold::class))->getMethods() as $method) {
            if ($method->isPublic() && $method->isStatic()) {
                $got[] = $method->getName();
            }
        }

        $this->assertSame(self::sorted($want), self::sorted($got));
    }

    public function testEachFactoryTakesTheFiveWordsWithItsKindsType(): void
    {
        $class = new \ReflectionClass(Threshold::class);
        foreach (self::contractMetrics() as $metric => $kind) {
            $method = $class->getMethod(self::factory($metric));
            $params = [];
            foreach ($method->getParameters() as $param) {
                $this->assertTrue($param->isDefaultValueAvailable(), "{$method->getName()}() \${$param->getName()} has a default");
                $this->assertNull($param->getDefaultValue());
                $params[$param->getName()] = (string) $param->getType();
            }

            $words = in_array($method->getName(), self::AT_LEAST_FIRST, true) ? ['atLeast', 'below', 'atMost', 'above', 'exactly'] : self::WORDS;
            $this->assertSame(array_fill_keys($words, self::KIND_TYPES[$kind]), $params, $method->getName() . '()');
            // PHP 8.5 prints self as the class name.
            $this->assertContains((string) $method->getReturnType(), ['self', Threshold::class]);
        }
    }

    public function testFactoryNames(): void
    {
        $this->assertSame('p999', self::factory('p99.9'));
        $this->assertSame('ttfbP999', self::factory('ttfb_p99.9'));
        $this->assertSame('errorRate', self::factory('error_rate'));
        $this->assertSame('iterationDurationP999', self::factory('iteration_duration_p99.9'));
        $this->assertSame('rps', self::factory('rps'));
    }

    /**
     * The Threshold factory for a metric: camelCase with '.' dropped, so p99.9 is p999.
     */
    public static function factory(string $metric): string
    {
        return lcfirst(str_replace('_', '', ucwords(str_replace('.', '', $metric), '_')));
    }

    /**
     * Metric name => kind, from the table under "## Thresholds".
     *
     * @return array<string, string>
     */
    public static function contractMetrics(): array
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
    public static function contractNotOnAStep(): array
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
