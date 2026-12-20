<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\EngineLookupEnvironment;
use Tests\Support\TestableProcessManager;
use VoltTest\Configuration;
use VoltTest\Data\Csv;
use VoltTest\Duration;
use VoltTest\Engine;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Platform;
use VoltTest\ProcessManager;
use VoltTest\VoltTest;

class VoltTestBuilderTest extends TestCase
{
    use EngineLookupEnvironment;

    // Platform::ensureInstalled() fails at mkdir, before any download.
    private const PLATFORM_FAILURE = '/mkdir\\(\\)|Failed to create directory/';

    private const SAMPLE_OUTPUT = TestableProcessManager::PASSED_DOCUMENT . "\n";

    private string|false $vendorDirEnv = false;

    /** @var list<string> */
    private array $tempPaths = [];

    protected function setUp(): void
    {
        $this->vendorDirEnv = getenv('COMPOSER_VENDOR_DIR');
        // Otherwise a run without engine() could find the real engine on PATH and reach the network.
        $this->isolateEngineLookup();
    }

    protected function tearDown(): void
    {
        putenv($this->vendorDirEnv === false ? 'COMPOSER_VENDOR_DIR' : 'COMPOSER_VENDOR_DIR=' . $this->vendorDirEnv);
        $this->restoreEngineLookup();
        foreach (array_reverse($this->tempPaths) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- construction ---

    public function testConstructorIsPrivate(): void
    {
        $this->assertTrue((new \ReflectionMethod(VoltTest::class, '__construct'))->isPrivate());
    }

    public function testCreateReturnsATest(): void
    {
        $this->assertInstanceOf(VoltTest::class, VoltTest::create('Checkout'));
    }

    #[DataProvider('blankNames')]
    public function testCreateRefusesBlankName(string $name): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('name');

        VoltTest::create($name);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blankNames(): array
    {
        return ['empty' => [''], 'spaces' => ['   ']];
    }

    public function testRemovedMethodsAreGone(): void
    {
        foreach (['setTarget', 'setIdleTimeout', 'setHttpTimeout', 'setHttpDebug', 'regions', 'prepareConfig'] as $method) {
            $this->assertFalse(method_exists(VoltTest::class, $method), "VoltTest::{$method}() still exists");
        }
        foreach (['setTarget', 'setRegions', 'hasRegions'] as $method) {
            $this->assertFalse(method_exists(Configuration::class, $method), "Configuration::{$method}() still exists");
        }
    }

    // --- toArray() / toJson() shape ---

    public function testToArrayWithNothingSet(): void
    {
        $test = VoltTest::create('Smoke');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->assertSame([
            'schema_version' => '2.0',
            'name' => 'Smoke',
            'virtual_users' => 1,
            'scenarios' => [$this->browseScenario('https://example.com/')],
        ], $test->toArray());
    }

    public function testToArrayWithEverySet(): void
    {
        $test = VoltTest::create('Checkout', 'Peak traffic')
            ->load(Load::constant(virtualUsers: 50, duration: '5m', rampUp: '30s'))
            ->target('https://shop.example.com')
            ->http(timeout: Duration::seconds(10), idleTimeout: '45s', debug: true)
            ->expectedStatuses([200, 201, 302])
            ->thresholds(['p95 < 500ms', 'error_rate < 1%']);
        $test->scenario('Browse', weight: 70)->step('Home')->get('https://shop.example.com/');
        $test->scenario('Buy', 30, 'Adds to cart')->step('Home')->get('https://shop.example.com/');

        $this->assertSame([
            'schema_version' => '2.0',
            'name' => 'Checkout',
            'description' => 'Peak traffic',
            'virtual_users' => 50,
            'duration' => '5m',
            'ramp_up' => '30s',
            'http_timeout' => '10s',
            'http_debug' => true,
            'target' => [
                'url' => 'https://shop.example.com',
                'idle_timeout' => '45s',
                'base_url' => 'https://shop.example.com',
            ],
            'expected_statuses' => [200, 201, 302],
            'thresholds' => ['p95 < 500ms', 'error_rate < 1%'],
            'scenarios' => [
                [
                    'name' => 'Browse',
                    'description' => '',
                    'weight' => 70,
                    'steps' => [$this->homeStep('https://shop.example.com/')],
                ],
                [
                    'name' => 'Buy',
                    'description' => 'Adds to cart',
                    'weight' => 30,
                    'steps' => [$this->homeStep('https://shop.example.com/')],
                ],
            ],
        ], $test->toArray());
    }

    public function testSchemaVersionIsTheFirstKey(): void
    {
        $test = VoltTest::create('Smoke')->target('https://example.com')->thresholds(['p95 < 1s']);
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->assertSame('schema_version', array_key_first($test->toArray()));
        $this->assertStringStartsWith("{\n    \"schema_version\": \"2.0\",", $test->toJson());
    }

    public function testTargetAbsoluteSetsUrlAndBaseUrl(): void
    {
        $test = VoltTest::create('T')->target('http://127.0.0.1:8099');

        $this->assertSame(
            ['url' => 'http://127.0.0.1:8099', 'base_url' => 'http://127.0.0.1:8099'],
            $test->toArray()['target']
        );
    }

    public function testTargetVariableSetsOnlyBaseUrl(): void
    {
        $test = VoltTest::create('T')->target('${BASE}');

        $this->assertSame(['base_url' => '${BASE}'], $test->toArray()['target']);
    }

    public function testLaterTargetReplacesEarlier(): void
    {
        $test = VoltTest::create('T')->target('https://a.example.com')->target('${BASE}');

        $this->assertSame(['base_url' => '${BASE}'], $test->toArray()['target']);
    }

    public function testHttpIdleTimeoutAloneEmitsOnlyIdleTimeout(): void
    {
        $test = VoltTest::create('T')->http(idleTimeout: '1m');

        $this->assertSame(['idle_timeout' => '1m'], $test->toArray()['target']);
        $this->assertArrayNotHasKey('http_timeout', $test->toArray());
        $this->assertArrayNotHasKey('http_debug', $test->toArray());
    }

    public function testHttpNullArgumentsKeepEarlierValues(): void
    {
        $test = VoltTest::create('T')
            ->http(timeout: '10s', idleTimeout: '20s', debug: true)
            ->http(timeout: '15s');

        $array = $test->toArray();
        $this->assertSame('15s', $array['http_timeout']);
        $this->assertSame(['idle_timeout' => '20s'], $array['target']);
        $this->assertTrue($array['http_debug']);
    }

    public function testHttpDebugFalseIsNotEmitted(): void
    {
        $test = VoltTest::create('T')->http(debug: true)->http(debug: false);

        $this->assertArrayNotHasKey('http_debug', $test->toArray());
    }

    public function testHttpEmitsNoHttpObject(): void
    {
        $test = VoltTest::create('T')->http(timeout: '10s');

        $this->assertArrayNotHasKey('http', $test->toArray());
    }

    public function testEmptyListsClearExpectedStatusesAndThresholds(): void
    {
        $test = VoltTest::create('T')
            ->expectedStatuses([200])->expectedStatuses([])
            ->thresholds(['p95 < 1s'])->thresholds([]);

        $this->assertArrayNotHasKey('expected_statuses', $test->toArray());
        $this->assertArrayNotHasKey('thresholds', $test->toArray());
    }

    public function testLaterListsReplaceEarlier(): void
    {
        $test = VoltTest::create('T')
            ->expectedStatuses([200])->expectedStatuses([201, 204])
            ->thresholds(['p95 < 1s'])->thresholds(['p99 < 2s']);

        $array = $test->toArray();
        $this->assertSame([201, 204], $array['expected_statuses']);
        $this->assertSame(['p99 < 2s'], $array['thresholds']);
    }

    public function testToJsonIsPrettyAndUnescaped(): void
    {
        $test = VoltTest::create('Prüfung')->target('https://example.com/api');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $json = $test->toJson();

        $this->assertStringContainsString('"name": "Prüfung"', $json);
        $this->assertStringContainsString('"url": "https://example.com/api"', $json);
        $this->assertSame($test->toArray(), json_decode($json, true));
    }

    public function testInvalidUtf8InToJsonThrowsConfigException(): void
    {
        $test = VoltTest::create("bad \xB1 name");

        $this->expectException(ConfigException::class);

        $test->toJson();
    }

    // --- refusals ---

    #[DataProvider('badTargets')]
    public function testTargetRefusesBadValue(string $value): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('target.base_url');

        VoltTest::create('T')->target($value);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badTargets(): array
    {
        return [
            'ftp' => ['ftp://x'],
            'query' => ['https://x/?a'],
            'fragment' => ['https://x/#f'],
            'empty' => [''],
            'no scheme' => ['example.com'],
            'no host' => ['https://'],
            'variable with query' => ['${BASE}?a'],
        ];
    }

    public function testTargetRefusalNamesTheValue(): void
    {
        $this->expectExceptionMessage("'ftp://x'");

        VoltTest::create('T')->target('ftp://x');
    }

    #[DataProvider('badHttpDurations')]
    public function testHttpRefusesBadTimeout(string $value): void
    {
        try {
            VoltTest::create('T')->http(timeout: $value);
            $this->fail('http() accepted timeout ' . $value);
        } catch (ConfigException $e) {
            $this->assertStringContainsString('http() timeout', $e->getMessage());
            $this->assertInstanceOf(VoltTestException::class, $e->getPrevious());
            $this->assertSame(VoltTestException::class, get_class($e->getPrevious()));
        }
    }

    #[DataProvider('badHttpDurations')]
    public function testHttpRefusesBadIdleTimeout(string $value): void
    {
        try {
            VoltTest::create('T')->http(idleTimeout: $value);
            $this->fail('http() accepted idleTimeout ' . $value);
        } catch (ConfigException $e) {
            $this->assertStringContainsString('http() idleTimeout', $e->getMessage());
            $this->assertSame(VoltTestException::class, get_class($e->getPrevious() ?? $e));
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badHttpDurations(): array
    {
        return ['zero' => ['0s'], 'not a duration' => ['abc']];
    }

    /**
     * @param array<array-key, mixed> $statuses
     */
    #[DataProvider('badStatuses')]
    public function testExpectedStatusesRefusesBadValue(array $statuses, string $key): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($key);

        VoltTest::create('T')->expectedStatuses($statuses);
    }

    /**
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function badStatuses(): array
    {
        return [
            'below 100' => [[200, 99], 'expected_statuses[1]'],
            'above 599' => [[600], 'expected_statuses[0]'],
            'string' => [['200'], 'expected_statuses[0]'],
            'not a list' => [['ok' => 200], 'expected_statuses must be a list'],
        ];
    }

    /**
     * @param array<array-key, mixed> $thresholds
     */
    #[DataProvider('badThresholds')]
    public function testThresholdsRefusesBadValue(array $thresholds, string $key): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($key);

        VoltTest::create('T')->thresholds($thresholds);
    }

    /**
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function badThresholds(): array
    {
        return [
            'empty' => [[''], 'thresholds[0]'],
            'blank' => [['p95 < 1s', ' '], 'thresholds[1]'],
            'int' => [[5], 'thresholds[0]'],
            'not a list' => [[1 => 'p95 < 1s'], 'thresholds must be a list'],
        ];
    }

    #[DataProvider('badWeights')]
    public function testScenarioRefusesWeightBelowOne(int $weight): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('weight');

        VoltTest::create('T')->scenario('Browse', weight: $weight);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function badWeights(): array
    {
        return ['zero' => [0], 'negative' => [-1]];
    }

    // --- scenario names ---

    #[DataProvider('blankNames')]
    public function testScenarioRefusesBlankName(string $name): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('name must not be blank: pass the scenario name to scenario()');

        VoltTest::create('T')->scenario($name);
    }

    #[DataProvider('blankNames')]
    public function testSetNameRefusesBlankName(string $name): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('name must not be blank: pass the test name to setName()');

        VoltTest::create('T')->setName($name);
    }

    public function testScenarioRefusesDuplicateName(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario name 'Browse' is already used; scenario names must be unique");

        $test->scenario('Browse', weight: 5);
    }

    public function testScenarioRefusesNameOfAnImportedScenario(): void
    {
        $test = VoltTest::fromJson((string) json_encode([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'scenarios' => [['name' => 'Imported', 'steps' => [['name' => 'Home', 'request' => ['method' => 'GET', 'url' => 'https://example.com/']]]]],
        ]));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario name 'Imported' is already used");

        $test->scenario('Imported');
    }

    public function testScenarioNamesDifferingInCaseOrSpaceAreAllowed(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $test->scenario('browse')->step('Home')->get('https://example.com/');
        $test->scenario('Browse ')->step('Home')->get('https://example.com/');

        $this->assertSame(['Browse', 'browse', 'Browse '], array_column($this->scenarios($test->toArray()), 'name'));
    }

    public function testRefusedScenarioIsNotAdded(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        try {
            $test->scenario('Browse');
        } catch (ConfigException) {
        }

        $this->assertCount(1, $this->scenarios($test->toArray()));
    }

    // --- weights ---

    public function testWeightsAreEmittedPerScenario(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse', weight: 70)->step('Home')->get('https://example.com/');
        $test->scenario('Buy', weight: 30)->step('Home')->get('https://example.com/');

        $array = $test->toArray();
        $this->assertArrayNotHasKey('weights', $array);
        $this->assertSame([70, 30], array_column($this->scenarios($array), 'weight'));
    }

    public function testNoWeightsMeansNoWeightKeys(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $test->scenario('Buy')->step('Home')->get('https://example.com/');

        $array = $test->toArray();
        $this->assertArrayNotHasKey('weights', $array);
        $this->assertSame([], array_column($this->scenarios($array), 'weight'));
    }

    public function testWeightMixThrowsFromToArray(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("'Buy', 'Admin'");

        $this->mixedWeightTest()->toArray();
    }

    public function testWeightMixThrowsFromToJson(): void
    {
        $this->expectException(ConfigException::class);

        $this->mixedWeightTest()->toJson();
    }

    public function testWeightMixThrowsFromLocalRunBeforeAnyProcess(): void
    {
        $this->breakPlatform();
        $test = $this->mixedWeightTest();
        $this->injectNeverCalledProcessManager($test);

        $this->expectException(ConfigException::class);

        $test->run();
    }

    public function testWeightMixThrowsFromCloudRunBeforeAnyProcess(): void
    {
        $this->breakPlatform();
        $test = $this->mixedWeightTest()->cloud('vt_x');
        $this->injectNeverCalledProcessManager($test);

        $this->expectException(ConfigException::class);

        $test->run();
    }

    public function testWeightMixThrowsBeforeTheEngineIsLookedUp(): void
    {
        $this->breakPlatform();
        $test = $this->mixedWeightTest();

        $this->expectException(ConfigException::class);

        $test->run();
    }

    // --- CSV data in the run payload ---

    public function testLocalRunPayloadResolvesTheCsvPath(): void
    {
        $this->breakPlatform();
        $file = $this->csvFile();
        $test = VoltTest::create('T');
        $test->scenario('Browse')->data(Csv::file(dirname($file) . '/./' . basename($file)))
            ->step('Home')->get('https://example.com/');
        $processManager = $this->injectTestableProcessManager($test, self::SAMPLE_OUTPUT);

        $test->run();

        $this->assertSame(
            ['data_source' => realpath($file), 'data_format' => 'csv', 'has_header' => true, 'mode' => 'sequential'],
            $this->firstScenario($processManager->getWrittenInput())['data_config']
        );
    }

    public function testCloudRunPayloadResolvesARelativeCsvPath(): void
    {
        $this->breakPlatform();
        $file = $this->csvFile();
        $cwd = getcwd();
        $this->assertIsString($cwd);
        chdir(dirname($file));

        try {
            $test = VoltTest::create('T')->cloud('vt_x');
            $test->scenario('Browse')->data(Csv::file(basename($file)))
                ->step('Home')->get('https://example.com/');
            $processManager = $this->injectTestableProcessManager($test, '{"run_id":"r","test_id":"t","status":"completed"}');

            $this->assertStringContainsString('"data_source": "' . basename($file) . '"', $test->toJson());
            $test->run();
        } finally {
            chdir($cwd);
        }

        $dataConfig = $this->firstScenario($processManager->getWrittenInput())['data_config'];
        $this->assertIsArray($dataConfig);
        $this->assertSame(realpath($file), $dataConfig['data_source']);
    }

    public function testMissingCsvThrowsFromLocalRunBeforeAnyProcess(): void
    {
        $this->breakPlatform();
        $test = VoltTest::create('T');
        $test->scenario('Browse')->data(Csv::file('no/such/users.csv'))->step('Home')->get('https://example.com/');
        $this->injectNeverCalledProcessManager($test);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Browse': data_config.data_source file not found: 'no/such/users.csv'");

        $test->run();
    }

    public function testMissingCsvThrowsFromCloudRunBeforeAnyProcess(): void
    {
        $this->breakPlatform();
        $test = VoltTest::create('T')->cloud('vt_x');
        $test->scenario('Browse')->data(Csv::file('no/such/users.csv'))->step('Home')->get('https://example.com/');
        $this->injectNeverCalledProcessManager($test);

        $this->expectException(ConfigException::class);

        $test->run();
    }

    public function testMissingCsvDoesNotStopToJson(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->data(Csv::file('no/such/users.csv'))->step('Home')->get('https://example.com/');

        $this->assertStringContainsString('"data_source": "no/such/users.csv"', $test->toJson());
    }

    // --- cloud keys and run payload ---

    public function testDefinitionCarriesNoCloudKeys(): void
    {
        $test = VoltTest::create('T')->cloud('vt_secret_key')->setCloudTimeout(120);
        $test->scenario('Browse', weight: 1)->step('Home')->get('https://example.com/');

        $array = $test->toArray();
        foreach (['weights', 'cloud', 'api_key', 'cloud_timeout', 'existing_test_id', 'skip_lookup', 'region_config'] as $key) {
            $this->assertArrayNotHasKey($key, $array);
        }
        $json = $test->toJson();
        $this->assertStringNotContainsString('vt_secret_key', $json);
        $this->assertStringNotContainsString('"cloud', $json);
    }

    public function testCloudRunPayloadKeepsCloudKeys(): void
    {
        $this->breakPlatform();
        $test = VoltTest::create('T')->cloud('vt_secret_key')->setCloudTimeout(120);
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $processManager = $this->injectTestableProcessManager($test, '{"run_id":"r","test_id":"t","status":"completed"}');

        $test->run();

        $this->assertSame([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'target' => ['url' => 'https://example.com', 'idle_timeout' => '30s'],
            'scenarios' => [$this->browseScenario('https://example.com/')],
            'cloud' => true,
            'api_key' => 'vt_secret_key',
            'cloud_timeout' => 120,
        ], json_decode($processManager->getWrittenInput(), true));
    }

    public function testLocalRunPayloadAddsTargetDefaults(): void
    {
        $this->breakPlatform();
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $processManager = $this->injectTestableProcessManager($test, self::SAMPLE_OUTPUT);

        $test->run();

        $this->assertSame([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'target' => ['url' => 'https://example.com', 'idle_timeout' => '30s'],
            'scenarios' => [$this->browseScenario('https://example.com/')],
        ], json_decode($processManager->getWrittenInput(), true));
    }

    public function testLocalRunPayloadAddsUrlNextToVariableBaseUrl(): void
    {
        $this->breakPlatform();
        $test = VoltTest::create('T')->target('${BASE}');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $processManager = $this->injectTestableProcessManager($test, self::SAMPLE_OUTPUT);

        $test->run();

        $payload = json_decode($processManager->getWrittenInput(), true);
        $this->assertIsArray($payload);
        $this->assertSame(
            ['url' => 'https://example.com', 'idle_timeout' => '30s', 'base_url' => '${BASE}'],
            $payload['target']
        );
    }

    public function testLocalRunPayloadKeepsUserTarget(): void
    {
        $this->breakPlatform();
        $test = VoltTest::create('T')->target('http://127.0.0.1:8099')->http(idleTimeout: '5s');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $processManager = $this->injectTestableProcessManager($test, self::SAMPLE_OUTPUT);

        $test->run();

        $payload = json_decode($processManager->getWrittenInput(), true);
        $this->assertIsArray($payload);
        $this->assertSame(
            ['url' => 'http://127.0.0.1:8099', 'idle_timeout' => '5s', 'base_url' => 'http://127.0.0.1:8099'],
            $payload['target']
        );
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertArrayNotHasKey('weights', $payload);
        $this->assertArrayNotHasKey('cloud', $payload);
    }

    // --- engine and Platform ---

    public function testEngineAtRefusesBlankPath(): void
    {
        foreach (['', '  '] as $path) {
            try {
                Engine::at($path);
                $this->fail('Engine::at() accepted ' . var_export($path, true));
            } catch (ConfigException $e) {
                $this->assertStringContainsString('Engine::at()', $e->getMessage());
            }
        }
    }

    public function testEngineConstructorIsPrivate(): void
    {
        $this->assertTrue((new \ReflectionMethod(Engine::class, '__construct'))->isPrivate());
    }

    public function testPlatformInstallFailsUnderBrokenVendorDir(): void
    {
        $this->breakPlatform();

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches(self::PLATFORM_FAILURE);

        Platform::ensureInstalled();
    }

    public function testBuildingNeverTouchesPlatform(): void
    {
        $this->breakPlatform();

        $test = VoltTest::create('T')->engine(Engine::locate())->target('https://example.com');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertStringContainsString('"schema_version": "2.0"', $test->toJson());

        $imported = VoltTest::fromJson($test->toJson());
        $this->assertNull((new \ReflectionProperty(VoltTest::class, 'engine'))->getValue($imported));
        $this->assertSame($test->toJson(), $imported->toJson());
    }

    public function testRunWithoutEngineStillUsesPlatform(): void
    {
        $this->breakPlatform();
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches(self::PLATFORM_FAILURE);

        $test->run();
    }

    public function testRunWithLocatedEngineUsesPlatform(): void
    {
        $this->breakPlatform();
        $test = VoltTest::create('T')->engine(Engine::locate());
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->expectException(\Exception::class);
        $this->expectExceptionMessageMatches(self::PLATFORM_FAILURE);

        $test->run();
    }

    public function testRunStartsTheEngineAtPath(): void
    {
        $this->breakPlatform();
        $engine = $this->fakeEngine();

        $test = VoltTest::create('T')->engine(Engine::at('/never/used'))->engine(Engine::at($engine['path']));
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->assertRunStartsFakeEngine($test, $engine);
    }

    public function testRunStartsAnEnginePathWithSpacesAndShellCharacters(): void
    {
        $this->breakPlatform();
        $engine = $this->fakeEngine(" Application Support;\$(x)");

        $test = VoltTest::create('T')->engine(Engine::at($engine['path']));
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->assertRunStartsFakeEngine($test, $engine);
    }

    public function testEngineReplacesAnEarlierProcessManager(): void
    {
        $this->breakPlatform();
        $engine = $this->fakeEngine();
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $this->injectNeverCalledProcessManager($test);

        $this->assertRunStartsFakeEngine($test->engine(Engine::at($engine['path'])), $engine);
    }

    public function testEngineIsNotInTheDefinition(): void
    {
        $test = VoltTest::create('T')->engine(Engine::at('/opt/volt-test'));
        $test->scenario('Browse')->step('Home')->get('https://example.com/');

        $this->assertStringNotContainsString('volt-test', $test->toJson());
        $this->assertStringNotContainsString('engine', $test->toJson());
    }

    // --- helpers ---

    private function mixedWeightTest(): VoltTest
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse', weight: 70)->step('Home')->get('https://example.com/');
        $test->scenario('Buy')->step('Home')->get('https://example.com/');
        $test->scenario('Admin')->step('Home')->get('https://example.com/');

        return $test;
    }

    /**
     * @return array<string, mixed>
     */
    private function browseScenario(string $url): array
    {
        return [
            'name' => 'Browse',
            'description' => '',
            'steps' => [$this->homeStep($url)],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function homeStep(string $url): array
    {
        return [
            'name' => 'Home',
            'request' => ['method' => 'GET', 'url' => $url],
        ];
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @return array<mixed>
     */
    private function scenarios(array $definition): array
    {
        $this->assertIsArray($definition['scenarios']);

        return $definition['scenarios'];
    }

    private function csvFile(): string
    {
        $file = $this->tempDir('-csv') . '/users.csv';
        file_put_contents($file, "email\na@example.com\n");
        $this->tempPaths[] = $file;

        return $file;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function firstScenario(string $payload): array
    {
        $decoded = json_decode($payload, true);
        $this->assertIsArray($decoded);
        $this->assertIsArray($decoded['scenarios']);
        $this->assertIsArray($decoded['scenarios'][0]);

        return $decoded['scenarios'][0];
    }

    private function injectNeverCalledProcessManager(VoltTest $test): void
    {
        $processManager = $this->createMock(ProcessManager::class);
        $processManager->expects($this->never())->method('execute');
        $processManager->expects($this->never())->method('executeCloud');

        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);
    }

    private function injectTestableProcessManager(VoltTest $test, string $output): TestableProcessManager
    {
        $processManager = new TestableProcessManager('/never/used');
        $processManager->setMockOutput($output);
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        return $processManager;
    }

    /**
     * Points Composer's vendor dir below a regular file, so Platform::ensureInstalled() fails at
     * mkdir, before any download.
     */
    private function breakPlatform(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'vt-no-vendor-');
        $this->assertIsString($file);
        $this->tempPaths[] = $file;
        putenv('COMPOSER_VENDOR_DIR=' . $file . '/vendor');
        ErrorHandler::register();
    }

    /**
     * An executable that answers --version --json like a 2.0 engine, and otherwise saves its
     * stdin and prints a minimal summary. On Windows, where is_executable() accepts only real
     * executables, it is a copy of PHP instead, which answers --version with its own version.
     *
     * @return array{path: string, stdin: string}
     */
    private function fakeEngine(string $dirSuffix = ''): array
    {
        $dir = $this->tempDir($dirSuffix);
        $stdinFile = $dir . '/stdin.json';
        if (PHP_OS_FAMILY === 'Windows') {
            $script = $dir . '/fake-engine.exe';
            $this->assertTrue(copy(PHP_BINARY, $script), 'Could not copy ' . PHP_BINARY . ' to ' . $script);
            // The copy loads PHP's DLLs from PATH, since it is not in PHP's directory.
            putenv('PATH=' . $this->emptyPathDir() . ';' . dirname(PHP_BINARY));
        } else {
            $script = $dir . '/fake-engine';
            file_put_contents(
                $script,
                "#!/bin/sh\n"
                . "if [ \"\$1\" = '--version' ]; then echo '{\"supported_schema_versions\":[\"1\",\"2.0\"]}'; exit 0; fi\n"
                // Builtins only: setUp() points PATH at an empty dir.
                . 'while IFS= read -r line || [ -n "$line" ]; do printf \'%s\n\' "$line"; done > ' . escapeshellarg($stdinFile)
                . "\nprintf '%s\\n' '{\"passed\":true,\"status\":\"completed\"}'\n"
            );
        }
        chmod($script, 0755);
        $this->tempPaths[] = $script;
        $this->tempPaths[] = $stdinFile;

        return ['path' => $script, 'stdin' => $stdinFile];
    }

    /**
     * Runs $test and checks it ran the fake engine: the engine got the definition, or on Windows,
     * the version check ran the copy of PHP at that path and refused its answer.
     *
     * @param array{path: string, stdin: string} $engine
     */
    private function assertRunStartsFakeEngine(VoltTest $test, array $engine): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            try {
                $test->run();
            } catch (ConfigException $e) {
                $this->assertStringStartsWith(
                    'The engine at ' . $engine['path'] . ' answered --version --json with "PHP ',
                    $e->getMessage()
                );

                return;
            }
            $this->fail('run() passed the version check with a copy of PHP as the engine');
        }

        $result = $test->run();

        $this->assertFileExists($engine['stdin']);
        $payload = json_decode((string) file_get_contents($engine['stdin']), true);
        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertNotNull($result);
    }

    private function tempDir(string $suffix = ''): string
    {
        $dir = sys_get_temp_dir() . '/vt-engine-' . bin2hex(random_bytes(4)) . $suffix;
        mkdir($dir);
        $this->tempPaths[] = $dir;

        return $dir;
    }
}
