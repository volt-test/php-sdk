<?php

namespace Tests\Units\Checks;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Checks\Comparison;
use VoltTest\Duration;
use VoltTest\Step;
use VoltTest\Threshold;

class ComparisonDurationTest extends TestCase
{
    /**
     * @return array<string, array{string, Duration, string}> word, value, comparison
     */
    public static function durations(): array
    {
        return [
            'whole milliseconds' => ['below', Duration::milliseconds(500), '< 500ms'],
            'seconds' => ['atMost', Duration::seconds(2), '<= 2000ms'],
            'half a millisecond' => ['below', self::ns(500_000), '< 0.5ms'],
            'one nanosecond' => ['below', self::ns(1), '< 0.000001ms'],
            'sub-ms with a whole part' => ['above', self::ns(51_679_000), '> 51.679ms'],
            'zero' => ['atLeast', Duration::of(), '>= 0ms'],
            'largest factory value' => ['atLeast', Duration::milliseconds(9_223_372_036_854), '>= 9223372036854ms'],
            'largest value' => ['exactly', self::ns(PHP_INT_MAX), '== 9223372036854.775807ms'],
        ];
    }

    #[DataProvider('durations')]
    public function testDurationIsWrittenAsDecimalMilliseconds(string $word, Duration $value, string $expected): void
    {
        $words = ['below' => null, 'atMost' => null, 'above' => null, 'atLeast' => null, 'exactly' => null];
        $words[$word] = $value;

        $comparison = Comparison::duration('checkResponseTime', $words);

        $this->assertSame($expected, $comparison);
        $pattern = (new \ReflectionClassConstant(Comparison::class, 'DURATION'))->getValue();
        $this->assertIsString($pattern);
        $this->assertMatchesRegularExpression($pattern, explode(' ', $comparison, 2)[1]);
    }

    public function testOneNanosecondReachesThresholdsAndChecks(): void
    {
        $this->assertSame('p95 < 0.000001ms', Threshold::p95(below: self::ns(1))->expression());

        $step = (new Step('Home'))->get('http://127.0.0.1/')->checkResponseTime(below: self::ns(1));
        $this->assertSame([['type' => 'timing', 'duration' => '< 0.000001ms']], $step->toArray()['checks'] ?? null);
    }

    public function testLargestValueReachesThresholdsAndChecks(): void
    {
        $this->assertSame('p99 <= 9223372036854.775807ms', Threshold::p99(atMost: self::ns(PHP_INT_MAX))->expression());

        $step = (new Step('Home'))->get('http://127.0.0.1/')->checkResponseTime(atMost: self::ns(PHP_INT_MAX));
        $this->assertSame([['type' => 'timing', 'duration' => '<= 9223372036854.775807ms']], $step->toArray()['checks'] ?? null);
    }

    private static function ns(int $nanoseconds): Duration
    {
        $duration = Duration::fromNanoseconds($nanoseconds);
        self::assertNotNull($duration);

        return $duration;
    }
}
