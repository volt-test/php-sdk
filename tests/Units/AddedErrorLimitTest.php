<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Scenarios\BuyerScenario;
use Tests\Scenarios\LimitedScenario;
use Tests\Units\Cloud\CloudTestCase;
use VoltTest\Load\Load;
use VoltTest\Threshold;
use VoltTest\VoltTest;

/**
 * The threshold "failed < 1", which a test gets when it has no error limit of its own.
 */
class AddedErrorLimitTest extends CloudTestCase
{
    // Written out here so the test doesn't read the code it checks.
    private const LIMIT = 'failed < 1';

    private const TARGET = 'https://shop.example.com';

    // --- which tests get it ---

    /**
     * The thresholds given, and the ones written.
     *
     * @return array<string, array{list<string|Threshold>, list<string|array{expr: string, abort_on_fail: true}>}>
     */
    public static function thresholdLists(): array
    {
        return [
            // No error limit: it is added, after the test's own.
            'none' => [[], [self::LIMIT]],
            'response time' => [['p95 < 1s'], ['p95 < 1s', self::LIMIT]],
            'two, kept in order' => [['p95 < 1s', 'rps > 1'], ['p95 < 1s', 'rps > 1', self::LIMIT]],
            'check_rate' => [['check_rate > 99%'], ['check_rate > 99%', self::LIMIT]],
            'requests' => [['requests >= 2'], ['requests >= 2', self::LIMIT]],
            'interrupted_iterations' => [['interrupted_iterations < 1'], ['interrupted_iterations < 1', self::LIMIT]],
            'a longer name, unknown to the SDK' => [['failed_steps < 1'], ['failed_steps < 1', self::LIMIT]],
            'typed check_rate that stops the test' => [
                [Threshold::checkRate(above: '99%')->abortOnFail()],
                [['expr' => 'check_rate > 99%', 'abort_on_fail' => true], self::LIMIT],
            ],

            // An error limit of its own: nothing is added.
            'error_rate' => [['error_rate < 5%'], ['error_rate < 5%']],
            'failed' => [['failed < 10'], ['failed < 10']],
            'every failed request allowed' => [['error_rate <= 100%'], ['error_rate <= 100%']],
            'the last of two' => [['p95 < 1s', 'failed < 10'], ['p95 < 1s', 'failed < 10']],
            'the second of three' => [['p95 < 1s', 'error_rate < 5%', 'rps > 1'], ['p95 < 1s', 'error_rate < 5%', 'rps > 1']],
            'a tab before and no spaces' => [["\terror_rate<5%"], ["\terror_rate<5%"]],
            'typed error_rate' => [[Threshold::errorRate(below: '5%')], ['error_rate < 5%']],
            'typed failed' => [[Threshold::failed(below: 10)], ['failed < 10']],
            'typed error_rate that stops the test' => [
                [Threshold::errorRate(below: '5%')->abortOnFail()],
                [['expr' => 'error_rate < 5%', 'abort_on_fail' => true]],
            ],
            'typed failed that stops the test' => [
                [Threshold::failed(below: 10)->abortOnFail()],
                [['expr' => 'failed < 10', 'abort_on_fail' => true]],
            ],
        ];
    }

    /**
     * @param list<string|Threshold> $given
     * @param list<string|array{expr: string, abort_on_fail: true}> $written
     */
    #[DataProvider('thresholdLists')]
    public function testEveryOutputHasTheSameThresholds(array $given, array $written): void
    {
        $test = self::shop()->thresholds($given);

        $this->assertSame($written, self::thresholds($test->toArray()), 'toArray()');
        $this->assertSame($written, self::thresholds($test->toArray()), 'a second toArray()');
        $this->assertSame($written, self::thresholds(self::decoded($test->toJson())), 'toJson()');
        $this->assertSame($written, self::thresholds($this->sentByRun($test)), 'run()');
        $this->assertSame($written, self::thresholds($this->sentByCloud($test)), 'cloud()');
        $this->assertSame($written, self::thresholds($test->toArray()), 'toArray() after run() and cloud()');
    }

    public function testATestThatNeverCallsThresholdsGetsTheLimit(): void
    {
        $this->assertSame([self::LIMIT], self::thresholds(self::shop()->toArray()));
    }

    public function testTheLastThresholdsCallDecides(): void
    {
        $test = self::shop()->thresholds(['error_rate < 5%']);
        $this->assertSame(['error_rate < 5%'], self::thresholds($test->toArray()));

        $test->thresholds(['p95 < 1s']);
        $this->assertSame(['p95 < 1s', self::LIMIT], self::thresholds($test->toArray()));

        $test->thresholds(['failed < 10']);
        $this->assertSame(['failed < 10'], self::thresholds($test->toArray()));
    }

    // --- limits below the test level ---

    public function testALimitOnAScenarioOrAStepDoesNotReplaceIt(): void
    {
        $onScenario = self::shop();
        $onScenario->scenario('Visitor')->thresholds(['error_rate < 5%'])->step('Cart')->get('/cart');
        $onStep = self::shop();
        $onStep->scenario('Visitor')->step('Cart')->get('/cart')->thresholds(['failed < 3']);

        $this->assertSame([self::LIMIT], self::thresholds($onScenario->toArray()));
        $this->assertSame([self::LIMIT], self::thresholds($onStep->toArray()));
    }

