<?php

namespace Tests\Units\Cloud;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ChecksTraces;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudClient;
use VoltTest\Exceptions\CloudException;
use VoltTest\Exceptions\ConfigException;
use VoltTest\VoltTest;

/**
 * cloud() and then run() started a cloud run in 1.x. run() is always local now, and says so when
 * nothing was done with the client cloud() returned.
 */
class UnusedCloudClientTest extends CloudTestCase
{
    use ChecksTraces;

    private const MESSAGE = 'cloud() was called, but no cloud run was started, and run() always runs the test on this machine. '
        . 'For a cloud run, replace run() with cloud(...)->dispatch()->wait()->result(). To run the test here, remove cloud().';

    private TestableProcessManager $engine;

    private VoltTest $test;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = $this->engine(TestableProcessManager::PASSED_DOCUMENT . "\n");
        $this->test = $this->test($this->engine);
    }

    public function testRunRefusesATestWhoseClientWasDropped(): void
    {
        $this->test->cloud(self::KEY);

        $this->assertRefused($this->test);
        $this->assertRefused($this->test);
        // Before anything else is checked.
        $this->assertRefused($this->test, ['TOKEN' => 1]);
        $this->assertFalse($this->engine->wasProcessStarted());
        $this->assertSame(0, $this->engine->engineVersionReads());
    }

    public function testAClientThatIsKeptIsNoMistake(): void
    {
        $client = $this->test->cloud(self::KEY);
        $this->assertTrue($this->test->run()->passed());

        unset($client);
        $this->assertRefused($this->test);
    }

    /**
     * @param int $kept which of the two clients the script keeps
     */
    #[DataProvider('oneOfTwo')]
    public function testOneClientOfTwoIsEnough(int $kept): void
    {
        $clients = [$this->test->cloud(self::KEY), $this->test->cloud(self::KEY)];
        unset($clients[1 - $kept]);
        $this->assertTrue($this->test->run()->passed());

        unset($clients[$kept]);
        $this->assertRefused($this->test);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function oneOfTwo(): array
    {
        return ['the first' => [0], 'the second' => [1]];
    }

    public function testACopyOfAClientCountsToo(): void
    {
        $client = $this->test->cloud(self::KEY);
        $copy = clone $client;
        unset($client);
        $this->assertTrue($this->test->run()->passed());

        unset($copy);
        $this->assertRefused($this->test);
    }

    public function testAClientMadeWithoutItsConstructorCanBeCopiedAndDropped(): void
    {
        $client = (new \ReflectionClass(CloudClient::class))->newInstanceWithoutConstructor();
        $copy = clone $client;
        // Each destructor would throw here.
        unset($client, $copy);

        $this->assertTrue($this->test->run()->passed());
    }

    public function testADispatchThatFailedCounts(): void
    {
        $this->engine->setMockOutput(self::fixture('error-plan-limit.json'));
        $this->engine->setMockExitCode(2);

        try {
            $this->test->cloud(self::KEY)->dispatch();
            $this->fail('dispatch() started a run');
        } catch (CloudException) {
        }
        $this->engine->setMockOutput(TestableProcessManager::PASSED_DOCUMENT . "\n");
        $this->engine->setMockExitCode(0);

        $this->assertTrue($this->test->run()->passed());
    }

    public function testASecondCloudCallAfterARunWasStartedIsNoMistake(): void
    {
        $this->engine->setMockOutput(self::fixture('receipt.json'));
        $this->test->cloud(self::KEY)->dispatch();
        $this->engine->setMockOutput(TestableProcessManager::PASSED_DOCUMENT . "\n");
        $this->test->cloud(self::KEY);

        $this->assertTrue($this->test->run()->passed());
    }

    public function testACloudCallThatThrewLeavesNothingBehind(): void
    {
        $this->assertCloudThrows($this->test, 'not a key');
        $this->assertTrue($this->test->run()->passed());

        // Refused at the very end of cloud(). run() gives its own reason for the same name.
        $unreadable = $this->on($this->engine, VoltTest::create("Checkout \xff"));
        $unreadable->scenario('Browse')->step('Home')->get('https://example.com/');
        $this->assertCloudThrows($unreadable, self::KEY);
        $this->expectExceptionMessage('The test definition cannot be encoded as JSON');
        $unreadable->run();
    }

    public function testACopyOfTheTestCanRun(): void
    {
        $this->test->cloud(self::KEY);
        $copy = clone $this->test;

        $this->assertTrue($copy->run()->passed());
        $this->assertRefused($this->test);
    }

    // --- what the test holds ---

    public function testTheTestCanStillBeSerialized(): void
    {
        $test = self::plainTest();
        $client = $test->cloud(self::KEY);
        $kept = serialize($test);
        unset($client);

        foreach ([$kept, serialize($test)] as $serialized) {
            $this->assertStringNotContainsString('SENTINEL', $serialized);
            $copy = unserialize($serialized);
            $this->assertInstanceOf(VoltTest::class, $copy);
            $this->assertSame($test->toJson(), $copy->toJson());
        }
    }

    public function testNothingKeepsTheTestAlive(): void
    {
        $collected = gc_enabled();
        gc_disable();

        try {
            $test = self::plainTest();
            $client = $test->cloud(self::KEY);
            $test->cloud(self::KEY);
            $reference = \WeakReference::create($test);
            unset($test);
            $this->assertNotNull($reference->get(), 'dispatch() needs the engine of the test');
            unset($client);
            $this->assertNull($reference->get());
        } finally {
            if ($collected) {
                gc_enable();
            }
        }
    }

    public function testNoDumpOrTraceShowsTheKey(): void
    {
        $test = self::plainTest();
        $client = $test->cloud(self::KEY, env: ['TOKEN' => 'SENTINELENV']);
        ob_start();
        var_dump($test);
        $this->assertStringNotContainsString('SENTINEL', ob_get_clean() . print_r($test, true) . var_export($test, true));

        unset($client);
        $e = $this->assertThrowsWithoutShowing('SENTINEL', static fn () => $test->run(env: ['TOKEN' => 'SENTINELENV']));
        $this->assertSame(self::MESSAGE, $e->getMessage());
    }

    // --- helpers ---

    /**
     * A test as a user's script has it, without a fake engine in it.
     */
    private static function plainTest(): VoltTest
    {
        $test = VoltTest::create('Checkout');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        return $test;
    }

    /**
     * @param array<array-key, mixed> $env
     */
    private function assertRefused(VoltTest $test, array $env = []): void
    {
        try {
            $test->run(env: $env);
            $this->fail('run() started a run');
        } catch (ConfigException $e) {
            $this->assertSame(self::MESSAGE, $e->getMessage());
        }
    }

    private function assertCloudThrows(VoltTest $test, string $key): void
    {
        try {
            $test->cloud($key);
            $this->fail('cloud() returned a client');
        } catch (ConfigException) {
        }
    }
}
