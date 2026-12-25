<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalServer;
use VoltTest\Engine;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\OnFail;
use VoltTest\Pick;
use VoltTest\Result\CheckResult;
use VoltTest\Result\Result;
use VoltTest\Result\StepResult;
use VoltTest\VoltTest;

/**
 * Real runs of the engine Composer installed in vendor/bin, against a local `php -S` server that
 * logs each request's target: skipIf(), onlyIf(), repeat(), forEach() and assert().
 *
 * Without load(), the one virtual user runs the scenario once, so every count is exact.
 */
#[Group('engine-smoke')]
class EngineConditionsLoopsSmokeTest extends TestCase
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

    public function testConditionsDecideWhetherAStepRunsAndSkipsAreCounted(): void
    {
        $test = $this->test()->vars(['plan' => 'free']);
        $scenario = $test->scenario('S');
        $scenario->step('Skip if true')->skipIf('true')->get($this->url('/skip-true'));
        $scenario->step('Only if false')->onlyIf('false')->get($this->url('/only-false'));
        $scenario->step('Skip if false')->skipIf('false')->get($this->url('/skip-false'));
        $scenario->step('Only if true')->onlyIf('true')->get($this->url('/only-true'));
        $scenario->step('A var and a status')->onlyIf('plan == "free" && status == 200')->get($this->url('/reads'));

        $result = $this->execute($test);

        $this->assertTrue($result->passed());
        $this->assertSame([0, 1], self::counts($result, 'Skip if true'));
        $this->assertSame([0, 1], self::counts($result, 'Only if false'));
        $this->assertSame([1, 0], self::counts($result, 'Skip if false'));
        $this->assertSame([1, 0], self::counts($result, 'Only if true'));
        $this->assertSame([1, 0], self::counts($result, 'A var and a status'));
        $this->assertSame(['/skip-false', '/only-true', '/reads'], $this->requests());
    }

    public function testRepeatStopsAfterTheRunThatMakesUntilTrue(): void
    {
        $test = $this->test();
        $scenario = $test->scenario('S');
        $scenario->step('First time')->get($this->url('/first'))->repeat(until: 'status == 200', max: 3);
        // The engine counts the calls from 0, so the third is ready.
        $scenario->step('Third time')->get($this->url('/poll?call=${counter}&ready=3'))
            ->extractJson('state', 'state')
            ->repeat(until: 'state == "ready"', max: 10);
        $scenario->step('After')->get($this->url('/after?state=${state}'));

        $result = $this->execute($test);

        $this->assertTrue($result->passed());
        $this->assertSame([1, 0], self::counts($result, 'First time'));
        $this->assertSame([3, 0], self::counts($result, 'Third time'));
        $this->assertSame(
            ['/first', '/poll?call=0&ready=3', '/poll?call=1&ready=3', '/poll?call=2&ready=3', '/after?state=ready'],
            $this->requests()
        );
    }

    public function testLoopsStartAfreshInEveryIteration(): void
    {
        $test = $this->test()->load(Load::constant(virtualUsers: 1, duration: '1s'));
        $scenario = $test->scenario('S');
        $scenario->step('List')->get($this->url('/list?ids=a1,b2'))->extractJson('ids', 'items[*].id', pick: Pick::All)->thinkTime('20ms');
        $scenario->step('Item')->forEach('id', in: '${ids}')->get($this->url('/item/${id}'));
        $scenario->step('First time')->get($this->url('/first'))->repeat(until: 'status == 200', max: 3);
        $scenario->step('Never')->get($this->url('/never'))->repeat(until: 'false', max: 3);

        $result = $this->execute($test);

        $iteration = ['/list?ids=a1,b2', '/item/a1', '/item/b2', '/first', '/never', '/never', '/never'];
        $requests = $this->requests();
        $iterations = intdiv(count($requests), count($iteration));
        $this->assertGreaterThanOrEqual(2, $iterations, 'Too few iterations to see a loop start again');
        // The load can end in the middle of the last iteration, which is then shorter.
        $expected = array_merge(...array_fill(0, $iterations + 1, $iteration));
        $this->assertSame(array_slice($expected, 0, count($requests)), $requests);
        $this->assertFalse($result->passed());
        // The last request can reach the server and still be cut off before its result counts.
        $this->assertGreaterThanOrEqual($iterations - 1, self::step($result, 'Never')->failedRequests);
    }

    public function testRepeatThatReachesMaxFailsTheStepAndTheRun(): void
    {
        $test = $this->test();
        $test->scenario('S')->step('Never ready')->get($this->url('/never'))->repeat(until: 'status == 500', max: 3);

        $result = $this->execute($test);

        $this->assertFalse($result->passed());
        $this->assertSame([3, 0], self::counts($result, 'Never ready'));
        $this->assertSame(1, self::step($result, 'Never ready')->failedRequests);
        $this->assertSame(['/never', '/never', '/never'], $this->requests());
    }

    public function testForEachRunsOncePerElementOfAnExtractedList(): void
    {
        $test = $this->test();
        $scenario = $test->scenario('S');
        $scenario->step('List')->get($this->url('/list?ids=a1,b2,c3'))->extractJson('ids', 'items[*].id', pick: Pick::All);
        $scenario->step('Item')->forEach('id', in: '${ids}')->get($this->url('/item?id=${id}'));
        $scenario->step('Some items')->forEach('id', in: '${ids}')->skipIf('id == "b2"')->get($this->url('/some?id=${id}'));

        $result = $this->execute($test);

        $this->assertTrue($result->passed());
        $this->assertSame([3, 0], self::counts($result, 'Item'));
        $this->assertSame([2, 1], self::counts($result, 'Some items'), 'the condition is read for each element');
        $this->assertSame(
            ['/list?ids=a1,b2,c3', '/item?id=a1', '/item?id=b2', '/item?id=c3', '/some?id=a1', '/some?id=c3'],
            $this->requests()
        );
    }

    public function testForEachRunsNothingForAnEmptyList(): void
    {
        $test = $this->test();
        $scenario = $test->scenario('S');
        $scenario->step('List')->get($this->url('/list'))->extractJson('ids', 'items[*].id', pick: Pick::All);
        $scenario->step('Item')->forEach('id', in: '${ids}')->get($this->url('/item?id=${id}'));

        $result = $this->execute($test);

        $this->assertTrue($result->passed());
        $this->assertSame(0, self::step($result, 'Item')->requests);
        $this->assertSame(['/list'], $this->requests());
    }

    public function testAssertIsCheckedAgainstTheResponseAndRecordsByDefault(): void
    {
        $test = $this->test();
        $test->scenario('S')->step('A')->get($this->url('/list?ids=a1,b2'))
            ->assert('status == 200', name: 'ok')
            ->assert(
                'len(json("items")) == 2 && json("items[1].id") == "b2" && body contains "a1" && duration_ms > 0 '
                    . '&& header("Content-Type") == "application/json" && cookie("none") == ""',
                name: 'reads the response'
            )
            ->assert('status == 500', name: 'wrong');

        $result = $this->execute($test);

        $this->assertTrue($result->passed(), 'a failed assert is only recorded');
        $this->assertSame([1, 0, 'record'], self::check($result, 'ok'));
        $this->assertSame([1, 0, 'record'], self::check($result, 'reads the response'));
        $this->assertSame([0, 1, 'record'], self::check($result, 'wrong'));
    }

    public function testAFailedAssertWithOnFailFailsTheRun(): void
    {
        $test = $this->test();
        $test->scenario('S')->step('A')->get($this->url('/ok'))->assert('status == 500', name: 'wrong', onFail: OnFail::Fail);

        $result = $this->execute($test);

        $this->assertFalse($result->passed());
        $this->assertSame([0, 1, 'fail'], self::check($result, 'wrong'));
    }

    private function execute(VoltTest $test): Result
    {
        $this->assertSame('2.0', $test->toArray()['schema_version']);

        return $test->run();
    }

    private function url(string $target): string
    {
        return $this->server->url() . $target;
    }

    /**
     * The request target of each request, in order, without the server helper's own to "/".
     *
     * @return list<string>
     */
    private function requests(): array
    {
        $log = $this->server->logFile();
        $this->assertNotNull($log);
        clearstatcache(true, $log);
        preg_match_all('/^request: [A-Z]+ (\S+?)\r?$/m', (string) file_get_contents($log), $matches);

        return array_values(array_filter($matches[1], static fn (string $target): bool => $target !== '/'));
    }

    /**
     * The step's requests and skipped.
     *
     * @return array{int, int}
     */
    private static function counts(Result $result, string $step): array
    {
        $found = self::step($result, $step);

        return [$found->requests, $found->skipped];
    }

    private static function step(Result $result, string $step): StepResult
    {
        return $result->scenario('S')->step($step);
    }

    /**
     * The check's passes, fails and onFail.
     *
     * @return array{int, int, string|null}
     */
    private static function check(Result $result, string $name): array
    {
        $checks = array_values(array_filter($result->checks, static fn (CheckResult $c): bool => $c->name === $name));
        self::assertCount(1, $checks, "check '{$name}'");
        self::assertSame('assert', $checks[0]->type);

        return [$checks[0]->passes, $checks[0]->fails, $checks[0]->onFail];
    }

    private function test(): VoltTest
    {
        return VoltTest::create('Conditions and loops')->engine(self::engine());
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
