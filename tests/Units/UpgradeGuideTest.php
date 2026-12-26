<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Result\Result;

/**
 * UPGRADE.md's TestResult table: one row per 1.x getter, and each replacement, run against the
 * contract's threshold-failed sample, gives the value the getter stood for.
 */
class UpgradeGuideTest extends TestCase
{
    private const GUIDE = __DIR__ . '/../../UPGRADE.md';

    private const SECTION = '## TestResult is now Result';

    // samples/ from volt-test/contract v0.10.0, unchanged.
    private const SAMPLE = __DIR__ . '/files/contract-v0.10.0/samples/threshold-failed/result.json';

    public function testTableHasOneRowPerTestResultGetter(): void
    {
        $rows = self::tableRows();

        $this->assertSame(array_keys(self::getters()), array_keys($rows));
        $this->assertCount(14, $rows);
    }

    #[DataProvider('getters')]
    public function testRowNamesTheReplacement(string $replacement, \Closure $read, mixed $expected): void
    {
        $getter = (string) $this->dataName();

        $this->assertSame($replacement, self::tableRows()[$getter] ?? null, "UPGRADE.md's row for {$getter}()");
    }

    #[DataProvider('getters')]
    public function testReplacementGivesTheGettersValue(string $replacement, \Closure $read, mixed $expected): void
    {
        $value = $read(self::sample());

        if (is_float($expected)) {
            $this->assertIsFloat($value);
            $this->assertEqualsWithDelta($expected, $value, 0.0001);
        } else {
            $this->assertSame($expected, $value);
        }
    }

    /**
     * Only the lines that state a behaviour, so the guide's wording can change around them.
     */
    public function testSectionStatesTheBehaviourChanges(): void
    {
        $section = self::section();

        foreach ([
            '`toMilliseconds()`',
            'includes any stop grace',
            'the SDK prints nothing',
            'returns a `Result` with `passed()` false',
            "`toArray()` is the engine's result document",
        ] as $needle) {
            $this->assertStringContainsString($needle, $section);
        }
    }

    /**
     * The opening section's redirect lines, which state 2.0 behaviour the redirect tests pin.
     */
    public function testOpeningSectionStatesTheRedirectChange(): void
    {
        $opening = self::opening();

        foreach ([
            'follow redirects by default, at most 10 per request, and checks and extractors see the final response',
            '1.x never followed them, so they saw the 3xx',
            "A 1.x step with `validateStatus('moved', 302)` becomes `followRedirects(false)->checkStatus(302, name: 'moved')`",
            '`followRedirects(false)` turns following off for one step and `$test->http(followRedirects: false)` for the whole test',
            "the step's setting wins",
            '`followRedirects(true, max: 3)` on a step or `$test->http(maxRedirects: 3)`',
            'a request that needs more fails with `too_many_redirects`',
        ] as $needle) {
            $this->assertStringContainsString($needle, $opening);
        }
    }

    /**
     * The opening section's cookie and header lines, which state 2.0 behaviour the builder tests pin.
     */
    public function testOpeningSectionStatesTheCookieAndHeaderChanges(): void
    {
        $opening = self::opening();

        foreach ([
            'keeps the cookies its responses set and sends them back, by default; `$scenario->cookies(false)` turns that off',
            '1.x kept none unless you called `autoHandleCookies()`',
            "`cookies(['locale' => 'en-GB'])` on the test, a scenario or a step",
            "`clearCookies()` drops the kept ones",
            '`header()` replaces an earlier header of the same name in any case',
            "pass a list: `header('Accept', ['application/json', 'text/plain'])`",
            "`host('shop.example.com')` sets the Host header",
        ] as $needle) {
            $this->assertStringContainsString($needle, $opening);
        }
    }

    public function testOpeningSectionNamesTheScenarioBuilder(): void
    {
        $this->assertStringContainsString(
            '| `VoltTest\Scenario` as a type, or `new Scenario(\'Buyer\')`'
                . ' | `VoltTest\ScenarioBuilder`, which `$test->scenario(\'Buyer\')` returns |',
            self::opening()
        );
    }

