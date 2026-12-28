<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalServer;
use VoltTest\Engine;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\OnFail;
use VoltTest\Result\Failure;
use VoltTest\Result\Result;
use VoltTest\Result\ThresholdResult;
use VoltTest\VoltTest;

/**
 * Real runs of the engine Composer installed in vendor/bin, against a local `php -S` server: when
 * failed requests make the result Failed, with the added "failed < 1" and with an own error limit.
 *
 * A test without a load runs its scenario once, with one virtual user, so the counts are exact. The
 * server answers one request at a time, so a request that is left waiting is the last of its test.
 */
#[Group('engine-smoke')]
class EngineErrorLimitSmokeTest extends TestCase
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

    // --- the added limit ---

    public function testAHealthyTestIsPassed(): void
    {
        $test = $this->shop();
        $test->scenario('Buyer')->step('Checkout')->get('/checkout')->checkStatus(200);

        $result = $test->run();

        $this->assertTrue($result->passed());
        $this->assertSame(1, $result->summary->requests);
        $this->assertSame([['failed < 1', true, 0.0]], self::thresholds($result));
    }

    public function testARequestThatTimesOutMakesTheResultFailed(): void
    {
        $test = $this->shop();
        $buyer = $test->scenario('Buyer');
        $buyer->step('Home')->get('/');
        $buyer->step('Checkout')->get('/slow?ms=10000')->timeout('1s');

        $result = $test->run();

        $this->assertFalse($result->passed());
        $this->assertSame('completed', $result->status);
        $this->assertSame(['failed < 1 (actual 1 failed request)'], self::failures($result));
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('[Checkout]', $result->errors[0]->type);
    }

    public function testA500WithoutACheckMakesTheResultFailed(): void
    {
        $test = $this->shop();
        $test->scenario('Buyer')->step('Checkout')->get('/status/500');

        $result = $test->run();

        $this->assertFalse($result->passed());
        $this->assertSame('completed', $result->status);
        $this->assertSame(['failed < 1 (actual 1 failed request)'], self::failures($result));
    }

    public function testA404InATeardownScenarioMakesTheResultFailed(): void
    {
        $test = $this->shop();
        $test->scenario('Buyer')->step('Home')->get('/');
        $test->scenario('Cleanup')->teardown()->step('Delete')->delete('/status/404');

        $result = $test->run();

        $this->assertFalse($result->passed());
        $this->assertSame(1, $result->summary->failedRequests);
        $this->assertSame(['failed < 1 (actual 1 failed request)'], self::failures($result));
    }

    // --- with checks ---

    public function testAFailedCheckOnA200AlsoFailsTheRequest(): void
    {
        $test = $this->shop();
        $test->scenario('Buyer')->step('Checkout')->get('/checkout')
            ->checkBodyContains('paid', name: 'is paid', onFail: OnFail::Fail);

        $result = $test->run();

        $this->assertFalse($result->passed());
        $this->assertSame([
            'failed < 1 (actual 1 failed request)',
            'Buyer/Checkout: check "is paid" failed 1 of 1 (0% passed)',
        ], self::failures($result));
    }

    public function testAMissingRequiredValueOnA200AlsoFailsTheRequest(): void
    {
        $test = $this->shop();
        $test->scenario('Buyer')->step('Checkout')->get('/checkout')->extractJson('order_id', 'order.id', required: true);

        $result = $test->run();

        $this->assertFalse($result->passed());
        $this->assertSame([
            'failed < 1 (actual 1 failed request)',
            'Buyer/Checkout: check "extract order_id" failed 1 of 1 (0% passed)',
        ], self::failures($result));
    }

    public function testARecordedStatusCheckOnA500IsStillAFailedRequest(): void
    {
        $test = $this->shop();
        $test->scenario('Buyer')->step('Checkout')->get('/status/500')->checkStatus(200, onFail: OnFail::Record);

        $result = $test->run();

        $this->assertFalse($result->passed());
        $this->assertSame(['failed < 1 (actual 1 failed request)'], self::failures($result));
    }

    public function testARecordedStatusCheckOnA201IsPassed(): void
    {
        $test = $this->shop();
        $test->scenario('Buyer')->step('Checkout')->get('/status/201')->checkStatus(200, onFail: OnFail::Record);

        $result = $test->run();

        $this->assertTrue($result->passed());
        $this->assertCount(1, $result->checks);
        $this->assertSame(1, $result->checks[0]->fails);
        $this->assertSame([['failed < 1', true, 0.0]], self::thresholds($result));
    }

    // --- an own limit that allows every failed request ---

    public function testAFailedStatusCheckIsEnoughWithAnOwnLimit(): void
    {
        $test = $this->shop()->thresholds(['error_rate <= 100%']);
        $test->scenario('Buyer')->step('Checkout')->get('/status/500')->checkStatus(200, name: 'ok');

        $result = $test->run();

        $this->assertFalse($result->passed());
        $this->assertSame([['error_rate <= 100%', true, 100.0]], self::thresholds($result));
        $this->assertSame(['Buyer/Checkout: check "ok" failed 1 of 1 (0% passed)'], self::failures($result));
    }

    public function testAStressTestThatAcceptsErrorsIsPassed(): void
    {
        $test = $this->shop()->thresholds(['error_rate <= 100%']);
        $test->scenario('Buyer')->step('Checkout')->get('/status/500')->checkStatus(200, onFail: OnFail::Record);

        $result = $test->run();

        $this->assertTrue($result->passed());
        $this->assertSame(1, $result->summary->failedRequests);
        $this->assertSame([['error_rate <= 100%', true, 100.0]], self::thresholds($result));
    }

    public function testATestWithoutAnyAnswerIsFailedAndHasNoFailures(): void
    {
        $test = $this->shop()->thresholds(['error_rate <= 100%']);
        $test->scenario('Buyer')->step('Checkout')->get('/slow?ms=10000')->timeout('1s');

        $result = $test->run();

        $this->assertFalse($result->passed());
        $this->assertSame('completed', $result->status);
        $this->assertSame([['error_rate <= 100%', true, 100.0]], self::thresholds($result));
        $this->assertSame([], $result->failures());
        $this->assertCount(1, $result->errors);
        $this->assertStringContainsString('[Checkout]', $result->errors[0]->type);
    }

    // --- a request still waiting when the test ends ---

    public function testARequestStillWaitingAtTheEndIsNotAFailedRequest(): void
    {
        $test = $this->shopLeftWaiting();

        $result = $test->run();

        $this->assertTrue($result->passed());
        // Home was answered: without any answer the result would be Failed, whatever the thresholds say.
        $this->assertSame([1, 0], [$result->summary->requests, $result->summary->failedRequests]);
        $this->assertSame(1, $result->summary->interruptedIterations);
        $this->assertSame([['failed < 1', true, 0.0]], self::thresholds($result));
    }

    public function testAnInterruptedIterationsLimitCatchesTheWaitingRequest(): void
    {
        $test = $this->shopLeftWaiting()->thresholds(['interrupted_iterations < 1']);

        $result = $test->run();

        $this->assertFalse($result->passed());
        $this->assertSame([1, 0], [$result->summary->requests, $result->summary->failedRequests]);
        $this->assertSame(
            [['interrupted_iterations < 1', false, 1.0], ['failed < 1', true, 0.0]],
            self::thresholds($result)
        );
        $this->assertSame(['interrupted_iterations < 1 (actual 1)'], self::failures($result));
    }

    // --- helpers ---

    private function shop(): VoltTest
    {
        return VoltTest::create('Shop')->engine(self::engine())->target($this->server->url());
    }

    /**
     * A test that ends after about 3 seconds, while its checkout still waits for an answer that takes 20.
     */
    private function shopLeftWaiting(): VoltTest
    {
        $test = $this->shop()->load(Load::constant(virtualUsers: 1, duration: '3s', stopGrace: '100ms'));
        $buyer = $test->scenario('Buyer');
        $buyer->step('Home')->get('/');
        $buyer->step('Checkout')->get('/slow?ms=20000');

        return $test;
    }

    /**
     * Each threshold's expression, whether it passed and its number.
     *
     * @return list<array{string, bool, float|null}>
     */
    private static function thresholds(Result $result): array
    {
        return array_map(static fn (ThresholdResult $t): array => [$t->expr, $t->passed, $t->actual], $result->thresholds);
    }

    /**
     * @return list<string>
     */
    private static function failures(Result $result): array
    {
        return array_map(static fn (Failure $failure): string => $failure->describe(), $result->failures());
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