    public function testAScenarioClassRunAloneGetsTheLimit(): void
    {
        $test = VoltTest::forScenario(BuyerScenario::class, self::TARGET, Load::constant(1), [], [], []);

        $this->assertSame([self::LIMIT], self::thresholds($this->sentByRun($test)));
    }

    public function testALimitInConfigureStaysOnTheScenario(): void
    {
        $test = VoltTest::forScenario(LimitedScenario::class, self::TARGET, Load::constant(1), [], [], []);
        $sent = $this->sentByRun($test);

        $this->assertSame([self::LIMIT], self::thresholds($sent));
        $this->assertIsArray($sent['scenarios']);
        $this->assertIsArray($sent['scenarios'][0]);
        $this->assertSame(['error_rate < 5%'], $sent['scenarios'][0]['thresholds'] ?? null);
    }

    // --- fromJson() ---

    public function testATestFromJsonWithoutThresholdsGetsNone(): void
    {
        $test = VoltTest::fromJson(self::definition());

        $this->assertArrayNotHasKey('thresholds', $test->toArray());
        $this->assertArrayNotHasKey('thresholds', $this->sentByRun($test));
        $this->assertArrayNotHasKey('thresholds', $this->sentByCloud($test));
    }

    public function testATestFromJsonKeepsOnlyTheThresholdsItHas(): void
    {
        $test = VoltTest::fromJson(self::definition(['p95 < 1s']));

        $this->assertSame(['p95 < 1s'], self::thresholds($test->toArray()));
        $this->assertSame(['p95 < 1s'], self::thresholds($this->sentByRun($test)));
        $this->assertSame(['p95 < 1s'], self::thresholds($this->sentByCloud($test)));
    }

    public function testThresholdsOnATestFromJsonReplaceTheLimitInItsJson(): void
    {
        $test = VoltTest::fromJson(self::definition([self::LIMIT]));
        $this->assertSame([self::LIMIT], self::thresholds($test->toArray()));

        $test->thresholds(['p95 < 1s']);
        $this->assertSame(['p95 < 1s'], self::thresholds($test->toArray()));
    }

    // --- the exported JSON ---

    public function testAnExportedTestReadsBackTheSame(): void
    {
        $json = self::shop()->toJson();
        $copy = VoltTest::fromJson($json);

        $this->assertSame($json, $copy->toJson());
        $this->assertSame([self::LIMIT], self::thresholds($this->sentByRun($copy)));
    }

    public function testTheLimitKeepsTheDefinitionsKeyOrder(): void
    {
        $test = self::shop()
            ->http(timeout: '5s', maxRedirects: 3)
            ->tls(insecureSkipVerify: true)
            ->cookies(['locale' => 'en-GB'])
            ->vars(['currency' => 'EUR']);

        $this->assertSame(
            ['schema_version', 'name', 'virtual_users', 'http_timeout', 'target', 'thresholds', 'http', 'tls', 'cookies', 'vars', 'scenarios'],
            array_keys($test->toArray())
        );
        $this->assertSame($test->toJson(), VoltTest::fromJson($test->toJson())->toJson());
    }

    // --- helpers ---

    private static function shop(): VoltTest
    {
        $test = VoltTest::create('Shop')->target(self::TARGET);
        $test->scenario('Buyer')->step('Home')->get('/');

        return $test;
    }

    /**
     * A definition as another tool writes it, without a thresholds key unless some are given.
     *
     * @param list<string>|null $thresholds
     */
    private static function definition(?array $thresholds = null): string
    {
        $definition = [
            'schema_version' => '2.0',
            'name' => 'Shop',
            'virtual_users' => 1,
            'scenarios' => [
                ['name' => 'Buyer', 'steps' => [['name' => 'Home', 'request' => ['method' => 'GET', 'url' => self::TARGET . '/']]]],
            ],
        ];
        if ($thresholds !== null) {
            $definition['thresholds'] = $thresholds;
        }

        return json_encode($definition, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<array-key, mixed> $definition
     */
    private static function thresholds(array $definition): mixed
    {
        return $definition['thresholds'] ?? null;
    }

    /**
     * The definition run() gives the engine.
     *
     * @return array<array-key, mixed>
     */
    private function sentByRun(VoltTest $test): array
    {
        $manager = $this->engine('{"passed":true,"status":"completed"}' . "\n");
        $this->on($manager, $test)->run();

        return self::decoded($manager->getWrittenInput());
    }

    /**
     * The definition a cloud run gives the engine.
     *
     * @return array<array-key, mixed>
     */
    private function sentByCloud(VoltTest $test): array
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $this->on($manager, $test)->cloud(self::KEY)->dispatch();

        return self::decoded($manager->getWrittenInput());
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function decoded(string $json): array
    {
        $definition = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($definition);
        self::assertSame('2.0', $definition['schema_version'] ?? null);

        return $definition;
    }
}
