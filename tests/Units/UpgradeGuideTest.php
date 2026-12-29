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

    // samples/ from the contract, unchanged; see files/contract/SOURCE.md.
    private const SAMPLE = __DIR__ . '/files/contract/samples/threshold-failed/result.json';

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
            'the cookies that responses set are sent back by default; `$scenario->cookies(false)` turns that off',
            "`cookies(['locale' => 'en-GB'])` on the test, a scenario or a step",
            "a step's `clearCookies()` drops the ones its own scenario kept",
            '`header()` replaces an earlier header of the same name in any case',
            "pass a list: `header('Accept', ['application/json', 'text/plain'])`",
            "`host('shop.example.com')` sets the Host header",
        ] as $needle) {
            $this->assertStringContainsString($needle, $opening);
        }
    }

    /**
     * The opening section's lines on what an iteration starts with, which the engine smoke tests pin.
     */
    public function testOpeningSectionStatesThatEveryIterationIsANewVisitor(): void
    {
        $opening = self::opening();

        foreach ([
            'Every iteration now starts as a new visitor: no cookies, and no extracted values except those of a `runOnce()` scenario',
            'Scenarios never share cookies or extracted values',
            'In 1.x each virtual user kept its extracted values for the whole test, in every scenario',
            'its cookies too when you called `autoHandleCookies()`, which is gone',
            'A `${name}` with no value is sent as written, unless `vars()` has that name; 1.x sent nothing in its place',
            // Log in once.
            'To log in once per virtual user, put `oncePerVu()` on the login step',
            'all its cookies and the values its `oncePerVu()` steps extract; its other values still start unset in every iteration',
            "A condition on the login can't replace it, and no error names the cause",
            "with `onlyIf('iteration == 0')` the later iterations are logged out",
            'with `skipIf(\'token != ""\')` the login runs in every iteration',
            // Paging, and one login for several scenarios.
            'extracts the next page starts from page one in every iteration',
            "put `cookies(['sid' => '\${sid}'])` on each of the other scenarios",
            "Don't put it on the whole test: the login itself would then send the text `sid=\${sid}`",
            'VoltTest Cloud refuses `runOnce()` scenarios for now; there, give each scenario its own `oncePerVu()` login',
        ] as $needle) {
            $this->assertStringContainsString($needle, $opening);
        }
    }

    /**
     * The opening section's paragraphs on failed requests: one line for each behaviour they state.
     */
    public function testOpeningSectionStatesWhenAFailedRequestMakesTheResultFailed(): void
    {
        $opening = self::opening();

        foreach ([
            // The added limit, and what counts as a failed request.
            'When a test has no error limit of its own, the SDK adds the threshold `failed < 1`: one failed request makes the result Failed',
            'The test still runs to its end',
            'when no answer comes back before its timeout (a refused or dropped connection too)',
            'when a check with `OnFail::Fail` or `OnFail::Abort` fails on it',
            'an extractor with `required: true` counts as such a check, unless it has `onFail: OnFail::Record`',
            'A step without a status check expects 200 to 399, or the list in `expectedStatuses()`',
            '1.x counted 200 to 499 as success, so a test that gets a 404 or a 429 can now end as Failed',
            'use `checkStatus(404)` on the step',
            'Requests in a `teardown()` scenario count too',
            // An error limit of your own.
            "An error limit of your own replaces the added one: any `error_rate` or `failed` threshold in the test's `thresholds()`",
            'A limit on a scenario or a step does not',
            "`thresholds(['error_rate < 1%'])` allows a few failed requests",
            '`error_rate <= 100%` allows all of them, but a test where no request got any answer is still Failed',
            'The added limit is in `toArray()`, `toJson()` and `$result->thresholds`',
            'A test read by `fromJson()` keeps what its JSON says, and none is added',
            // Checks.
            'A failed `checkStatus()` makes the result Failed, also when the test has its own error limit',
            'With `onFail: OnFail::Record` it is only counted, but a request with a status outside 200 to 399 (or outside your `expectedStatuses()`) still counts as failed',
            "needs both `thresholds(['error_rate <= 100%'])` and `checkStatus(200, onFail: OnFail::Record)`",
            // A request still waiting at the end.
            'A request that is still waiting when the test ends is not counted as failed',
            'only when its timeout runs out before the stop grace does, and both are 30 seconds by default',
            'a short test of a page that never answers can pass',
            'Set a request timeout well below the length of the test, and look at `$result->summary->interruptedIterations`',
            'The threshold `interrupted_iterations < 1` makes the result Failed when an iteration was cut off at the end',
            'Leave it out when one iteration normally takes longer than the stop grace',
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