    /**
     * Each 1.x TestResult getter, keyed without "()": the replacement cell as UPGRADE.md writes
     * it, the replacement as code, and what it gives for the threshold-failed sample.
     *
     * @return array<string, array{string, \Closure(Result): mixed, mixed}>
     */
    public static function getters(): array
    {
        return [
            'getDuration' => ['`$result->duration`', static fn (Result $r): ?string => $r->duration?->__toString(), '5s9.347ms'],
            'getTotalRequests' => ['`->summary->requests`', static fn (Result $r): int => $r->summary->requests, 236],
            'getSuccessRate' => ['`100 - ->summary->errorRate`', static fn (Result $r): float => 100 - $r->summary->errorRate, 82.2034],
            'getRequestsPerSecond' => ['`->summary->rps`', static fn (Result $r): float => $r->summary->rps, 47.044597580811306],
            'getSuccessRequests' => ['`->summary->successfulRequests`', static fn (Result $r): int => $r->summary->successfulRequests, 194],
            'getFailedRequests' => ['`->summary->failedRequests`', static fn (Result $r): int => $r->summary->failedRequests, 42],
            'getMinResponseTime' => ['`->summary->min` (whole ms)', static fn (Result $r): ?int => $r->summary->min?->toNanoseconds(), 0],
            'getAvgResponseTime' => ['`->summary->avg` (whole ms)', static fn (Result $r): ?int => $r->summary->avg?->toNanoseconds(), 42_000_000],
            'getMaxResponseTime' => ['`->summary->max`', static fn (Result $r): ?string => $r->summary->max?->__toString(), '52.672ms'],
            'getMedianResponseTime' => ['`->summary->p50`', static fn (Result $r): ?string => $r->summary->p50?->__toString(), '51.327ms'],
            'getP95ResponseTime' => ['`->summary->p95`', static fn (Result $r): ?string => $r->summary->p95?->__toString(), '51.679ms'],
            'getP99ResponseTime' => ['`->summary->p99`', static fn (Result $r): ?string => $r->summary->p99?->__toString(), '51.743ms'],
            'getRawOutput' => ['`->toJson()` (the document, not text)', static fn (Result $r): string => $r->toJson(), substr(self::sampleJson(), 0, -1)],
            'getAllMetrics' => ['`->toArray()`', static fn (Result $r): array => $r->toArray(), json_decode(self::sampleJson(), true)],
        ];
    }

    /**
     * Every row of the section's table, getter => replacement cell; a line of the table that
     * is not a getter row is kept under its own text, so it fails the comparison.
     *
     * @return array<string, string>
     */
    private static function tableRows(): array
    {
        $rows = [];
        foreach (explode("\n", self::section()) as $line) {
            if (! str_starts_with($line, '|') || $line === '| 1.x getter | 2.0 replacement |' || $line === '|---|---|') {
                continue;
            }
            if (preg_match('/^\| `(get[A-Za-z0-9]+)\(\)` \| (.+) \|$/', $line, $match) === 1 && ! isset($rows[$match[1]])) {
                $rows[$match[1]] = $match[2];
            } else {
                $rows[$line] = $line;
            }
        }

        return $rows;
    }

    /**
     * The guide up to its first "## " heading.
     */
    private static function opening(): string
    {
        $guide = (string) file_get_contents(self::GUIDE);
        $end = strpos($guide, "\n## ");
        self::assertNotFalse($end);

        return substr($guide, 0, $end);
    }

    private static function section(): string
    {
        $guide = (string) file_get_contents(self::GUIDE);
        $start = strpos($guide, self::SECTION . "\n");
        self::assertNotFalse($start, 'UPGRADE.md has no "' . self::SECTION . '" section');
        $section = substr($guide, $start + strlen(self::SECTION));
        $next = strpos($section, "\n## ");

        return $next === false ? $section : substr($section, 0, $next);
    }

    private static function sample(): Result
    {
        $result = Result::fromEngineOutput(self::sampleJson());
        self::assertNotNull($result);

        return $result;
    }

    private static function sampleJson(): string
    {
        return (string) file_get_contents(self::SAMPLE);
    }
}
