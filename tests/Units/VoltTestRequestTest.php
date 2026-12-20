<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Engine;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\ProcessManager;
use VoltTest\Result\Result;
use VoltTest\VoltTest;

/**
 * Step requests at the test level: paths need target(), and the run payload carries the
 * bodies exactly as toJson() writes them.
 */
class VoltTestRequestTest extends TestCase
{
    private const SAMPLE_OUTPUT = TestableProcessManager::PASSED_DOCUMENT . "\n";

    private const PATH_ERROR = "scenario 'Buy', step 'Login': the URL '/login' is a path, so set the base URL with target() first";

    private string|false $precision = false;

    protected function setUp(): void
    {
        $this->precision = ini_get('serialize_precision');
    }

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        if ($this->precision !== false) {
            ini_set('serialize_precision', $this->precision);
        }
    }

    // --- paths need target() ---

    public function testPathWithoutTargetFailsToArray(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(self::PATH_ERROR);

        $this->testWithPath()->toArray();
    }

    public function testPathWithoutTargetFailsToJson(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(self::PATH_ERROR);

        $this->testWithPath()->toJson();
    }

    public function testPathWithoutTargetFailsRunBeforeAnyProcess(): void
    {
        $test = $this->testWithPath();
        $processManager = $this->createMock(ProcessManager::class);
        $processManager->expects($this->never())->method('execute');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(self::PATH_ERROR);

        $test->run();
    }

    public function testPathWithoutTargetFailsRunBeforeTheEngineIsLookedAt(): void
    {
        $test = $this->testWithPath()->engine(Engine::at('/no/such/engine'));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(self::PATH_ERROR);

        $test->run();
    }

    public function testErrorNamesTheScenarioAndStepWithThePath(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $test->scenario('Search')->step('Find')->get('https://example.com/')->thinkTime('1s');
        $test->scenario('Search 2')->steps(function ($s): void {
            $s->step('Ok')->get('${BASE}/ok');
            $s->step('Results')->get('/search?q=a b');
        });

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Search 2', step 'Results': the URL '/search?q=a b' is a path");

        $test->toJson();
    }

    public function testPathWorksWithTarget(): void
    {
        $target = $this->testWithPath('https://shop.example.com')->toArray()['target'];

        $this->assertIsArray($target);
        $this->assertSame('https://shop.example.com', $target['base_url']);
    }

    public function testPathWorksWithATemplatedTarget(): void
    {
        $this->assertStringContainsString('"url": "/login"', $this->testWithPath('${BASE_URL}')->toJson());
    }

    public function testImportedScenariosAreNotChecked(): void
    {
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"/a"}}]}]}';

        $this->assertStringContainsString('"url": "/a"', VoltTest::fromJson($json)->toJson());
    }

    public function testImportedBaseUrlCountsAsATarget(): void
    {
        $test = VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":1,"target":{"base_url":"https://api.example.com"}}');
        $test->scenario('Buy')->step('Login')->post('/login')->json(['a' => 1]);

        $this->assertStringContainsString('"url": "/login"', $test->toJson());
    }

    // --- the run payload ---

    public function testRunPayloadKeepsNumbersWhateverSerializePrecisionIs(): void
    {
        ini_set('serialize_precision', '17');
        $test = $this->testWithPath('https://shop.example.com');
        $test->scenario('Form')->step('Cart')->post('/cart')->form([]);
        $processManager = $this->inject($test);

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $input = $processManager->getWrittenInput();
        $this->assertStringContainsString('"price": 19.9,', $input);
        $this->assertStringContainsString('"whole": 10.0,', $input);
        $this->assertStringContainsString('"empty": {}', $input);
        $this->assertStringContainsString('"fields": {}', $input);
        $this->assertStringContainsString('"url": "/login"', $input);
        $this->assertSame('17', ini_get('serialize_precision'));
    }

    public function testRunPayloadIsTheToJsonDefinitionWithTheRunDefaults(): void
    {
        $test = $this->testWithPath('https://shop.example.com');
        $processManager = $this->inject($test);

        $test->run();

        $withDefaults = str_replace(
            '"url": "https://shop.example.com",',
            "\"url\": \"https://shop.example.com\",\n        \"idle_timeout\": \"30s\",",
            $test->toJson()
        );
        $this->assertSame($withDefaults, $processManager->getWrittenInput());
    }

    public function testDefinitionThatCantBeEncodedStartsNoProcess(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('A')->get('https://example.com/')->header('X-Bad', "\xB1");
        $processManager = $this->inject($test);

        try {
            $test->run();
            $this->fail('A definition with invalid UTF-8 was run');
        } catch (ConfigException $e) {
            $this->assertStringStartsWith('The test definition cannot be encoded as JSON: Malformed UTF-8', $e->getMessage());
        }
        $this->assertFalse($processManager->wasProcessStarted());
        $this->assertSame(0, $processManager->engineVersionReads());
    }

    public function testCloudPayloadUsesTheSameEncoder(): void
    {
        ini_set('serialize_precision', '17');
        $test = $this->testWithPath('https://shop.example.com')->cloud('vt_test');
        $processManager = $this->inject($test, '{"run_id":"r","test_id":"t","status":"completed"}');

        $test->run();

        $this->assertStringContainsString('"price": 19.9,', $processManager->getWrittenInput());
        $this->assertStringContainsString('"whole": 10.0,', $processManager->getWrittenInput());
    }

    private function testWithPath(?string $target = null): VoltTest
    {
        $test = VoltTest::create('T');
        if ($target !== null) {
            $test->target($target);
        }
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $test->scenario('Buy')->step('Login')->post('/login')->json(['price' => 19.9, 'whole' => 10.0, 'empty' => (object) []]);

        return $test;
    }

    private function inject(VoltTest $test, string $output = self::SAMPLE_OUTPUT): TestableProcessManager
    {
        $processManager = new TestableProcessManager('/never/used');
        $processManager->setMockOutput($output);
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        return $processManager;
    }
}
