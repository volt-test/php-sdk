<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\BodyJsonScanner;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\JsonNumber;
use VoltTest\Load\Load;
use VoltTest\OnFail;
use VoltTest\Pick;
use VoltTest\RawJson;
use VoltTest\Step;
use VoltTest\Threshold;
use VoltTest\VoltTest;

class VoltTestFromJsonTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/files/contract';

    // Contract testdata/v2/valid fixtures that fromJson() reads and writes back unchanged; see
    // files/contract/SOURCE.md.
    private const ROUND_TRIP = [
        'body_form', 'body_form_empty', 'body_json', 'cloud_body_base64', 'cloud_env_literal', 'cloud_multipart_content',
        'cloud_multipart_fields', 'cloud_multipart_path', 'cloud_nonpublic_hosts', 'cloud_nonpublic_lookalikes',
        'cookies_vars', 'dynamic_steps', 'env_defaults', 'http_tier2', 'http_tls',
        'load_lifecycle', 'load_ramping_rate', 'load_rate', 'minimal', 'multipart', 'once_per_vu', 'run_once', 'scenario_load',
        'scenario_load_only', 'setup_teardown', 'staged', 'stages_empty_constant', 'templated_base', 'think_time_range', 'thresholds',
    ];

    // Fixtures read and written back with the same scenarios once each string is decoded: toJson()
    // writes "\u00e9" as "é". Number literals must still match byte for byte.
    private const ROUND_TRIP_DECODED = ['checks'];

    // Fixtures written back without their zero values; each has its own test that pins the output.
    private const READ_WITHOUT_ZERO_VALUES = ['http_tls_zero'];

    // The rest, with the key the refusal must name.
    private const REFUSED = [
        'full' => "'region_config'",
    ];

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testFromJsonRefusesDuplicateScenarioNames(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): scenarios[1].name 'Browse' is already used; scenario names must be unique");

        VoltTest::fromJson((string) json_encode([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'scenarios' => [
                ['name' => 'Browse', 'steps' => []],
                ['name' => 'Browse', 'steps' => []],
            ],
        ]));
    }

    // --- contract fixtures ---

    public function testEveryFixtureIsPinned(): void
    {
        $files = array_map(static fn (string $f): string => basename($f, '.json'), glob(self::FIXTURES . '/*.json') ?: []);
        sort($files);
        $pinned = [...self::ROUND_TRIP, ...self::ROUND_TRIP_DECODED, ...self::READ_WITHOUT_ZERO_VALUES, ...array_keys(self::REFUSED)];
        sort($pinned);

        $this->assertCount(33, $files);
        $this->assertSame($pinned, $files);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function fixtures(): array
    {
        $cases = [];
        foreach (glob(self::FIXTURES . '/*.json') ?: [] as $file) {
            $name = basename($file, '.json');
            $cases[$name] = [$name];
        }

        return $cases;
    }

    #[DataProvider('fixtures')]
    public function testFixture(string $fixture): void
    {
        $json = $this->fixture($fixture);

        if (array_key_exists($fixture, self::REFUSED)) {
            try {
                VoltTest::fromJson($json);
                $this->fail("{$fixture}.json was read; it is pinned as refused");
            } catch (ConfigException $e) {
                $this->assertStringContainsString(self::REFUSED[$fixture], $e->getMessage());
            }

            return;
        }
        if (in_array($fixture, self::READ_WITHOUT_ZERO_VALUES, true)) {
            $this->assertSame('2.0', VoltTest::fromJson($json)->toArray()['schema_version']);

            return;
        }

        $this->assertContains($fixture, [...self::ROUND_TRIP, ...self::ROUND_TRIP_DECODED], "{$fixture}.json is not pinned");
        $out = VoltTest::fromJson($json)->toJson();

        $this->assertStringStartsWith('[{', self::scenariosText($json), 'scenarios not found in the input');
        if (in_array($fixture, self::ROUND_TRIP_DECODED, true)) {
            $this->assertNotSame(self::scenariosText($json), self::scenariosText($out), 'pin it in ROUND_TRIP instead');
            $this->assertSame(self::decodedStrings(self::scenariosText($json)), self::decodedStrings(self::scenariosText($out)), 'scenarios changed');
        } else {
            $this->assertSame(self::scenariosText($json), self::scenariosText($out), 'scenarios bytes changed');
        }
        $this->assertSame(self::normalisedTopLevel($json), self::normalisedTopLevel($out), 'top level changed');
    }

    public function testEmptyStagesWithConstantLoadAreNotEmitted(): void
    {
        $out = VoltTest::fromJson($this->fixture('stages_empty_constant'))->toArray();

        $this->assertArrayNotHasKey('stages', $out);
        $this->assertSame(1, $out['virtual_users']);
    }

    public function testImportedWeightMixIsKeptAndScenarioAppendsAfter(): void
    {
        $test = VoltTest::fromJson($this->fixture('setup_teardown'));
        $test->scenario('X', weight: 5)->step('Home')->get('https://example.com/');

        $definition = $test->toArray();
        $this->assertIsArray($definition['scenarios']);
        $this->assertCount(6, $definition['scenarios']);
        $this->assertInstanceOf(\stdClass::class, self::at($definition, 'scenarios', 0));
        $this->assertSame('Log in', self::at($definition, 'scenarios', 0, 'name'));
        $this->assertSame(0, self::at($definition, 'scenarios', 0, 'weight'));
        $this->assertSame('Browse again', self::at($definition, 'scenarios', 3, 'name'));
        $this->assertIsArray(self::at($definition, 'scenarios', 5));
        $this->assertSame('X', self::at($definition, 'scenarios', 5, 'name'));
        $this->assertSame(5, self::at($definition, 'scenarios', 5, 'weight'));
    }

    public function testWeightRuleStillAppliesToBuiltScenarios(): void
    {
        $test = VoltTest::fromJson($this->fixture('minimal'));
        $test->scenario('A', weight: 5)->step('Home')->get('https://example.com/');
        $test->scenario('B')->step('Home')->get('https://example.com/');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("'B'");

        $test->toJson();
    }

    // --- empty and numeric-key objects ---

    public function testEmptyAndNumericKeyObjectsSurvive(): void
    {
        $json = $this->definition(['scenarios' => [[
            'name' => 'S',
            'steps' => [
                ['name' => 'A', 'request' => ['method' => 'GET', 'url' => 'https://example.com/', 'headers' => new \stdClass()]],
                ['name' => 'B', 'request' => ['method' => 'GET', 'url' => 'https://example.com/', 'headers' => (object) ['0' => 'x']]],
            ],
        ]]]);
        $test = VoltTest::fromJson($json);

        $text = $test->toJson();
        $this->assertStringContainsString('"headers": {}', $text);
        $this->assertMatchesRegularExpression('/"headers": \{\s*"0": "x"\s*\}/', $text);

        $definition = $test->toArray();
        $this->assertInstanceOf(\stdClass::class, self::at($definition, 'scenarios', 0));
        $this->assertInstanceOf(\stdClass::class, self::at($definition, 'scenarios', 0, 'steps', 0, 'request', 'headers'));
        $this->assertInstanceOf(\stdClass::class, self::at($definition, 'scenarios', 0, 'steps', 1, 'request', 'headers'));

        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);
        $test->run();

        $written = $processManager->getWrittenInput();
        $this->assertStringContainsString('"headers": {}', $written);
        $payload = json_decode($written, false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, self::at($payload, 'scenarios', 0, 'steps', 0, 'request', 'headers'));
        $headers = self::at($payload, 'scenarios', 0, 'steps', 1, 'request', 'headers');
        $this->assertInstanceOf(\stdClass::class, $headers);
        $this->assertSame(['0' => 'x'], get_object_vars($headers));
    }

    // --- SDK-built tests round-trip ---

    /**
     * @return array<string, array{\Closure(): VoltTest}>
     */
    public static function builtTests(): array
    {
        return [
            'constant with every field' => [static function (): VoltTest {
                $test = VoltTest::create('Everything', 'All test-level keys')
                    ->load(Load::constant(virtualUsers: 10, duration: '1m', rampUp: '10s', stopGrace: '0s'))
                    ->target('https://api.example.com')
                    ->http(timeout: '10s', idleTimeout: '45s', debug: true)
                    ->expectedStatuses([200, 201])
                    ->thresholds(['p95 < 500ms']);
                $test->scenario('Browse', description: 'Home page')->step('Home')->get('https://api.example.com/');

                return $test;
            }],
            'staged' => [static function (): VoltTest {
                $test = VoltTest::create('Staged')
                    ->load(Load::stages(initialVirtualUsers: 0, rampDownGrace: '15s', stopGrace: Duration::seconds(5))
                        ->rampTo(20, over: '30s')->hold('1m')->rampTo(0, over: '10s'));
                $test->scenario('Browse')->step('Home')->get('https://example.com/');

                return $test;
            }],
            'two weighted scenarios' => [static function (): VoltTest {
                $test = VoltTest::create('Weighted');
                $test->scenario('Browse', weight: 70)->step('Home')->get('https://example.com/');
                $test->scenario('Buy', weight: 30)->step('Cart')
                    ->post('https://example.com/cart')
                    ->json('{"id":1}');

                return $test;
            }],
            'form and raw bodies with a target' => [static function (): VoltTest {
                $test = VoltTest::create('Bodies')->target('https://shop.example.com');
                $s = $test->scenario('Buy');
                $s->step('Form')->post('/cart')->form(['product_id' => '42', 'qty' => 2, 'note' => 'red & blue', 'email' => '${email}']);
                $s->step('Raw')->put('/import')->body('<order id="1"/>', contentType: 'application/xml')->header('X-Request-Id', '${uuid}');
                $s->step('Empty raw')->post('/ping')->body('', 'text/plain');
                $s->step('Auth')->get('/me')->bearer('${env.API_TOKEN}')->thinkTime('1s-2s');

                return $test;
            }],
            'templated target' => [static function (): VoltTest {
                $test = VoltTest::create('Templated')->target('${BASE}');
                $test->scenario('Browse')->step('Home')->get('https://example.com/');

                return $test;
            }],
            'thresholds and expected statuses' => [static function (): VoltTest {
                $test = VoltTest::create('Rules')
                    ->thresholds(['p95 < 500ms', 'error_rate < 1%'])
                    ->expectedStatuses([200, 204, 302]);
                $test->scenario('Browse')->step('Home')->get('https://example.com/');

                return $test;
            }],
            'http with all three arguments' => [static function (): VoltTest {
                $test = VoltTest::create('Http')->http(timeout: Duration::seconds(5), idleTimeout: '1m', debug: true);
                $test->scenario('Browse')->step('Home')->get('https://example.com/');

                return $test;
            }],
        ];
    }

    /**
     * @param \Closure(): VoltTest $build
     */
    #[DataProvider('builtTests')]
    public function testBuiltTestRoundTrips(\Closure $build): void
    {
        $json = $build()->toJson();

        $this->assertSame($json, VoltTest::fromJson($json)->toJson());
    }

    public function testAbsoluteBaseUrlWithoutUrlDoesNotGainUrl(): void
    {
        $out = VoltTest::fromJson($this->definition(['target' => ['base_url' => 'https://api.example.com']]))->toArray();

        $this->assertSame(['base_url' => 'https://api.example.com'], $out['target']);
    }

    public function testUrlWithoutBaseUrlStaysUrlOnly(): void
    {
        $out = VoltTest::fromJson($this->definition(['target' => ['url' => 'not checked']]))->toArray();

        $this->assertSame(['url' => 'not checked'], $out['target']);
    }

    // --- top-level http ---

    public function testHttpObjectIsReadAndWrittenBack(): void
    {
        $test = VoltTest::fromJson($this->httpDefinition('{"follow_redirects":false,"max_redirects":5,"version":"1.1"}'));

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['follow_redirects' => false, 'max_redirects' => 5, 'version' => '1.1'], $array['http']);
        $payload = json_decode($this->runPayload($test), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame(['follow_redirects' => false, 'max_redirects' => 5, 'version' => '1.1'], $payload['http']);
    }

    public function testHttpTlsFixtureHttpObjectIsRead(): void
    {
        $fixture = json_decode($this->fixture('http_tls'), false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $fixture);

        $array = VoltTest::fromJson($this->fixture('http_tls'))->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame((array) $fixture->http, $array['http']);
    }

    /**
     * @return array<string, array{string, array<string, mixed>|null}>
     */
    public static function httpObjects(): array
    {
        return [
            'empty' => ['{}', null],
            'zero values' => ['{"max_redirects":0,"version":""}', null],
            'follow_redirects true' => ['{"follow_redirects":true}', ['follow_redirects' => true]],
            'zero max_redirects beside a value' => ['{"follow_redirects":false,"max_redirects":0}', ['follow_redirects' => false]],
            'key order of the contract' => ['{"version":"1.1","max_redirects":2,"follow_redirects":true}', ['follow_redirects' => true, 'max_redirects' => 2, 'version' => '1.1']],
            'duplicate max_redirects: the last wins' => ['{"max_redirects":2,"max_redirects":7}', ['max_redirects' => 7]],
            'duplicate version: a refused value before the last is not read' => ['{"version":"2","version":"1.1"}', ['version' => '1.1']],
            'duplicate follow_redirects: the last wins' => ['{"follow_redirects":true,"follow_redirects":false}', ['follow_redirects' => false]],
            'body and connection keys in the contract order' => [
                '{"response_header_timeout":"20s","tls_handshake_timeout":"5s","connect_timeout":"3s","discard_bodies":true,"max_body_size":"4mib","version":"1.1"}',
                ['version' => '1.1', 'max_body_size' => '4mib', 'discard_bodies' => true, 'connect_timeout' => '3s', 'tls_handshake_timeout' => '5s', 'response_header_timeout' => '20s'],
            ],
            'zero body and connection values' => [
                '{"max_body_size":"","discard_bodies":false,"connect_timeout":"","tls_handshake_timeout":"","response_header_timeout":""}',
                null,
            ],
            'max_body_size kept as written' => ['{"max_body_size":"1MB"}', ['max_body_size' => '1MB']],
            'max_body_size at the cap in bytes' => ['{"max_body_size":"1073741824"}', ['max_body_size' => '1073741824']],
            'max_body_size 1gib' => ['{"max_body_size":"1gib"}', ['max_body_size' => '1gib']],
            'max_body_size with leading zeros' => ['{"max_body_size":"000000000001gb"}', ['max_body_size' => '000000000001gb']],
            'a fraction of a kib is left to the engine' => ['{"max_body_size":"1.0001kib"}', ['max_body_size' => '1.0001kib']],
            'discard_bodies false beside a value' => ['{"discard_bodies":false,"connect_timeout":"1s"}', ['connect_timeout' => '1s']],
            'timeouts as compound durations' => ['{"connect_timeout":"1m30s","response_header_timeout":"1.5s"}', ['connect_timeout' => '1m30s', 'response_header_timeout' => '1.5s']],
        ];
    }

    /**
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('httpObjects')]
    public function testHttpObjectIsRead(string $http, ?array $expected): void
    {
        $test = VoltTest::fromJson($this->httpDefinition($http));

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        if ($expected === null) {
            $this->assertArrayNotHasKey('http', $array);
            $this->assertStringNotContainsString('"http"', $test->toJson());
        } else {
            $this->assertSame($expected, $array['http']);
        }
    }

    public function testHttpTlsZeroFixtureHttpObjectIsRead(): void
    {
        $array = VoltTest::fromJson($this->fixture('http_tls_zero'))->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertArrayNotHasKey('http', $array);
    }

    public function testImportedHttpObjectTakesLaterBuilderArguments(): void
    {
        $test = VoltTest::fromJson($this->httpDefinition('{"follow_redirects":false,"version":"1.1"}'))->http(maxRedirects: 3);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['follow_redirects' => false, 'max_redirects' => 3, 'version' => '1.1'], $array['http']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badHttpObjects(): array
    {
        $unsupported = "fromJson() does not support the http key '%s' yet; http takes follow_redirects, max_redirects, version, "
            . 'max_body_size, discard_bodies, connect_timeout, tls_handshake_timeout and response_header_timeout';

        return [
            'null' => ['null', 'fromJson(): http must be an object, got null'],
            'list' => ['[]', 'fromJson(): http must be an object, got array'],
            'string' => ['"1.1"', 'fromJson(): http must be an object, got string'],
            'version 2' => ['{"version":"2"}', 'fromJson(): http.version must be "1.1" or left out; leave it out to use HTTP/2 when the server offers it'],
            'version 1.0' => ['{"version":"1.0"}', 'fromJson(): http.version must be "1.1" or left out; leave it out to use HTTP/2 when the server offers it'],
            'version a number' => ['{"version":1.1}', 'fromJson(): http.version must be a string, got float'],
            'max_redirects -1' => ['{"max_redirects":-1}', 'fromJson(): http.max_redirects must not be negative; to stop following redirects, set follow_redirects: false'],
            'max_redirects a float' => ['{"max_redirects":5.0}', 'fromJson(): http.max_redirects must be an integer, got float'],
            'max_redirects beyond int64' => ['{"max_redirects":9223372036854775808}', 'fromJson(): http.max_redirects must be an integer, got float'],
            'max_redirects a string' => ['{"max_redirects":"5"}', 'fromJson(): http.max_redirects must be an integer, got string'],
            'max_redirects null' => ['{"max_redirects":null}', 'fromJson(): http.max_redirects must be an integer, got null'],
            'version null' => ['{"version":null}', 'fromJson(): http.version must be a string, got null'],
            'follow_redirects a string' => ['{"follow_redirects":"false"}', 'fromJson(): http.follow_redirects must be true or false, got string'],
            'follow_redirects a number' => ['{"follow_redirects":0}', 'fromJson(): http.follow_redirects must be true or false, got int'],
            'follow_redirects null' => ['{"follow_redirects":null}', 'fromJson(): http.follow_redirects must be true or false, got null'],
            'case variant' => ['{"Follow_Redirects":false}', sprintf($unsupported, 'Follow_Redirects')],
            'upper-case version' => ['{"VERSION":"1.1"}', sprintf($unsupported, 'VERSION')],
            'unknown key' => ['{"retries":3}', sprintf($unsupported, 'retries')],
            'case variant of max_body_size' => ['{"Max_Body_Size":"4mib"}', sprintf($unsupported, 'Max_Body_Size')],
            'case variant of discard_bodies' => ['{"DISCARD_BODIES":true}', sprintf($unsupported, 'DISCARD_BODIES')],
            'the first unsupported key in document order' => ['{"follow_redirects":true,"retries":3,"Version":"1.1"}', sprintf($unsupported, 'retries')],
            'an unsupported key before a bad value' => ['{"version":"2","Version":"1.1"}', sprintf($unsupported, 'Version')],
            'an unsupported key after a bad value' => ['{"connect_timeout":"0s","retries":3}', sprintf($unsupported, 'retries')],
            'duplicate version: the last is refused' => ['{"version":"1.1","version":"2"}', 'fromJson(): http.version must be "1.1" or left out'],
            'max_body_size null' => ['{"max_body_size":null}', 'fromJson(): http.max_body_size must be a string, got null'],
            'max_body_size a number' => ['{"max_body_size":1024}', 'fromJson(): http.max_body_size must be a string, got int'],
            'max_body_size zero' => ['{"max_body_size":"0"}', 'fromJson(): http.max_body_size must be greater than zero; to drop every body, use discard_bodies: true'],
            'max_body_size 0kb' => ['{"max_body_size":"0kb"}', 'fromJson(): http.max_body_size must be greater than zero'],
            'max_body_size over the cap' => ['{"max_body_size":"1073741825"}', 'fromJson(): http.max_body_size must be at most 1gib (1073741824 bytes)'],
            'max_body_size 1.5gib' => ['{"max_body_size":"1.5gib"}', 'fromJson(): http.max_body_size must be at most 1gib (1073741824 bytes)'],
            'max_body_size not a size' => ['{"max_body_size":"4 mib"}', 'fromJson(): http.max_body_size must be a number of bytes, or a number and a unit (b, kb, mb, gb, kib, mib or gib) such as "4mib"'],
            'max_body_size a fraction of a byte' => ['{"max_body_size":"1.5b"}', 'fromJson(): http.max_body_size must be a whole number of bytes'],
            'discard_bodies null' => ['{"discard_bodies":null}', 'fromJson(): http.discard_bodies must be true or false, got null'],
            'discard_bodies a string' => ['{"discard_bodies":"true"}', 'fromJson(): http.discard_bodies must be true or false, got string'],
            'discard_bodies a number' => ['{"discard_bodies":1}', 'fromJson(): http.discard_bodies must be true or false, got int'],
            'connect_timeout null' => ['{"connect_timeout":null}', 'fromJson(): http.connect_timeout must be a string, got null'],
            'tls_handshake_timeout null' => ['{"tls_handshake_timeout":null}', 'fromJson(): http.tls_handshake_timeout must be a string, got null'],
            'response_header_timeout null' => ['{"response_header_timeout":null}', 'fromJson(): http.response_header_timeout must be a string, got null'],
            'connect_timeout zero' => ['{"connect_timeout":"0s"}', "fromJson(): http.connect_timeout must be a positive duration such as '30s' or '5m'"],
            'tls_handshake_timeout not a duration' => ['{"tls_handshake_timeout":"5"}', "fromJson(): http.tls_handshake_timeout must be a positive duration such as '30s' or '5m'"],
            'response_header_timeout a number' => ['{"response_header_timeout":5}', 'fromJson(): http.response_header_timeout must be a string, got int'],
            'response_header_timeout negative' => ['{"response_header_timeout":"-1s"}', "fromJson(): http.response_header_timeout must be a positive duration such as '30s' or '5m'"],
        ];
    }

    #[DataProvider('badHttpObjects')]
    public function testBadHttpObjectIsRefused(string $http, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        VoltTest::fromJson($this->httpDefinition($http));
    }

    public function testHttpBodyAndConnectionKeysReachTheRunPayload(): void
    {
        $test = VoltTest::fromJson($this->httpDefinition('{"max_body_size":"4mib","discard_bodies":true,"connect_timeout":"5s","tls_handshake_timeout":"6s","response_header_timeout":"7s"}'));

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $payload = json_decode($this->runPayload($test), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame(
            ['max_body_size' => '4mib', 'discard_bodies' => true, 'connect_timeout' => '5s', 'tls_handshake_timeout' => '6s', 'response_header_timeout' => '7s'],
            $payload['http']
        );
    }

    public function testImportedDiscardBodiesIsTurnedOffByALaterHttpCall(): void
    {
        $test = VoltTest::fromJson($this->httpDefinition('{"discard_bodies":true,"connect_timeout":"5s"}'))->http(discardBodies: false);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['connect_timeout' => '5s'], $array['http']);
    }

    public function testRepeatedTopLevelHttpIsRefused(): void
    {
        // The definition format merges the two objects key by key; json_decode() keeps only the last.
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","http":{"discard_bodies":true},'
            . '"http":{"connect_timeout":"5s"},"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}';

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): the top-level key 'http' appears more than once; keep one http object");

        VoltTest::fromJson($json);
    }

    public function testRepeatedEscapedTopLevelHttpIsRefused(): void
    {
        // "\u0068ttp" is "http" once decoded.
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","http":{},"\\u0068ttp":{}}';

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("the top-level key 'http' appears more than once");

        VoltTest::fromJson($json);
    }

    public function testHttpKeyInsideAStepIsNotARepeatedTopLevelHttp(): void
    {
        $step = '{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"json","body_json":{"http":{"x":1},"http":{"y":2}}}}';
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","http":{"connect_timeout":"5s"},'
            . '"scenarios":[{"name":"S","steps":[' . $step . ']}]}';

        $array = VoltTest::fromJson($json)->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['connect_timeout' => '5s'], $array['http']);
    }

    public function testUpperCaseHttpKeyIsRefusedAtTheTopLevel(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson() does not support the top-level key 'HTTP' yet");

        VoltTest::fromJson($this->httpDefinition('{}', key: 'HTTP'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function httpValuesNotEchoed(): array
    {
        return [
            'version' => ['{"version":"zz-sentinel"}'],
            'follow_redirects' => ['{"follow_redirects":"zz-sentinel"}'],
            'max_redirects' => ['{"max_redirects":"zz-sentinel"}'],
            'unsupported key' => ['{"retries":"zz-sentinel"}'],
            'max_body_size' => ['{"max_body_size":"zz-sentinel"}'],
            'discard_bodies' => ['{"discard_bodies":"zz-sentinel"}'],
            'connect_timeout' => ['{"connect_timeout":"zz-sentinel"}'],
            'tls_handshake_timeout' => ['{"tls_handshake_timeout":"zz-sentinel"}'],
            'response_header_timeout' => ['{"response_header_timeout":"zz-sentinel"}'],
            'case variant' => ['{"Version":"zz-sentinel"}'],
            'http itself' => ['"zz-sentinel"'],
        ];
    }

    #[DataProvider('httpValuesNotEchoed')]
    public function testHttpMessagesNeverRepeatAValue(string $http): void
    {
        try {
            VoltTest::fromJson($this->httpDefinition($http));
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('http', $e->getMessage());
            $this->assertStringNotContainsString('zz-sentinel', $e->getMessage());
        }
    }

    // --- top-level tls ---

    public function testHttpTlsFixtureIsWrittenBackInTheSameKeyOrder(): void
    {
        $json = $this->fixture('http_tls');

        $out = VoltTest::fromJson($json)->toJson();

        // The same document with the same key order; only the indent differs.
        $this->assertSame(self::compact($json), self::compact($out));
        $decoded = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $tls = $decoded['tls'] ?? null;
        $this->assertIsArray($tls);
        $this->assertSame(['insecure_skip_verify', 'min_version', 'client_cert', 'client_key', 'ca_cert'], array_keys($tls));
    }

    public function testHttpTlsZeroFixtureIsWrittenWithoutItsZeroValues(): void
    {
        $out = VoltTest::fromJson($this->fixture('http_tls_zero'))->toJson();

        // No top-level http or tls; the steps' own redirect keys are kept as written.
        $this->assertSame(
            '{"schema_version":"2.0","name":"HTTP and TLS zero values","virtual_users":1,"duration":"30s","scenarios":[{"name":"Home","steps":['
                . '{"name":"Get home","request":{"method":"GET","url":"https://shop.example.com/"},"follow_redirects":false,"max_redirects":0},'
                . '{"name":"Zero max_redirects","request":{"method":"GET","url":"https://shop.example.com/a"},"max_redirects":0}]}]}',
            self::compact($out)
        );
    }

    /**
     * @return array<string, array{string, array<string, mixed>|null}>
     */
    public static function tlsObjects(): array
    {
        return [
            'empty' => ['{}', null],
            'zero values' => ['{"insecure_skip_verify":false,"min_version":"","client_cert":"","client_key":"","ca_cert":""}', null],
            'insecure_skip_verify' => ['{"insecure_skip_verify":true}', ['insecure_skip_verify' => true]],
            'min_version' => ['{"min_version":"1.0"}', ['min_version' => '1.0']],
            'ca_cert path' => ['{"ca_cert":"ca.pem"}', ['ca_cert' => 'ca.pem']],
            'client pair' => ['{"client_cert":"c.pem","client_key":"k.pem"}', ['client_cert' => 'c.pem', 'client_key' => 'k.pem']],
            'zero values beside a value' => ['{"insecure_skip_verify":false,"min_version":"1.2","ca_cert":""}', ['min_version' => '1.2']],
            'key order of the contract' => [
                '{"ca_cert":"ca.pem","client_key":"k.pem","client_cert":"c.pem","min_version":"1.3","insecure_skip_verify":true}',
                ['insecure_skip_verify' => true, 'min_version' => '1.3', 'client_cert' => 'c.pem', 'client_key' => 'k.pem', 'ca_cert' => 'ca.pem'],
            ],
            'duplicate min_version: the last wins' => ['{"min_version":"1.0","min_version":"1.3"}', ['min_version' => '1.3']],
            'duplicate min_version: a refused value before the last is not read' => ['{"min_version":"9","min_version":"1.2"}', ['min_version' => '1.2']],
            'duplicate client_key: the last wins' => ['{"client_cert":"c.pem","client_key":"a.pem","client_key":"b.pem"}', ['client_cert' => 'c.pem', 'client_key' => 'b.pem']],
            'duplicate insecure_skip_verify: the last wins' => ['{"insecure_skip_verify":true,"insecure_skip_verify":false,"min_version":"1.2"}', ['min_version' => '1.2']],
            'duplicate client_key: an empty last means not set' => ['{"ca_cert":"ca.pem","client_key":"k.pem","client_key":""}', ['ca_cert' => 'ca.pem']],
        ];
    }

    /**
     * @param array<string, mixed>|null $expected
     */
    #[DataProvider('tlsObjects')]
    public function testTlsObjectIsRead(string $tls, ?array $expected): void
    {
        $test = VoltTest::fromJson($this->httpDefinition($tls, key: 'tls'));

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        if ($expected === null) {
            $this->assertArrayNotHasKey('tls', $array);
            $this->assertStringNotContainsString('"tls"', $test->toJson());
        } else {
            $this->assertSame($expected, $array['tls']);
        }
    }

    public function testImportedTlsIsReplacedByALaterTlsCall(): void
    {
        $test = VoltTest::fromJson($this->httpDefinition('{"insecure_skip_verify":true,"client_cert":"c.pem","client_key":"k.pem"}', key: 'tls'))
            ->tls(minVersion: '1.3');

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['min_version' => '1.3'], $array['tls']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badTlsObjects(): array
    {
        $unsupported = "fromJson() does not support the tls key '%s'; tls takes insecure_skip_verify, min_version, client_cert, client_key and ca_cert";
        $minVersion = "fromJson(): tls.min_version must be '1.0', '1.1', '1.2' or '1.3'; leave it out for the engine default of '1.2'";
        $pair = 'fromJson(): tls.client_cert and client_key go together: mutual TLS needs the client certificate and its private key';

        return [
            'null' => ['null', 'fromJson(): tls must be an object, got null'],
            'list' => ['[]', 'fromJson(): tls must be an object, got array'],
            'string' => ['"1.3"', 'fromJson(): tls must be an object, got string'],
            'case variant' => ['{"Client_Key":"k.pem"}', sprintf($unsupported, 'Client_Key')],
            'upper-case key' => ['{"MIN_VERSION":"1.2"}', sprintf($unsupported, 'MIN_VERSION')],
            'unknown key' => ['{"verify":false}', sprintf($unsupported, 'verify')],
            'the first unsupported key in document order' => ['{"min_version":"9","ciphers":"x","Ca_Cert":"ca.pem"}', sprintf($unsupported, 'ciphers')],
            'insecure_skip_verify a string' => ['{"insecure_skip_verify":"true"}', 'fromJson(): tls.insecure_skip_verify must be true or false, got string'],
            'insecure_skip_verify null' => ['{"insecure_skip_verify":null}', 'fromJson(): tls.insecure_skip_verify must be true or false, got null'],
            'min_version a number' => ['{"min_version":1.2}', 'fromJson(): tls.min_version must be a string, got float'],
            'min_version null' => ['{"min_version":null}', 'fromJson(): tls.min_version must be a string, got null'],
            'min_version 1.4' => ['{"min_version":"1.4"}', $minVersion],
            'min_version blank' => ['{"min_version":" "}', $minVersion],
            'client_key a number' => ['{"client_cert":"c.pem","client_key":1}', 'fromJson(): tls.client_key must be a string, got int'],
            'ca_cert an object' => ['{"ca_cert":{}}', 'fromJson(): tls.ca_cert must be a string, got stdClass'],
            'client_cert without client_key' => ['{"client_cert":"c.pem"}', $pair],
            'client_key without client_cert' => ['{"client_cert":"","client_key":"k.pem"}', $pair],
            'blank ca_cert' => ['{"ca_cert":" \t"}', 'fromJson(): tls.ca_cert must not be blank'],
            'line break in a path' => ['{"ca_cert":"ca.pem\nx"}', 'fromJson(): tls.ca_cert must be a file path or inline PEM with a -----BEGIN line'],
            'duplicate min_version: the last is refused' => ['{"min_version":"1.2","min_version":"9"}', $minVersion],
        ];
    }

    #[DataProvider('badTlsObjects')]
    public function testBadTlsObjectIsRefused(string $tls, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        VoltTest::fromJson($this->httpDefinition($tls, key: 'tls'));
    }

    public function testUpperCaseTlsKeyIsRefusedAtTheTopLevel(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson() does not support the top-level key 'TLS' yet");

        VoltTest::fromJson($this->httpDefinition('{}', key: 'TLS'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tlsValuesNotEchoed(): array
    {
        $key = '-----BEGIN PRIVATE KEY-----\nzz-sentinel\n-----END PRIVATE KEY-----\n';

        return [
            'a non-string value' => ['{"client_cert":"c.pem","client_key":["' . $key . '"]}'],
            'a non-string min_version' => ['{"min_version":{"zz-sentinel":1}}'],
            'a blank-after-trim value' => ['{"client_cert":"c.pem","client_key":" \n"}'],
            'CR or LF in a value without its BEGIN line' => ['{"client_cert":"c.pem","client_key":"zz-sentinel\n-----END PRIVATE KEY-----\n"}'],
            'an unknown key' => ['{"private_key":"' . $key . '"}'],
            'a case variant' => ['{"Client_Key":"' . $key . '"}'],
            'a key without its certificate' => ['{"client_key":"' . $key . '"}'],
            'a bad min_version beside a key' => ['{"client_cert":"c.pem","client_key":"' . $key . '","min_version":"zz-sentinel"}'],
            'tls itself' => ['"' . $key . '"'],
        ];
    }

    #[DataProvider('tlsValuesNotEchoed')]
    public function testTlsMessagesNeverRepeatAValue(string $tls): void
    {
        try {
            VoltTest::fromJson($this->httpDefinition($tls, key: 'tls'));
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('tls', $e->getMessage());
            $this->assertStringNotContainsString('zz-sentinel', $e->getMessage());
            $this->assertStringNotContainsString('c.pem', $e->getMessage());
        }
    }

    public function testImportedTlsPathsAreResolvedForTheRunOnly(): void
    {
        $test = VoltTest::fromJson($this->httpDefinition('{"ca_cert":"' . basename(__FILE__) . '"}', key: 'tls'));
        $cwd = getcwd();
        $this->assertIsString($cwd);
        chdir(__DIR__);

        try {
            $payload = json_decode($this->runPayload($test), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            chdir($cwd);
        }

        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame(['ca_cert' => realpath(__FILE__)], $payload['tls']);
        $this->assertSame(['ca_cert' => basename(__FILE__)], $test->toArray()['tls']);
    }

    // --- top-level load ---

    public function testRateFixturesAreWrittenBackInTheSameKeyOrder(): void
    {
        foreach (['load_rate', 'load_ramping_rate'] as $fixture) {
            $json = $this->fixture($fixture);
            $out = VoltTest::fromJson($json)->toJson();

            // The same document with the same key order; only the indent differs.
            $this->assertSame(self::compact($json), self::compact($out), $fixture);
            $this->assertStringContainsString('"schema_version": "2.0"', $out);
        }
    }

    /**
     * @return array<string, array{string, string, array<string, mixed>}>
     */
    public static function loadObjects(): array
    {
        return [
            'rate, every key' => [
                '{"type":"rate","rate":5,"time_unit":"1m","duration":"2s","preallocated_virtual_users":2,"max_virtual_users":4}',
                ',"stop_grace":"3s"',
                ['stop_grace' => '3s', 'load' => ['type' => 'rate', 'rate' => 5, 'time_unit' => '1m', 'duration' => '2s', 'preallocated_virtual_users' => 2, 'max_virtual_users' => 4]],
            ],
            'rate, required keys only' => [
                '{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2}',
                '',
                ['load' => ['type' => 'rate', 'rate' => 5, 'duration' => '2s', 'preallocated_virtual_users' => 2]],
            ],
            'rate, max equal to preallocated' => [
                '{"type":"rate","rate":1,"duration":"1s","preallocated_virtual_users":3,"max_virtual_users":3}',
                '',
                ['load' => ['type' => 'rate', 'rate' => 1, 'duration' => '1s', 'preallocated_virtual_users' => 3, 'max_virtual_users' => 3]],
            ],
            'rate, keys in another order' => [
                '{"preallocated_virtual_users":2,"duration":"2s","rate":5,"type":"rate"}',
                '',
                ['load' => ['type' => 'rate', 'rate' => 5, 'duration' => '2s', 'preallocated_virtual_users' => 2]],
            ],
            'rate, zero values read as not set' => [
                '{"type":"rate","rate":5,"time_unit":"","duration":"2s","stages":[],"preallocated_virtual_users":2,"max_virtual_users":0}',
                ',"virtual_users":0,"stop_grace":""',
                ['load' => ['type' => 'rate', 'rate' => 5, 'duration' => '2s', 'preallocated_virtual_users' => 2]],
            ],
            'ramping_rate, every key' => [
                '{"type":"ramping_rate","time_unit":"1m","stages":[{"duration":"1s","target":20},{"duration":"2s","target":0}],"preallocated_virtual_users":2,"max_virtual_users":10}',
                ',"stop_grace":"0s"',
                ['stop_grace' => '0s', 'load' => ['type' => 'ramping_rate', 'time_unit' => '1m', 'stages' => [['duration' => '1s', 'target' => 20], ['duration' => '2s', 'target' => 0]], 'preallocated_virtual_users' => 2, 'max_virtual_users' => 10]],
            ],
            'ramping_rate, zero values read as not set' => [
                '{"type":"ramping_rate","rate":0,"duration":"","stages":[{"duration":"1s","target":20}],"preallocated_virtual_users":2}',
                '',
                ['load' => ['type' => 'ramping_rate', 'stages' => [['duration' => '1s', 'target' => 20]], 'preallocated_virtual_users' => 2]],
            ],
            'ramping_rate, a stage without target holds 0' => [
                '{"type":"ramping_rate","stages":[{"duration":"1s"},{"target":3,"duration":"1s"}],"preallocated_virtual_users":1}',
                '',
                ['load' => ['type' => 'ramping_rate', 'stages' => [['duration' => '1s', 'target' => 0], ['duration' => '1s', 'target' => 3]], 'preallocated_virtual_users' => 1]],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('loadObjects')]
    public function testLoadObjectIsRead(string $load, string $extra, array $expected): void
    {
        $out = VoltTest::fromJson($this->loadDefinition($load, $extra))->toArray();

        $this->assertSame('2.0', $out['schema_version']);
        $this->assertSame($expected, array_diff_key($out, array_flip(['schema_version', 'name', 'scenarios'])));
    }

    public function testDuplicateLoadKeysResolveLastWins(): void
    {
        // Every copy is well typed; a wrong-typed earlier copy is a known gap of json_decode().
        $out = VoltTest::fromJson($this->loadDefinition(
            '{"type":"ramping_rate","type":"rate","rate":3,"rate":7,"duration":"1s","duration":"2s","preallocated_virtual_users":1,"preallocated_virtual_users":2}'
        ))->toArray();

        $this->assertSame('2.0', $out['schema_version']);
        $this->assertSame(['type' => 'rate', 'rate' => 7, 'duration' => '2s', 'preallocated_virtual_users' => 2], $out['load']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function repeatedTopLevelLoads(): array
    {
        $rate = '{"type":"rate","rate":3,"duration":"1s","preallocated_virtual_users":1}';
        $ramping = '{"type":"ramping_rate","stages":[{"duration":"1s","target":2}],"preallocated_virtual_users":1}';

        return [
            // The definition format merges the copies key by key and accepts the same copy twice and
            // apart; json_decode() keeps only the last, so fromJson() refuses every repeat.
            'rate then ramping_rate' => ['"load":' . $rate . ',"load":' . $ramping],
            'the same copy twice' => ['"load":' . $rate . ',"load":' . $rate],
            'an escaped copy' => ['"load":' . $rate . ',"lo\u0061d":' . $ramping],
            'apart, with keys between' => ['"load":' . $rate . ',"description":"d","load":' . $rate],
        ];
    }

    #[DataProvider('repeatedTopLevelLoads')]
    public function testRepeatedTopLevelLoadIsRefused(string $loads): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): the top-level key 'load' appears more than once; keep one load object");

        VoltTest::fromJson('{"schema_version":"2.0","name":"T",' . $loads
            . ',"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function repeatedLoadStages(): array
    {
        $two = '"stages":[{"duration":"1s","target":5},{"duration":"1s","target":7}]';
        $one = '"stages":[{"duration":"1s","target":3}]';

        return [
            // The definition format decodes the second copy into the first's elements: targets 5 and 7.
            'a later stage without target' => ['{"type":"ramping_rate",' . $two . ',"stages":[{"duration":"1s","target":5},{"duration":"1s"}],"preallocated_virtual_users":1}'],
            'complete copies, longer first' => ['{"type":"ramping_rate",' . $two . ',' . $one . ',"preallocated_virtual_users":1}'],
            'complete copies, shorter first' => ['{"type":"ramping_rate",' . $one . ',' . $two . ',"preallocated_virtual_users":1}'],
            'an escaped copy, apart' => ['{"type":"ramping_rate",' . $one . ',"preallocated_virtual_users":1,"st\\u0061ges":[{"duration":"1s","target":3}]}'],
            'empty copies under type rate' => ['{"type":"rate","rate":3,"duration":"1s","stages":[],"stages":[],"preallocated_virtual_users":1}'],
        ];
    }

    #[DataProvider('repeatedLoadStages')]
    public function testRepeatedLoadStagesIsRefused(string $load): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): the load key 'stages' appears more than once; keep one stages list");

        VoltTest::fromJson($this->loadDefinition($load));
    }

    public function testStagesOutsideTheTopLevelLoadAreNotCountedAsRepeated(): void
    {
        $out = VoltTest::fromJson('{"schema_version":"2.0","name":"T","stages":[],"description":"\\"stages\\":[]",'
            . '"load":{"type":"ramping_rate","stages":[{"duration":"1s","target":4}],"preallocated_virtual_users":1},"scenarios":['
            . '{"name":"Own","load":{"type":"stages","stages":[{"duration":"1s","target":1}]},"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]},'
            . '{"name":"S","steps":[{"name":"B","request":{"method":"POST","url":"https://e.example/","headers":{"Content-Type":"application/json"},'
            . '"body_type":"json","body_json":{"stages":1,"load":{"stages":[],"stages":[]}}}}]}]}')->toArray();

        $this->assertSame('2.0', $out['schema_version']);
        $this->assertSame(['type' => 'ramping_rate', 'stages' => [['duration' => '1s', 'target' => 4]], 'preallocated_virtual_users' => 1], $out['load']);
    }

    /**
     * Strings inside nested values that hold brackets or an escaped quote, placed before the load.
     *
     * @return array<string, array{string}>
     */
    public static function bracketsInNestedStrings(): array
    {
        return [
            'an unbalanced {' => ['a{b'],
            'an unbalanced }' => ['a}b'],
            'an unbalanced [ and ]' => ['a[b]]c'],
            'an escaped quote and }' => ['a\\"}\\"b'],
        ];
    }

    #[DataProvider('bracketsInNestedStrings')]
    public function testBracketsInNestedStringsDoNotMoveTheLoadCount(string $name): void
    {
        $scenarios = '"scenarios":[{"name":"' . $name . '","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]';
        $rate = '{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2}';
        $ramping = '{"type":"ramping_rate","stages":[{"duration":"1s","target":4}],"stages":[{"duration":"1s","target":4}],"preallocated_virtual_users":1}';

        $out = VoltTest::fromJson('{"schema_version":"2.0","name":"T",' . $scenarios . ',"load":' . $rate . '}')->toArray();
        $this->assertSame('2.0', $out['schema_version']);
        $this->assertSame(['type' => 'rate', 'rate' => 5, 'duration' => '2s', 'preallocated_virtual_users' => 2], $out['load']);

        foreach (['"load":' . $rate . ',' . $scenarios . ',"load":' . $rate => 'load', $scenarios . ',"load":' . $ramping => 'stages'] as $members => $key) {
            try {
                VoltTest::fromJson('{"schema_version":"2.0","name":"T",' . $members . '}');
                $this->fail('a repeated ' . $key . ' was read');
            } catch (ConfigException $e) {
                $this->assertStringContainsString("key '" . $key . "' appears more than once", $e->getMessage());
            }
        }
    }

    public function testLoadKeysBelowTheTopLevelAreNotCountedAsARepeatedLoad(): void
    {
        $out = VoltTest::fromJson('{"schema_version":"2.0","name":"T","description":"\"load\":{\"type\":\"rate\"}",'
            . '"load":{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2},"scenarios":['
            . '{"name":"Own","load":{"type":"constant","virtual_users":1,"duration":"1s"},"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]},'
            . '{"name":"S","steps":[{"name":"B","request":{"method":"POST","url":"https://e.example/","headers":{"Content-Type":"application/json"},'
            . '"body_type":"json","body_json":{"load":{"load":1.50}}}}]}]}')->toArray();

        $this->assertSame('2.0', $out['schema_version']);
        $this->assertSame(['type' => 'rate', 'rate' => 5, 'duration' => '2s', 'preallocated_virtual_users' => 2], $out['load']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badStopGraceBesideALoad(): array
    {
        return [
            'not a duration' => ['"zz-sentinel"', "fromJson(): stop_grace must be a duration of zero or more such as '30s'"],
            'negative' => ['"-1s"', "fromJson(): stop_grace must be a duration of zero or more such as '30s'"],
            'a number' => ['987654321', 'fromJson(): stop_grace must be a string, got int'],
            'a float' => ['9876.54321', 'fromJson(): stop_grace must be a string, got float'],
            'null' => ['null', 'fromJson(): stop_grace must be a string, got null'],
            'an object' => ['{"zz-sentinel":1}', 'fromJson(): stop_grace must be a string, got stdClass'],
        ];
    }

    #[DataProvider('badStopGraceBesideALoad')]
    public function testBadStopGraceBesideALoadNeverRepeatsAValue(string $stopGrace, string $message): void
    {
        try {
            VoltTest::fromJson($this->loadDefinition('{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2}', ',"stop_grace":' . $stopGrace));
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertSame($message, $e->getMessage());
            foreach (['zz-sentinel', '987654321', '9876.54321', '-1s'] as $value) {
                $this->assertStringNotContainsString($value, $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function badLoadObjects(): array
    {
        $unsupported = "fromJson() does not support the load key '%s'; the top-level load takes type, rate, time_unit, duration, "
            . 'stages, preallocated_virtual_users and max_virtual_users';
        $rate = '"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2';
        $ramping = '"type":"ramping_rate","stages":[{"duration":"1s","target":5}],"preallocated_virtual_users":2';
        $topLevelType = 'fromJson(): load.type must be "rate" or "ramping_rate" at the top level; for a constant or staged load, use virtual_users and duration, or stages';

        return [
            'null' => ['null', '', 'fromJson(): load must be an object, got null'],
            'list' => ['[]', '', 'fromJson(): load must be an object, got array'],
            'string' => ['"rate"', '', 'fromJson(): load must be an object, got string'],
            'case variant Rate' => ['{"type":"rate","Rate":5,"duration":"2s","preallocated_virtual_users":2}', '', sprintf($unsupported, 'Rate')],
            'case variant TYPE' => ['{"TYPE":"rate"}', '', sprintf($unsupported, 'TYPE')],
            'unknown key' => ['{' . $rate . ',"iterations":3}', '', sprintf($unsupported, 'iterations')],
            'virtual_users inside load' => ['{' . $rate . ',"virtual_users":3}', '', sprintf($unsupported, 'virtual_users')],
            'initial_virtual_users inside load' => ['{' . $ramping . ',"initial_virtual_users":0}', '', sprintf($unsupported, 'initial_virtual_users')],
            'ramp_down_grace inside load' => ['{' . $ramping . ',"ramp_down_grace":"1s"}', '', sprintf($unsupported, 'ramp_down_grace')],
            'load.stop_grace' => ['{' . $rate . ',"stop_grace":"5s"}', '', 'fromJson(): load.stop_grace does not apply to the test-level load; use the top-level stop_grace'],
            'the first unsupported key in document order' => ['{"type":"rate","vus":1,"stop_grace":"1s"}', '', sprintf($unsupported, 'vus')],
            'type missing' => ['{"rate":5,"duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.type must be the string "rate" or "ramping_rate", got null'],
            'type null' => ['{"type":null,"rate":5}', '', 'fromJson(): load.type must be the string "rate" or "ramping_rate", got null'],
            'type a number' => ['{"type":1}', '', 'fromJson(): load.type must be the string "rate" or "ramping_rate", got int'],
            'type constant' => ['{"type":"constant","virtual_users":2,"duration":"1s"}', '', sprintf($unsupported, 'virtual_users')],
            'type constant, rate keys' => ['{"type":"constant","duration":"1s"}', '', $topLevelType],
            'type stages' => ['{"type":"stages","stages":[{"duration":"1s","target":1}]}', '', $topLevelType],
            'type case variant' => ['{"type":"Rate","rate":5,"duration":"2s","preallocated_virtual_users":2}', '', $topLevelType],
            'rate a float' => ['{"type":"rate","rate":5.0,"duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate must be an integer, got float'],
            'rate a fraction' => ['{"type":"rate","rate":0.5,"duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate must be an integer, got float'],
            'rate an exponent' => ['{"type":"rate","rate":1e2,"duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate must be an integer, got float'],
            'rate beyond int64' => ['{"type":"rate","rate":9223372036854775808,"duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate must be an integer, got float'],
            'rate a string' => ['{"type":"rate","rate":"5","duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate must be an integer, got string'],
            'rate null' => ['{"type":"rate","rate":null,"duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate must be an integer, got null'],
            'rate negative' => ['{"type":"rate","rate":-1,"duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate must not be negative'],
            'rate 0' => ['{"type":"rate","rate":0,"duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate is required (at least 1) for type rate'],
            'rate missing' => ['{"type":"rate","duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate is required (at least 1) for type rate'],
            'rate duration missing' => ['{"type":"rate","rate":5,"preallocated_virtual_users":2}', '', 'fromJson(): load.duration is required for type rate'],
            'rate duration ""' => ['{"type":"rate","rate":5,"duration":"","preallocated_virtual_users":2}', '', 'fromJson(): load.duration is required for type rate'],
            'rate duration 0s' => ['{"type":"rate","rate":5,"duration":"0s","preallocated_virtual_users":2}', '', "fromJson(): load.duration must be a positive duration such as '30s' or '5m'"],
            'rate duration a number' => ['{"type":"rate","rate":5,"duration":30,"preallocated_virtual_users":2}', '', 'fromJson(): load.duration must be a string, got int'],
            'rate with stages' => ['{' . $rate . ',"stages":[{"duration":"1s","target":1}]}', '', 'fromJson(): load.stages does not apply to type rate; use type ramping_rate'],
            'time_unit 0' => ['{' . $rate . ',"time_unit":"0"}', '', "fromJson(): load.time_unit must be a positive duration such as '30s' or '5m'"],
            'time_unit -1s' => ['{' . $rate . ',"time_unit":"-1s"}', '', "fromJson(): load.time_unit must be a positive duration such as '30s' or '5m'"],
            'time_unit null' => ['{' . $rate . ',"time_unit":null}', '', 'fromJson(): load.time_unit must be a string, got null'],
            'preallocated missing' => ['{"type":"rate","rate":5,"duration":"2s"}', '', 'fromJson(): load.preallocated_virtual_users is required (at least 1)'],
            'preallocated 0' => ['{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":0}', '', 'fromJson(): load.preallocated_virtual_users is required (at least 1)'],
            'preallocated a float' => ['{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2.0}', '', 'fromJson(): load.preallocated_virtual_users must be an integer, got float'],
            'preallocated negative' => ['{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":-2}', '', 'fromJson(): load.preallocated_virtual_users must not be negative'],
            'max below preallocated' => ['{' . $rate . ',"max_virtual_users":1}', '', 'fromJson(): load.max_virtual_users must be at least preallocated_virtual_users, or left out'],
            'max a float' => ['{' . $rate . ',"max_virtual_users":4.0}', '', 'fromJson(): load.max_virtual_users must be an integer, got float'],
            'max negative' => ['{' . $rate . ',"max_virtual_users":-1}', '', 'fromJson(): load.max_virtual_users must not be negative'],
            'ramping with rate' => ['{' . $ramping . ',"rate":5}', '', "fromJson(): load.rate does not apply to type ramping_rate; set each stage's target"],
            'ramping with duration' => ['{' . $ramping . ',"duration":"1m"}', '', 'fromJson(): load.duration does not apply to type ramping_rate; the stages set the length'],
            'ramping without stages' => ['{"type":"ramping_rate","preallocated_virtual_users":2}', '', 'fromJson(): load.stages is required for type ramping_rate (at least one stage)'],
            'ramping with empty stages' => ['{"type":"ramping_rate","stages":[],"preallocated_virtual_users":2}', '', 'fromJson(): load.stages is required for type ramping_rate (at least one stage)'],
            'ramping stages an object' => ['{"type":"ramping_rate","stages":{"0":{"duration":"1s","target":1}},"preallocated_virtual_users":2}', '', 'fromJson(): load.stages must be a list, got stdClass'],
            'ramping every target 0' => ['{"type":"ramping_rate","stages":[{"duration":"1s","target":0},{"duration":"1s"}],"preallocated_virtual_users":2}', '', 'fromJson(): load never goes above a rate of 0, so the run would do nothing; set a stage target above 0'],
            'stage target a float' => ['{"type":"ramping_rate","stages":[{"duration":"1s","target":5.0}],"preallocated_virtual_users":2}', '', 'fromJson(): load.stages[0].target must be an integer, got float'],
            'stage target a fraction' => ['{"type":"ramping_rate","stages":[{"duration":"1s","target":1},{"duration":"1s","target":2.5}],"preallocated_virtual_users":2}', '', 'fromJson(): load.stages[1].target must be an integer, got float'],
            'stage target negative' => ['{"type":"ramping_rate","stages":[{"duration":"1s","target":-1}],"preallocated_virtual_users":2}', '', 'fromJson(): load.stages[0].target must not be negative'],
            'stage target null' => ['{"type":"ramping_rate","stages":[{"duration":"1s","target":null}],"preallocated_virtual_users":2}', '', 'fromJson(): load.stages[0].target must be an integer, got null'],
            'stage duration missing' => ['{"type":"ramping_rate","stages":[{"target":1}],"preallocated_virtual_users":2}', '', 'fromJson(): load.stages[0].duration is required'],
            'stage duration 0' => ['{"type":"ramping_rate","stages":[{"duration":"0","target":1}],"preallocated_virtual_users":2}', '', "fromJson(): load.stages[0].duration must be a positive duration such as '30s' or '5m'"],
            'stage case variant' => ['{"type":"ramping_rate","stages":[{"Duration":"1s","target":1}],"preallocated_virtual_users":2}', '', "fromJson() does not support the load.stages[0] key 'Duration'; a stage takes duration and target"],
            'stage not an object' => ['{"type":"ramping_rate","stages":[5],"preallocated_virtual_users":2}', '', 'fromJson(): load.stages[0] must be an object, got int'],
            'with flat virtual_users' => ['{' . $rate . '}', ',"virtual_users":5', "fromJson(): load can't be used with virtual_users; the top-level load replaces virtual_users, duration, ramp_up and stages"],
            'with flat duration' => ['{' . $rate . '}', ',"duration":"1m"', "fromJson(): load can't be used with duration"],
            'with flat ramp_up' => ['{' . $rate . '}', ',"ramp_up":"1s"', "fromJson(): load can't be used with ramp_up"],
            'with flat stages' => ['{' . $ramping . '}', ',"stages":[{"duration":"1s","target":1}]', "fromJson(): load can't be used with stages"],
            'with flat initial_virtual_users' => ['{' . $ramping . '}', ',"initial_virtual_users":0', 'fromJson(): initial_virtual_users needs stages; leave it out with a top-level load'],
            'with flat ramp_down_grace' => ['{' . $ramping . '}', ',"ramp_down_grace":"1s"', 'fromJson(): ramp_down_grace needs stages; leave it out with a top-level load'],
            'with a wrongly typed flat virtual_users' => ['{' . $rate . '}', ',"virtual_users":"5"', 'fromJson(): virtual_users must be an integer of 0 or more, got'],
            'with a null flat virtual_users' => ['{' . $rate . '}', ',"virtual_users":null', 'fromJson(): virtual_users must be an integer of 0 or more, got null'],
            'with a null flat stages' => ['{' . $rate . '}', ',"stages":null', 'fromJson(): stages must be a list, got null'],
            'duplicate rate: the last is refused' => ['{"type":"rate","rate":5,"rate":0,"duration":"2s","preallocated_virtual_users":2}', '', 'fromJson(): load.rate is required (at least 1) for type rate'],
        ];
    }

    #[DataProvider('badLoadObjects')]
    public function testBadLoadObjectIsRefused(string $load, string $extra, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        VoltTest::fromJson($this->loadDefinition($load, $extra));
    }

    public function testCaseVariantLoadIsRefusedAtTheTopLevel(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson() does not support the top-level key 'Load' yet");

        VoltTest::fromJson($this->loadDefinition('{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2}', key: 'Load'));
    }

    public function testLoadIsRefusedWhenEveryLoadScenarioHasItsOwnLoad(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('fromJson(): load applies to no scenario: every load scenario has its own load; leave the top-level load out');

        VoltTest::fromJson('{"schema_version":"2.0","name":"T","load":{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2},"scenarios":['
            . '{"name":"Setup","run_once":true,"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]},'
            . '{"name":"S","load":{"type":"constant","virtual_users":1,"duration":"1s"},"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}');
    }

    public function testLoadIsReadWhenSomeLoadScenarioHasNoLoadOfItsOwn(): void
    {
        $out = VoltTest::fromJson('{"schema_version":"2.0","name":"T","load":{"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2},"scenarios":['
            . '{"name":"Own","load":{"type":"constant","virtual_users":1,"duration":"1s"},"steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]},'
            . '{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}')->toArray();

        $this->assertSame('2.0', $out['schema_version']);
        $this->assertIsArray($out['load']);
        $this->assertSame('rate', $out['load']['type'] ?? null);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function loadValuesNotEchoed(): array
    {
        $rate = '"type":"rate","rate":5,"duration":"2s","preallocated_virtual_users":2';

        return [
            'type' => ['{"type":"zz-sentinel"}', ''],
            'rate' => ['{"type":"rate","rate":"zz-sentinel"}', ''],
            'duration' => ['{"type":"rate","rate":5,"duration":"zz-sentinel","preallocated_virtual_users":2}', ''],
            'time_unit' => ['{' . $rate . ',"time_unit":"zz-sentinel"}', ''],
            'preallocated_virtual_users' => ['{"type":"rate","preallocated_virtual_users":"zz-sentinel"}', ''],
            'max_virtual_users' => ['{' . $rate . ',"max_virtual_users":"zz-sentinel"}', ''],
            'stages' => ['{"type":"ramping_rate","stages":"zz-sentinel"}', ''],
            'stage duration' => ['{"type":"ramping_rate","stages":[{"duration":"zz-sentinel","target":1}],"preallocated_virtual_users":2}', ''],
            'stage target' => ['{"type":"ramping_rate","stages":[{"duration":"1s","target":"zz-sentinel"}],"preallocated_virtual_users":2}', ''],
            'stage itself' => ['{"type":"ramping_rate","stages":["zz-sentinel"],"preallocated_virtual_users":2}', ''],
            'load.stop_grace' => ['{' . $rate . ',"stop_grace":"zz-sentinel"}', ''],
            'unsupported key' => ['{' . $rate . ',"vus":"zz-sentinel"}', ''],
            'case variant' => ['{' . $rate . ',"Rate":"zz-sentinel"}', ''],
            'load itself' => ['"zz-sentinel"', ''],
        ];
    }

    #[DataProvider('loadValuesNotEchoed')]
    public function testLoadMessagesNeverRepeatAValue(string $load, string $extra): void
    {
        try {
            VoltTest::fromJson($this->loadDefinition($load, $extra));
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('load', $e->getMessage());
            $this->assertStringNotContainsString('zz-sentinel', $e->getMessage());
        }
    }

    // --- refusals ---

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function badDurations(): array
    {
        return [
            'zero http_timeout' => [['http_timeout' => '0s'], 'http_timeout'],
            'zero target.idle_timeout' => [['target' => ['idle_timeout' => '0']], 'target.idle_timeout'],
            'zero stage duration' => [
                ['virtual_users' => 0, 'duration' => '', 'stages' => [['duration' => '1m', 'target' => 5], ['duration' => '0s', 'target' => 0]]],
                'stages[1].duration',
            ],
            'bad ramp_up' => [['ramp_up' => 'abc'], 'ramp_up'],
            'zero duration' => [['duration' => '0'], 'duration'],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('badDurations')]
    public function testBadDurationIsRefusedNamingTheKey(array $fields, string $key): void
    {
        try {
            VoltTest::fromJson($this->definition($fields));
            $this->fail('the definition was read');
        } catch (ConfigException $e) {
            $this->assertStringContainsString($key, $e->getMessage());
            $this->assertInstanceOf(VoltTestException::class, $e->getPrevious());
        }
    }

    public function testStagedLoadWithZeroVirtualUsersIsRead(): void
    {
        $out = VoltTest::fromJson($this->definition([
            'virtual_users' => 0,
            'duration' => '',
            'stages' => [['duration' => '1m', 'target' => 5]],
        ]))->toArray();

        $this->assertArrayNotHasKey('virtual_users', $out);
        $this->assertSame([['duration' => '1m', 'target' => 5]], $out['stages']);
    }

    public function testZeroRampUpAndRampDownGraceAreKept(): void
    {
        $constant = VoltTest::fromJson($this->definition(['ramp_up' => '0s']))->toArray();
        $staged = VoltTest::fromJson($this->definition([
            'virtual_users' => 0,
            'duration' => '',
            'stages' => [['duration' => '1m', 'target' => 5]],
            'ramp_down_grace' => '0s',
        ]))->toArray();

        $this->assertSame('0s', $constant['ramp_up'] ?? null);
        $this->assertSame('0s', $staged['ramp_down_grace'] ?? null);
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function badLoads(): array
    {
        $stages = [['duration' => '1m', 'target' => 5]];

        return [
            'virtual_users with stages' => [['virtual_users' => 5, 'duration' => '', 'stages' => $stages], 'virtual_users'],
            'initial_virtual_users with constant' => [['initial_virtual_users' => 0], 'initial_virtual_users'],
            'ramp_down_grace with constant' => [['ramp_down_grace' => '10s'], 'ramp_down_grace'],
            'duration with stages' => [['virtual_users' => 0, 'stages' => $stages], 'duration'],
            'ramp_up with stages' => [['virtual_users' => 0, 'duration' => '', 'ramp_up' => '5s', 'stages' => $stages], 'ramp_up'],
            'no load' => [['virtual_users' => 0, 'duration' => ''], 'virtual_users'],
            'virtual_users not an int' => [['virtual_users' => '5'], 'virtual_users'],
            'initial_virtual_users a fraction' => [
                ['virtual_users' => 0, 'duration' => '', 'initial_virtual_users' => 2.5, 'stages' => $stages],
                'initial_virtual_users must be an integer of 0 or more, got 2.5',
            ],
            'stage not an object' => [
                ['virtual_users' => 0, 'duration' => '', 'stages' => [5]],
                'stages[0] must be an object, got 5',
            ],
            'stage duration a number' => [
                ['virtual_users' => 0, 'duration' => '', 'stages' => [['duration' => 60, 'target' => 5]]],
                'stages[0].duration must be a string, got 60',
            ],
            'stage with an extra key' => [
                ['virtual_users' => 0, 'duration' => '', 'stages' => [['duration' => '1m', 'target' => 5, 'rate' => 1]]],
                'stages[0].rate',
            ],
            'stage target a fraction' => [
                ['virtual_users' => 0, 'duration' => '', 'stages' => [['duration' => '1m', 'target' => 4.5]]],
                'stages[0].target must be an integer of 0 or more, got 4.5',
            ],
            'negative stage target' => [
                ['virtual_users' => 0, 'duration' => '', 'stages' => [['duration' => '1m', 'target' => -1]]],
                'stages[0].target',
            ],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('badLoads')]
    public function testBadLoadIsRefusedNamingTheKey(array $fields, string $key): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($key);

        VoltTest::fromJson($this->definition($fields));
    }

    public function testKeysAreCaseSensitive(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("'Name'");

        VoltTest::fromJson('{"schema_version":"2.0","name":"a","Name":"b","virtual_users":1}');
    }

    public function testLastDuplicateKeyWins(): void
    {
        $test = VoltTest::fromJson('{"schema_version":"2.0","name":"a","name":"b","virtual_users":1}');

        $this->assertSame('b', $test->toArray()['name']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badVersions(): array
    {
        return [
            'missing' => ['{"name":"a","virtual_users":1}'],
            'v1 string' => ['{"schema_version":"1","name":"a","virtual_users":1}'],
            'number' => ['{"schema_version":2,"name":"a","virtual_users":1}'],
            'newer minor' => ['{"schema_version":"2.1","name":"a","virtual_users":1}'],
        ];
    }

    #[DataProvider('badVersions')]
    public function testSchemaVersionMustBeTwoPointZero(string $json): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('schema_version');

        VoltTest::fromJson($json);
    }

    public function testInvalidJsonIsRefused(): void
    {
        try {
            VoltTest::fromJson('{"schema_version":');
            $this->fail('invalid JSON was read');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('not valid JSON', $e->getMessage());
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
        }
    }

    public function testTopLevelArrayIsRefused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('must be a JSON object');

        VoltTest::fromJson('[{"schema_version":"2.0"}]');
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function badFields(): array
    {
        return [
            'blank name' => [['name' => ' '], 'name'],
            'name a number' => [['name' => 5], 'fromJson(): name must be a non-blank string, got 5'],
            'http_debug not a bool' => [['http_debug' => 'yes'], 'http_debug'],
            'description not a string' => [['description' => 1], 'description'],
            'target extra key' => [['target' => ['host' => 'x']], 'target.host'],
            'target not an object' => [['target' => 'https://example.com'], 'target'],
            'bad base_url' => [['target' => ['base_url' => 'ftp://x']], 'target.base_url'],
            'expected_statuses not a list' => [['expected_statuses' => 200], 'expected_statuses must be a list of status codes, got 200'],
            'scenarios an object' => [['scenarios' => ['name' => 'S']], 'scenarios must be a list, got stdClass'],
            'bad status' => [['expected_statuses' => [200, 99]], 'expected_statuses[1]'],
            'blank threshold' => [['thresholds' => ['p95 < 1s', '']], 'thresholds[1]'],
            'scenario not an object' => [['scenarios' => ['S']], 'scenarios[0]'],
            'scenario without name' => [['scenarios' => [['steps' => []]]], 'scenarios[0].name'],
            'scenario name a number' => [['scenarios' => [['name' => 7]]], 'fromJson(): scenarios[0].name must be a non-blank string, got 7'],
            'float in a scenario' => [['scenarios' => [['name' => 'S', 'x' => [1, 2.5]]]], 'scenarios[0].x[1]'],
            'body_json string' => [['scenarios' => [['name' => 'S', 'a' => ['b' => ['body_json' => 'x']]]]], "scenarios[0].a.b.body_json must be a JSON object or array, got string"],
            'body_json null' => [['scenarios' => [['name' => 'S', 'body_json' => null]]], 'scenarios[0].body_json must be a JSON object or array, got null'],
            'body_json number' => [['scenarios' => [['name' => 'S', 'body_json' => 1]]], 'scenarios[0].body_json must be a JSON object or array, got int'],
        ];
    }

    /**
     * @param array<string, mixed> $fields
     */
    #[DataProvider('badFields')]
    public function testBadFieldIsRefusedNamingTheKey(array $fields, string $key): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($key);

        VoltTest::fromJson($this->definition($fields));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function floatLiterals(): array
    {
        return [
            '1.50' => ['1.50', 'scenarios[0].v'],
            '-1e3' => ['-1e3', 'scenarios[0].v'],
            '1E2' => ['1E2', 'scenarios[0].v'],
            '10.0' => ['10.0', 'scenarios[0].v'],
            'beyond int64' => ['9223372036854775808', 'scenarios[0].v'],
        ];
    }

    #[DataProvider('floatLiterals')]
    public function testFloatLiteralsInScenariosAreRefused(string $literal, string $path): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($path);

        VoltTest::fromJson('{"schema_version":"2.0","name":"a","virtual_users":1,"scenarios":[{"name":"S","v":' . $literal . '}]}');
    }

    // --- JSON bodies ---

    private const LITERALS_BODY = '{"price":19.90,"e":1e3,"E":-1.5E+2,"big":12345678901234567890,"neg":-0,"o":{},"l":[],'
        . '"u":"\u00e9\ud83d\ude00","s":"a\/b","sp":"x  y","q":"say \"hi\"","bs":"c:\\\\d","n":null,"t":true}';

    public function testBodyLiteralsSurviveByteForByteInToJsonAndRun(): void
    {
        // White space only between tokens: "c:\\d" and "x  y" hold a colon and spaces of their own.
        $spaced = (string) preg_replace('/("(?:[^"\\\\]|\\\\.)*")|([,:\[{])/', "\$1\$2 \n\t", self::LITERALS_BODY);
        $json = $this->bodyDefinition($spaced);
        $this->assertNotSame(self::LITERALS_BODY, $spaced);

        $test = VoltTest::fromJson($json);
        $text = $test->toJson();
        $this->assertStringContainsString('"body_json": ' . self::LITERALS_BODY . "\n", $text);
        $this->assertSame(self::stripWhitespace($json), self::stripWhitespace($text));

        $written = $this->runPayload(VoltTest::fromJson($json));
        $this->assertStringContainsString('"body_json": ' . self::LITERALS_BODY . "\n", $written);
    }

    public function testTopLevelArrayBodyAndEmptyBodiesSurvive(): void
    {
        foreach (['[]', '{}', '[{}]', '[[],{"a":[]}]', '[1,19.90,"x"]'] as $body) {
            $text = VoltTest::fromJson($this->bodyDefinition($body))->toJson();
            $this->assertStringContainsString('"body_json": ' . $body . "\n", $text, $body);
        }
    }

    public function testImportedBodyIsStableAcrossRoundTrips(): void
    {
        $first = VoltTest::fromJson($this->fixture('body_json'))->toJson();
        $second = VoltTest::fromJson($first)->toJson();

        $this->assertSame($first, $second);
        $this->assertSame($second, VoltTest::fromJson($second)->toJson());
    }

    public function testToArrayHoldsTheBodyTextAndJsonEncodeStillWorks(): void
    {
        $definition = VoltTest::fromJson($this->bodyDefinition('{"p":19.90,"o":{}}'))->toArray();

        $body = self::at($definition, 'scenarios', 0, 'steps', 0, 'request', 'body_json');
        $this->assertInstanceOf(RawJson::class, $body);
        $this->assertSame('{"p":19.90,"o":{}}', $body->json);
        $this->assertStringContainsString('"body_json":{"p":19.9,"o":{}}', json_encode($definition, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, array{\Closure(): VoltTest}>
     */
    public static function bodyBuilders(): array
    {
        /** @param \Closure(Step): mixed $body */
        $step = static function (\Closure $body): \Closure {
            return static function () use ($body): VoltTest {
                $test = VoltTest::create('Bodies');
                $body($test->scenario('S')->step('A')->post('https://api.example.com/a'));

                return $test;
            };
        };

        return [
            'json array' => [$step(static fn (Step $s) => $s->json([
                'price' => 19.9, 'whole' => 10.0, 'big' => PHP_INT_MAX, 'empty' => new \stdClass(), 'list' => [],
                'text' => 'é / "q" \\ x  y', 'nested' => ['a' => [1, [2, ['b' => null, 't' => true]]]],
            ]))],
            'json list' => [$step(static fn (Step $s) => $s->json([[], new \stdClass(), [1.5, -0.0]]))],
            'json string' => [$step(static fn (Step $s) => $s->json('{"price": 19.90}'))],
            'form' => [$step(static fn (Step $s) => $s->form(['a' => 'x  y', 'n' => 2, 'e' => '${email}']))],
            'body' => [$step(static fn (Step $s) => $s->body('<a>19.90</a>', contentType: 'application/xml'))],
            'bearer' => [$step(static fn (Step $s) => $s->json(['a' => 1])->bearer('${token}'))],
            'basicAuth' => [$step(static fn (Step $s) => $s->json(['o' => new \stdClass()])->basicAuth('user', 'p@ss'))],
        ];
    }

    /**
     * @param \Closure(): VoltTest $build
     */
    #[DataProvider('bodyBuilders')]
    public function testBodiesBuiltWithEachMethodRoundTrip(\Closure $build): void
    {
        $built = $build()->toJson();
        $imported = VoltTest::fromJson($built)->toJson();

        // A json() body is pretty-printed when built and kept compact once read back.
        $this->assertSame(self::stripWhitespace($built), self::stripWhitespace($imported));
        $this->assertEquals(json_decode($built), json_decode($imported));
        $this->assertSame($imported, VoltTest::fromJson($imported)->toJson());
        $this->assertSame(self::stripWhitespace($this->runPayload($build())), self::stripWhitespace($this->runPayload(VoltTest::fromJson($built))));
    }

    public function testEscapedKeySpellingCounts(): void
    {
        $json = $this->definitionText('{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"json",'
            . '"body\u005fjson":{"p":19.90}}}');

        $text = VoltTest::fromJson($json)->toJson();
        $this->assertStringContainsString('"body_json": {"p":19.90}', $text);
    }

    public function testCaseVariantIsNotABody(): void
    {
        // The sibling step's real body_json makes fromJson() run the scanner over the whole text.
        $real = ',{"name":"B","request":{"method":"POST","url":"https://e.example/","body_type":"json","body_json":{"r":1.50}}}';

        $kept = VoltTest::fromJson($this->definitionText('{"name":"A","Body_Json":{"a":1,"o":{}}}' . $real))->toArray();
        $this->assertInstanceOf(\stdClass::class, self::at($kept, 'scenarios', 0, 'steps', 0, 'Body_Json'));
        $this->assertInstanceOf(RawJson::class, self::at($kept, 'scenarios', 0, 'steps', 1, 'request', 'body_json'));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("can't keep the number at scenarios[0].steps[0].BODY_JSON.p yet");
        VoltTest::fromJson($this->definitionText('{"name":"A","BODY_JSON":{"p":19.90}}' . $real));
    }

    public function testBodyJsonInsideABodyIsPartOfIt(): void
    {
        $body = '{"body_json":{"body_json":[1.50,{}]},"x":{"body_json":"y"}}';
        $text = VoltTest::fromJson($this->bodyDefinition($body))->toJson();

        $this->assertStringContainsString('"body_json": ' . $body . "\n", $text);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function duplicateKeys(): array
    {
        $req = static fn (string $body): string => '{"method":"POST","url":"https://e.example/","body_type":"json","body_json":' . $body . '}';

        return [
            'body_json twice' => [
                '{"name":"A","request":{"method":"POST","url":"https://e.example/","body_json":{"a":1.50},"body_type":"json","body_json":[2.50]}}',
                '[2.50]',
            ],
            'escaped spelling after the plain one' => [
                '{"name":"A","request":{"body_json":{"a":1.50},"body\u005fjson":{"b":2.50}}}',
                '{"b":2.50}',
            ],
            'keys inside a body are kept as written' => ['{"name":"A","request":' . $req('{"a":1.50,"a":2.50}') . '}', '{"a":1.50,"a":2.50}'],
        ];
    }

    #[DataProvider('duplicateKeys')]
    public function testDuplicateKeysResolveLastWins(string $step, string $body): void
    {
        $definition = VoltTest::fromJson($this->definitionText($step))->toArray();
        $request = self::at($definition, 'scenarios', 0, 'steps', 0, 'request');
        $this->assertInstanceOf(\stdClass::class, $request);

        $this->assertInstanceOf(RawJson::class, $request->body_json);
        $this->assertSame($body, $request->body_json->json);
    }

    public function testARepeatedRequestIsRefused(): void
    {
        $req = static fn (string $body): string => '{"method":"POST","url":"https://e.example/","body_type":"json","body_json":' . $body . '}';

        foreach ([
            '{"name":"A","request":' . $req('{"a":1.50}') . ',"request":' . $req('{"b":2.50}') . '}',
            '{"name":"A","request":' . $req('{"a":1.50}') . ',"request":{"method":"GET","url":"https://e.example/"}},{"name":"B","request":' . $req('{"a":1.50}') . '}',
        ] as $steps) {
            try {
                VoltTest::fromJson($this->definitionText($steps));
                $this->fail('a repeated request was read');
            } catch (ConfigException $e) {
                $this->assertSame("fromJson(): the key 'request' appears more than once in scenarios[0].steps[0]; keep one", $e->getMessage());
            }
        }
    }

    public function testRepeatedStepsListsAndARepeatedScenariosListAreRefused(): void
    {
        $step = static fn (string $name, string $body): string => '{"name":"' . $name . '","request":{"method":"POST","url":"https://e.example/","body_type":"json","body_json":' . $body . '}}';
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","scenarios":[{"name":"S",'
            . '"steps":[' . $step('A', '{"a":1.50}') . ',' . $step('B', '{"b":1.50}') . ',' . $step('C', '{"c":1.50}') . '],'
            . '"steps":[' . $step('X', '[19.90]') . ']}],'
            . '"scenarios":[{"name":"S2","steps":[{"name":"P"},' . $step('Q', '{"q":0.10}') . ']}]}';

        try {
            VoltTest::fromJson($json);
            $this->fail('a repeated scenarios list was read');
        } catch (ConfigException $e) {
            $this->assertSame("fromJson(): the top-level key 'scenarios' appears more than once; keep one scenarios list", $e->getMessage());
        }

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): the key 'steps' appears more than once in scenarios[0]; keep one");
        VoltTest::fromJson(substr($json, 0, (int) strpos($json, ',"scenarios":[{"name":"S2"')) . '}');
    }

    public function testBodyInARepeatGroupIsKept(): void
    {
        $json = $this->definitionText('{"name":"Wait","repeat":{"until":"done","max":3},"steps":[{"name":"Poll","request":'
            . '{"method":"POST","url":"https://e.example/","body_type":"json","body_json":{"n":0.50,"o":{}}}}]}');

        $text = VoltTest::fromJson($json)->toJson();
        $this->assertStringContainsString('"body_json": {"n":0.50,"o":{}}', $text);
    }

    public function testBodyDeeperThanTheJsonMethodLimitIsKept(): void
    {
        $body = str_repeat('{"a":[', 200) . '19.90' . str_repeat(']}', 200);
        $json = $this->bodyDefinition($body);

        $this->assertStringContainsString('"body_json": ' . $body . "\n", VoltTest::fromJson($json)->toJson());
        $this->assertStringContainsString('"body_json": ' . $body . "\n", $this->runPayload(VoltTest::fromJson($json)));
    }

    public function testStringShapedLikeTheInternalMarkerRoundTrips(): void
    {
        $guess = 'volttest-raw-json-' . str_repeat('0', 32) . '-0';
        $json = $this->definitionText('{"name":"' . $guess . '","request":{"method":"POST","url":"https://e.example/","body_type":"json",'
            . '"body_json":{"' . $guess . '":"' . $guess . '","p":19.90}},"note":"\"' . $guess . '\""}');

        $text = VoltTest::fromJson($json)->toJson();
        $this->assertSame(self::stripWhitespace($json), self::stripWhitespace($text));
        $this->assertSame(self::scenariosText($json), self::scenariosText($this->runPayload(VoltTest::fromJson($json))));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function mismatches(): array
    {
        return [
            'string vs int' => ['{"a":"1"}', '{"a":1}'],
            'float vs int' => ['{"a":1e3}', '{"a":1000}'],
            'int vs float' => ['{"a":1}', '{"a":1.0}'],
            'list vs object' => ['[]', '{}'],
            'key order' => ['{"b":1,"a":2}', '{"a":2,"b":1}'],
            'null vs false' => ['[null]', '[false]'],
            'not JSON' => ['{"a":', '{"a":1}'],
        ];
    }

    #[DataProvider('mismatches')]
    public function testTextThatDecodesDifferentlyFailsClosed(string $raw, string $decoded): void
    {
        $node = json_decode('{"body_json":' . $decoded . '}', false, 512, JSON_THROW_ON_ERROR);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('scenarios[0].body_json could not be kept exactly as written');

        BodyJsonScanner::restore([$node], [0 => ['body_json' => $raw]], 'scenarios');
    }

    public function testTextForAMissingNodeFailsClosed(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('scenarios[0].request.body_json could not be kept exactly as written');

        BodyJsonScanner::restore([(object) ['request' => new \stdClass()]], [0 => ['request' => ['body_json' => '{}']]], 'scenarios');
    }

    public function testScannerIsUsedOnlyForObjectAndArrayBodiesAndCheckNumbers(): void
    {
        $this->assertFalse(BodyJsonScanner::needsScan([(object) ['body_json' => 'x', 'a' => [(object) ['body_json' => null]]]], '{}'));
        $this->assertFalse(BodyJsonScanner::needsScan([(object) ['Body_Json' => new \stdClass()]], '{}'));
        $this->assertTrue(BodyJsonScanner::needsScan([(object) ['a' => [(object) ['body_json' => []]]]], '{}'));

        $this->assertTrue(BodyJsonScanner::needsScan([(object) ['checks' => [(object) ['equals' => 'x'], (object) ['contains' => 1.5]]]], '{}'));
        $this->assertTrue(BodyJsonScanner::needsScan([(object) ['checks' => [(object) ['equals' => 9.2233720368547758E+18]]]], '{}'));
        $this->assertFalse(BodyJsonScanner::needsScan([(object) ['checks' => [(object) ['equals' => 'x', 'contains' => true, 'count' => 1.5]]]], '{}'));
        $this->assertFalse(BodyJsonScanner::needsScan([(object) ['checks' => (object) ['equals' => 1.5]]], '{}'));
        $this->assertFalse(BodyJsonScanner::needsScan([(object) ['checks' => [[(object) ['equals' => 1.5]]]]], '{}'));
        $this->assertFalse(BodyJsonScanner::needsScan([(object) ['checks' => [(object) ['x' => (object) ['equals' => 1.5]]]]], '{}'));
        $this->assertFalse(BodyJsonScanner::needsScan([(object) ['Checks' => [(object) ['equals' => 1.5]]]], '{}'));
        $this->assertFalse(BodyJsonScanner::needsScan([(object) ['body_json' => 'x', 'vars' => (object) ['equals' => 1.5]]], '{}'));
    }

    public function testPlainIntegerCheckValuesDoNotNeedTheScanner(): void
    {
        $steps = static fn (mixed ...$values): array => [(object) ['steps' => [(object) ['checks' => array_map(
            static fn (mixed $value): \stdClass => (object) ['type' => 'json', 'equals' => $value, 'contains' => $value],
            $values
        )]]]];

        $this->assertFalse(BodyJsonScanner::needsScan($steps(200, 42, -7, PHP_INT_MAX, PHP_INT_MIN, 0), '{"equals":-7}'));
        $this->assertFalse(BodyJsonScanner::needsScan($steps(0), '{"url":"https://e.example/2024-01-05","sku":"sku-0","y":-0.5,"z":-0e1,"w":-0E1}'));
        // json_decode() reads -0 as int 0, so a zero needs the scanner when the text may hold a -0.
        foreach (['{"equals":-0}', '{"equals":-0,"a":1}', "{\"equals\":\n\t-0\n}", '{"contains" : -0 }'] as $json) {
            $this->assertTrue(BodyJsonScanner::needsScan($steps(0), $json), $json);
        }
        $this->assertFalse(BodyJsonScanner::needsScan($steps(42), '{"equals":-0}'));
        $this->assertTrue(BodyJsonScanner::needsScan($steps((object) ['body_json' => (object) ['n' => 1.5]]), '{}'));
        $this->assertTrue(BodyJsonScanner::needsScan($steps([(object) ['body_json' => []]]), '{}'));
    }

    public function testBodyUnderACheckValueIsKept(): void
    {
        $json = $this->checksDefinition('{"type":"json","selector":"$.v","equals":{"body_json":{"n":1.50}},"contains":[{"body_json":[0.10]}]}');

        $test = VoltTest::fromJson($json);
        $this->assertSame('{"n":1.50}', self::rawAt($test->toArray(), 'scenarios', 0, 'steps', 0, 'checks', 0, 'equals', 'body_json'));
        $this->assertSame(self::stripWhitespace($json), self::stripWhitespace($test->toJson()));
    }

    public function testCheckNumberTextIsKeptOnlyWhenItDecodesToTheSameFiniteValue(): void
    {
        $node = (object) ['equals' => 1.5, 'contains' => 0];
        BodyJsonScanner::restore([$node], [0 => ['equals' => '1.50', 'contains' => '-0']], 'scenarios');
        $this->assertInstanceOf(RawJson::class, $node->equals);
        $this->assertSame('1.50', $node->equals->json);
        $this->assertInstanceOf(RawJson::class, $node->contains);
        $this->assertSame('-0', $node->contains->json);

        // Left as a float for checkKeepable() to refuse.
        $node = (object) ['equals' => INF];
        BodyJsonScanner::restore([$node], [0 => ['equals' => '1e999']], 'scenarios');
        $this->assertSame(INF, $node->equals);
    }

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function checkNumberMismatches(): array
    {
        return [
            'other number' => ['2.50', 1.5],
            'int vs float' => ['1', 1.0],
            'float vs int' => ['1.0', 1],
            'string' => ['1', '1'],
            'not JSON' => ['1.', 1.0],
            'object' => ['1', new \stdClass()],
        ];
    }

    #[DataProvider('checkNumberMismatches')]
    public function testCheckNumberTextThatDecodesDifferentlyFailsClosed(string $raw, mixed $decoded): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('scenarios[0].checks[0].equals could not be kept exactly as written');

        BodyJsonScanner::restore([(object) ['checks' => [(object) ['equals' => $decoded]]]], [0 => ['checks' => [0 => ['equals' => $raw]]]], 'scenarios');
    }

    // --- number literals in checks ---

    /**
     * @return array<string, array{string, string}>
     */
    public static function checkLiterals(): array
    {
        $cases = [];
        foreach (['equals', 'contains'] as $operator) {
            foreach (['1.50', '-1e3', '1E2', '42.0', '-0', '12345678901234567890', '9223372036854775808', '-9223372036854775809', '1e-400', '0.10'] as $literal) {
                $cases["{$operator} {$literal}"] = [$operator, $literal];
            }
        }

        return $cases;
    }

    #[DataProvider('checkLiterals')]
    public function testCheckNumberLiteralsSurviveByteForByte(string $operator, string $literal): void
    {
        $json = $this->checksDefinition('{"type":"json","selector":"$.v","' . $operator . '":' . $literal . '}');

        $test = VoltTest::fromJson($json);
        $text = $test->toJson();
        $this->assertStringContainsString('"' . $operator . '": ' . $literal . "\n", $text);
        $this->assertSame(self::stripWhitespace($json), self::stripWhitespace($text));
        $this->assertSame($text, VoltTest::fromJson($text)->toJson());
        $this->assertSame($literal, self::rawAt($test->toArray(), 'scenarios', 0, 'steps', 0, 'checks', 0, $operator));
        $this->assertStringContainsString('"' . $operator . '": ' . $literal . "\n", $this->runPayload(VoltTest::fromJson($json)));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function plainCheckIntegers(): array
    {
        $cases = [];
        foreach (['equals', 'contains'] as $operator) {
            foreach (['0', '42', '-7', '9223372036854775807', '-9223372036854775808'] as $literal) {
                $cases["{$operator} {$literal}"] = [$operator, $literal];
            }
        }

        return $cases;
    }

    #[DataProvider('plainCheckIntegers')]
    public function testPlainIntegerCheckValuesStayIntegers(string $operator, string $literal): void
    {
        $json = $this->checksDefinition('{"type":"json","selector":"$.v","' . $operator . '":' . $literal . '}');

        $test = VoltTest::fromJson($json);
        $this->assertSame((int) $literal, self::at($test->toArray(), 'scenarios', 0, 'steps', 0, 'checks', 0, $operator));
        $text = $test->toJson();
        $this->assertStringContainsString('"' . $operator . '": ' . $literal . "\n", $text);
        $this->assertSame(self::stripWhitespace($json), self::stripWhitespace($text));
        $this->assertStringContainsString('"' . $operator . '": ' . $literal . "\n", $this->runPayload(VoltTest::fromJson($json)));
    }

    public function testFixtureCheckLiteralsAreWrittenAsRead(): void
    {
        $text = VoltTest::fromJson($this->fixture('checks'))->toJson();

        foreach (['"equals": 42', '"equals": 1234567890123456789', '"equals": 1.50', '"contains": 7', '"equals": -1e3,'] as $member) {
            $this->assertStringContainsString($member . "\n", $text);
        }
    }

    public function testCheckNumberOutOfFloatRangeIsRefused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('the number at scenarios[0].steps[0].checks[1].equals is out of range');

        VoltTest::fromJson($this->checksDefinition('{"type":"json","selector":"$.a","equals":1},{"type":"json","selector":"$.v","equals":1e999}'));
    }

    public function testAnEscapedCheckKeyIsTheSameKey(): void
    {
        $definition = VoltTest::fromJson($this->checksDefinition('{"type":"json","selector":"$.v","equ\u0061ls":1.50}'))->toArray();

        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame('1.50', self::rawAt($definition, 'scenarios', 0, 'steps', 0, 'checks', 0, 'equals'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function checkDuplicateKeys(): array
    {
        $check = static fn (string $members): string => '{"type":"json","selector":"$.v",' . $members . '}';

        return [
            'number then string' => [$check('"equals":1.50,"equals":"x"'), 'equals'],
            'string then number' => [$check('"equals":"x","equals":1.50'), 'equals'],
            'two numbers' => [$check('"equals":1.50,"equals":-1e3'), 'equals'],
            'number then true' => [$check('"equals":1.50,"equals":true'), 'equals'],
            'number then object' => [$check('"equals":1.50,"equals":{}'), 'equals'],
            'escaped key after the plain one' => [$check('"equals":2.50,"equ\u0061ls":1.50'), 'equals'],
            'plain key after the escaped one' => [$check('"equ\u0061ls":1.50,"equals":"x"'), 'equals'],
            'contains twice' => [$check('"contains":"x","contains":-0'), 'contains'],
            'number then plain integer' => [$check('"equals":1.50,"equals":42'), 'equals'],
            'plain integer then number' => [$check('"equals":42,"equals":1.50'), 'equals'],
            '-0 then 0' => [$check('"contains":-0,"contains":0'), 'contains'],
            '0 then -0' => [$check('"contains":0,"contains":-0'), 'contains'],
            'big integer then plain integer' => [$check('"equals":9223372036854775808,"equ\u0061ls":7'), 'equals'],
        ];
    }

    #[DataProvider('checkDuplicateKeys')]
    public function testCheckDuplicateKeysAreRefused(string $check, string $key): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("fromJson(): the key '{$key}' appears more than once in scenarios[0].steps[0].checks[0]; keep one");

        VoltTest::fromJson($this->checksDefinition($check));
    }

    public function testDuplicateChecksListIsRefused(): void
    {
        foreach ([
            '{"name":"A","request":{"method":"GET","url":"https://e.example/"},"checks":[{"type":"json","selector":"$.v","equals":1.50}],"checks":[{"type":"json","selector":"$.w","equals":"x"}]}',
            '{"name":"A","checks":[{"type":"json","selector":"$.v","equals":1.50},{"type":"json","selector":"$.w","equals":2.50}],"checks":[{"type":"json","selector":"$.x","equals":3.50}]}',
        ] as $step) {
            try {
                VoltTest::fromJson($this->definitionText($step));
                $this->fail('a repeated checks list was read');
            } catch (ConfigException $e) {
                $this->assertSame("fromJson(): the key 'checks' appears more than once in scenarios[0].steps[0]; keep one", $e->getMessage());
            }
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nonCheckNumbers(): array
    {
        return [
            'case variant' => ['{"name":"A","checks":[{"type":"json","selector":"$.v","Equals":1.50}]}', 'scenarios[0].steps[0].checks[0].Equals'],
            'other operator' => ['{"name":"A","checks":[{"type":"json","selector":"$.v","count":1.50}]}', 'scenarios[0].steps[0].checks[0].count'],
            'vars' => ['{"name":"A","vars":{"equals":1.50}}', 'scenarios[0].steps[0].vars.equals'],
            'checks object' => ['{"name":"A","checks":{"equals":1.50}}', 'scenarios[0].steps[0].checks.equals'],
            'list in checks' => ['{"name":"A","checks":[[{"equals":1.50}]]}', 'scenarios[0].steps[0].checks[0][0].equals'],
            'object in a check' => ['{"name":"A","checks":[{"type":"json","x":{"equals":1.50}}]}', 'scenarios[0].steps[0].checks[0].x.equals'],
            'Checks key' => ['{"name":"A","Checks":[{"type":"json","equals":1.50}]}', 'scenarios[0].steps[0].Checks[0].equals'],
            'beside a kept literal' => ['{"name":"A","checks":[{"type":"json","selector":"$.v","equals":1.50,"max":2.50}]}', 'scenarios[0].steps[0].checks[0].max'],
        ];
    }

    #[DataProvider('nonCheckNumbers')]
    public function testNumbersOutsideACheckValueAreStillRefused(string $step, string $path): void
    {
        // The sibling step's kept literal makes fromJson() run the scanner over the whole text.
        $sibling = '{"name":"B","checks":[{"type":"json","selector":"$.v","equals":1.50}]}';
        $this->assertSame('1.50', self::rawAt(VoltTest::fromJson($this->definitionText($sibling))->toArray(), 'scenarios', 0, 'steps', 0, 'checks', 0, 'equals'));

        foreach ([$this->definitionText($step), $this->definitionText($step . ',' . $sibling)] as $json) {
            try {
                VoltTest::fromJson($json);
                $this->fail("{$path} was kept");
            } catch (ConfigException $e) {
                $this->assertStringContainsString("can't keep the number at {$path} yet", $e->getMessage());
            }
        }
    }

    public function testCheckLiteralsInAGroupBesideABodyAreKept(): void
    {
        $json = $this->definitionText('{"name":"Wait","repeat":{"until":"done","max":3},"steps":[{"name":"Poll","request":'
            . '{"method":"POST","url":"https://e.example/","body_type":"json","body_json":{"n":0.50,"checks":[{"equals":1.50}]}},'
            . '"checks":[{"type":"json","selector":"$.n","equals":0.50},{"type":"json","selector":"$.l","contains":1E2}]}]}');

        $text = VoltTest::fromJson($json)->toJson();
        $this->assertSame(self::stripWhitespace($json), self::stripWhitespace($text));
        $this->assertStringContainsString('"body_json": {"n":0.50,"checks":[{"equals":1.50}]}', $text);
    }

    public function testToArrayHoldsTheCheckNumberTextAndJsonEncodeStillWorks(): void
    {
        $definition = VoltTest::fromJson($this->checksDefinition('{"type":"json","selector":"$.v","equals":19.90}'))->toArray();

        $this->assertSame('19.90', self::rawAt($definition, 'scenarios', 0, 'steps', 0, 'checks', 0, 'equals'));
        $this->assertStringContainsString('"equals":19.9}', json_encode($definition, JSON_THROW_ON_ERROR));
    }

    public function testStepWithEveryCheckMethodRoundTrips(): void
    {
        $test = VoltTest::create('Checks')->target('https://shop.example.com');
        $test->scenario('Shop')->step('Everything')->get('/cart')
            ->checkStatus([200, 201])
            ->checkStatusNot(500, onFail: OnFail::Abort)
            ->checkStatusBetween(200, 299, name: 'any 2xx', onFail: OnFail::Record)
            ->checkHeader('Content-Type', 'application/json')
            ->checkHeaderContains('Cache-Control', 'max-age')
            ->checkHeaderExists('X-Request-Id', onFail: OnFail::Fail)
            ->checkHeaderMatches('ETag', '^W/"[0-9a-f]+"$')
            ->checkBodyEquals('<p>Café & Bar</p>')
            ->checkBodyContains("Caf\u{00E9} \u{2028} <b>")
            ->checkBodyNotContains('Internal Server Error')
            ->checkBodyMatches('(?i)results?: \d+')
            ->checkBodySize(below: '50kb')
            ->checkBodyEmpty(name: 'empty body')
            ->checkJson('data.price', 1.5)
            ->checkJsonExists('data.id')
            ->checkJsonMissing('error')
            ->checkJsonType('data.items', 'array')
            ->checkJsonCount('data.items', above: 0)
            ->checkJsonMatches('data.slug', '^[a-z0-9-]+$')
            ->checkJsonContains('data.prices', new JsonNumber('19.90'))
            ->checkHtmlExists('form#login input[name=email]')
            ->checkHtmlText('h1', 'Sale')
            ->checkResponseTime(atMost: '500ms', onFail: OnFail::Fail)
            ->checkFinalUrl('https://shop.example.com/cart')
            ->checkFinalUrlContains('/cart')
            ->checkFinalUrlMatches('^https://shop\.example\.com/')
            ->checkCookieExists('session_id', onFail: OnFail::Abort);
        $json = $test->toJson();
        $checks = self::at($test->toArray(), 'scenarios', 0, 'steps', 0, 'checks');
        $this->assertIsArray($checks);
        $this->assertCount(27, $checks);
        $pairs = [];
        foreach ($checks as $check) {
            $this->assertIsArray($check);
            $this->assertIsString($check['type']);
            $pairs[] = $check['type'] . ' ' . implode(',', array_keys(array_diff_key($check, array_flip(['type', 'selector', 'name', 'on_fail']))));
        }
        $this->assertCount(27, array_unique($pairs), 'each check method writes its own type and operator');
        $this->assertStringContainsString('"equals": 1.5' . "\n", $json);
        $this->assertStringContainsString('"contains": 19.90' . "\n", $json);

        $again = VoltTest::fromJson($json)->toJson();
        $this->assertSame($json, $again);
        $this->assertSame($json, VoltTest::fromJson($again)->toJson());
    }

    public function testDecodedComparatorNormalisesStringsOnly(): void
    {
        $in = $this->fixture('checks');
        $out = VoltTest::fromJson($in)->toJson();
        $expected = self::decodedStrings(self::scenariosText($in));
        $this->assertSame($expected, self::decodedStrings(self::scenariosText($out)));

        // Escaping a string differently is not a change.
        $this->assertSame($expected, self::decodedStrings(self::scenariosText(self::replaceOnce($out, '"Sale"', '"S\u0061le"'))));

        $minusZero = $this->checksDefinition('{"type":"json","selector":"$.v","equals":-0}');
        $minusZeroOut = VoltTest::fromJson($minusZero)->toJson();
        $this->assertSame(self::decodedStrings(self::scenariosText($minusZero)), self::decodedStrings(self::scenariosText($minusZeroOut)));

        foreach ([
            [$in, $out, '"equals": 1.50', '"equals": 1.5'],
            [$in, $out, '"equals": -1e3', '"equals": -1000.0'],
            [$in, $out, '"equals": "Sale"', '"equals": "Sold"'],
            [$minusZero, $minusZeroOut, '"equals": -0', '"equals": 0'],
        ] as [$source, $written, $from, $to]) {
            $mutated = self::replaceOnce($written, $from, $to);
            $this->assertNotSame(
                self::decodedStrings(self::scenariosText($source)),
                self::decodedStrings(self::scenariosText($mutated)),
                "{$from} -> {$to} was not caught"
            );
        }
    }

    // --- extractors and step thresholds ---

    public function testStepWithEveryExtractorAndThresholdsRoundTrips(): void
    {
        $test = self::everyExtractorTest();
        $definition = $test->toArray();
        $extracts = self::at($definition, 'scenarios', 0, 'steps', 0, 'extract');
        $this->assertIsArray($extracts);
        $this->assertCount(42, $extracts);
        $shapes = [];
        $picks = [];
        $onFails = [];
        foreach ($extracts as $extract) {
            $this->assertIsArray($extract);
            $type = $extract['type'] ?? null;
            $pick = $extract['pick'] ?? '';
            $onFail = $extract['on_fail'] ?? 'none';
            $this->assertIsString($type);
            $this->assertIsString($pick);
            $this->assertIsString($onFail);
            $shapes[] = $type . ' ' . json_encode(array_diff_key($extract, array_flip(['variable_name', 'selector', 'type'])));
            if ($pick !== '') {
                $picks[] = $type . ' ' . $pick;
            }
            if (($extract['required'] ?? false) === true) {
                $onFails[] = $type . ' ' . $onFail . (isset($extract['attribute']) ? ' attribute' : '');
            }
        }
        // 42 less the five required extractors with OnFail::Abort, which is the default and is left out.
        $this->assertCount(37, array_unique($shapes), 'each extractor writes its own shape');
        sort($picks);
        $this->assertSame([
            'html all', 'html first', 'html first', 'html last', 'html random',
            'json all', 'json first', 'json last', 'json random', 'json random',
            'regex all', 'regex first', 'regex last', 'regex random',
        ], $picks);
        sort($onFails);
        $expectedOnFails = [];
        foreach (['cookie', 'header', 'html', 'json', 'regex'] as $type) {
            foreach (['fail', 'none', 'none', 'record'] as $onFail) {
                $expectedOnFails[] = "{$type} {$onFail}";
            }
        }
        $expectedOnFails[] = 'html none attribute';
        $expectedOnFails[] = 'html record attribute';
        $expectedOnFails[] = 'json record';
        sort($expectedOnFails);
        $this->assertSame($expectedOnFails, $onFails, 'required with OnFail::Abort writes no on_fail, so it shows as none');
        $this->assertSame(['p95 < 300ms', 'check_rate > 99.5%', 'ttfb_p99 < 200ms'], self::at($definition, 'scenarios', 0, 'steps', 0, 'thresholds'));

        $encoded = json_encode($definition, JSON_THROW_ON_ERROR);
        $imported = VoltTest::fromJson($encoded)->toArray();
        $this->assertInstanceOf(\stdClass::class, self::at($imported, 'scenarios', 0), 'the scenario was not read as a decoded tree');
        $this->assertSame($encoded, json_encode($imported, JSON_THROW_ON_ERROR));

        $json = $test->toJson();
        $this->assertSame($json, VoltTest::fromJson($json)->toJson());
    }

    public function testObjectAndStringThresholdsOnScenariosAndStepsComeBackUnchanged(): void
    {
        $step = '{"name":"Search","request":{"method":"GET","url":"https://e.example/search"},"thresholds":['
            . '"ttfb_p99 < 300ms",{"expr":"failed == 0","abort_on_fail":true,"delay_abort":"10s"},'
            . '{"delay_abort":"5s","abort_on_fail":true,"expr":"p99 < 1s"},{"expr":"bytes_received < 2MiB"},"p95<500ms"]}';
        $scenario = '{"name":"S","thresholds":["iterations > 100",{"expr":"check_rate >= 99.5%","abort_on_fail":true}],"steps":[' . $step . ']}';

        foreach (self::withAndWithoutScan($scenario) as $json) {
            $definition = VoltTest::fromJson($json)->toArray();

            $this->assertSame(self::scenariosText($json), self::scenariosText(VoltTest::fromJson($json)->toJson()));
            $kept = self::at($definition, 'scenarios', 0, 'steps', 0, 'thresholds');
            $this->assertIsArray($kept);
            $this->assertSame('ttfb_p99 < 300ms', $kept[0]);
            $this->assertEquals((object) ['expr' => 'failed == 0', 'abort_on_fail' => true, 'delay_abort' => '10s'], $kept[1]);
            $this->assertInstanceOf(\stdClass::class, $kept[2]);
            $this->assertSame(['delay_abort', 'abort_on_fail', 'expr'], array_keys(get_object_vars($kept[2])), 'keys are kept in the order written');
            $this->assertEquals((object) ['expr' => 'bytes_received < 2MiB'], $kept[3]);
            $this->assertSame('p95<500ms', $kept[4]);
            $this->assertEquals((object) ['expr' => 'check_rate >= 99.5%', 'abort_on_fail' => true], self::at($definition, 'scenarios', 0, 'thresholds', 1));
        }
    }

    public function testThresholdsFixtureKeepsTheDelayAbortAtEveryScope(): void
    {
        $test = VoltTest::fromJson($this->fixture('thresholds'));

        $this->assertStringContainsString('"delay_abort":"10s"', self::scenariosText($test->toJson()));
        $this->assertSame(
            ['expr' => 'p99.9 <= 2s', 'abort_on_fail' => true, 'delay_abort' => '30s'],
            self::at($test->toArray(), 'thresholds', 4)
        );
    }

    // --- top-level thresholds ---

    /**
     * @return array<string, array{string, string|array<string, mixed>}>
     */
    public static function topLevelThresholdObjects(): array
    {
        $abort = ['expr' => 'p95 < 1s', 'abort_on_fail' => true];

        return [
            'expr only' => ['{"expr":"p95 < 1s"}', 'p95 < 1s'],
            'abort_on_fail false' => ['{"expr":"p95 < 1s","abort_on_fail":false}', 'p95 < 1s'],
            'abort_on_fail true' => ['{"expr":"p95 < 1s","abort_on_fail":true}', $abort],
            'with a delay' => ['{"expr":"p95 < 1s","abort_on_fail":true,"delay_abort":"30s"}', $abort + ['delay_abort' => '30s']],
            'keys in another order' => [
                '{"delay_abort":"1m30s","abort_on_fail":true,"expr":"error_rate < 1%"}',
                ['expr' => 'error_rate < 1%', 'abort_on_fail' => true, 'delay_abort' => '1m30s'],
            ],
            'delay "0"' => ['{"expr":"p95 < 1s","abort_on_fail":true,"delay_abort":"0"}', $abort + ['delay_abort' => '0']],
            'delay "0s"' => ['{"expr":"p95 < 1s","abort_on_fail":true,"delay_abort":"0s"}', $abort + ['delay_abort' => '0s']],
            'empty delay is not set' => ['{"expr":"p95 < 1s","abort_on_fail":true,"delay_abort":""}', $abort],
            'empty delay without abort_on_fail' => ['{"expr":"p95 < 1s","delay_abort":""}', 'p95 < 1s'],
            'no spaces, kept as written' => ['{"expr":"p95<1s"}', 'p95<1s'],
            'unknown metric' => ['{"expr":"custom_metric < 5","abort_on_fail":true}', ['expr' => 'custom_metric < 5', 'abort_on_fail' => true]],
            'last expr wins' => ['{"expr":"p95 < 1s","expr":"p99 < 2s"}', 'p99 < 2s'],
            'last abort_on_fail false wins' => ['{"expr":"p95 < 1s","abort_on_fail":true,"abort_on_fail":false}', 'p95 < 1s'],
            'last abort_on_fail true wins' => ['{"expr":"p95 < 1s","abort_on_fail":false,"abort_on_fail":true}', $abort],
        ];
    }

    /**
     * @param string|array<string, mixed> $expected
     */
    #[DataProvider('topLevelThresholdObjects')]
    public function testTopLevelThresholdObjectIsRead(string $object, string|array $expected): void
    {
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","thresholds":["error_rate < 1%",' . $object . ']}';

        $test = VoltTest::fromJson($json);

        $this->assertSame(['error_rate < 1%', $expected], $test->toArray()['thresholds']);
        $this->assertSame($test->toJson(), VoltTest::fromJson($test->toJson())->toJson());
    }

    public function testObjectWithoutAbortSettingsReadsBackAsTheString(): void
    {
        $test = VoltTest::fromJson($this->definition(['thresholds' => [['expr' => 'p95 < 1s']]]));

        $this->assertSame(['p95 < 1s'], $test->toArray()['thresholds']);
        $this->assertStringContainsString('"thresholds": [
        "p95 < 1s"
    ]', $test->toJson());
    }

    /**
     * Each entry sits at thresholds[1], after a valid string.
     *
     * @return array<string, array{string, string}>
     */
    public static function badTopLevelThresholds(): array
    {
        $at = 'fromJson(): thresholds[1]';
        $keys = "; a threshold object takes expr, abort_on_fail and delay_abort";
        $notAThreshold = "{$at} must be a non-blank string such as 'p95 < 500ms' or a threshold object, got ";
        $onlyWithAbort = "{$at}.delay_abort only applies with abort_on_fail: true";

        return [
            // Strings and other entry types.
            'bad string' => ['"p95 < 500"', "{$at}: invalid threshold \"p95 < 500\": p95 is a duration and needs a unit (us, ms, s or m); did you mean \"500ms\"?"],
            'bytes_sent string' => ['"bytes_sent < 1kb"', "{$at}: bytes_sent is not measured by the 2.0 engine yet, so a threshold on it can't pass; remove it"],
            'empty string' => ['""', $notAThreshold . "''"],
            'blank string' => ['" "', $notAThreshold . "' '"],
            'number' => ['5', $notAThreshold . '5'],
            'bool' => ['true', $notAThreshold . 'true'],
            'null' => ['null', $notAThreshold . 'null'],
            'list' => ['["p95 < 1s"]', $notAThreshold . 'array'],
            // Objects.
            'unknown key' => ['{"expr":"p95 < 1s","abort":true}', "{$at} has the unknown key 'abort'{$keys}"],
            'Expr' => ['{"Expr":"p95 < 1s"}', "{$at} has the unknown key 'Expr'{$keys}"],
            'Abort_On_Fail' => ['{"expr":"p95 < 1s","Abort_On_Fail":true}', "{$at} has the unknown key 'Abort_On_Fail'{$keys}"],
            'unknown key before a bad expr' => ['{"expr":5,"x":1}', "{$at} has the unknown key 'x'{$keys}"],
            'empty object' => ['{}', "{$at}.expr is required"],
            'expr missing' => ['{"abort_on_fail":true}', "{$at}.expr is required"],
            'expr empty' => ['{"expr":""}', "{$at}.expr is required"],
            'expr blank' => ['{"expr":"  "}', "{$at}.expr is required"],
            'expr a number' => ['{"expr":5}', "{$at}.expr must be a string, got 5"],
            'expr null' => ['{"expr":null}', "{$at}.expr must be a string, got null"],
            'expr an object' => ['{"expr":{"metric":"p95"}}', "{$at}.expr must be a string, got stdClass"],
            'abort_on_fail a string' => ['{"expr":"p95 < 1s","abort_on_fail":"yes"}', "{$at}.abort_on_fail must be true or false, got 'yes'"],
            'abort_on_fail 1' => ['{"expr":"p95 < 1s","abort_on_fail":1}', "{$at}.abort_on_fail must be true or false, got 1"],
            'abort_on_fail null' => ['{"expr":"p95 < 1s","abort_on_fail":null}', "{$at}.abort_on_fail must be true or false, got null"],
            'delay_abort a number' => ['{"expr":"p95 < 1s","abort_on_fail":true,"delay_abort":1}', "{$at}.delay_abort must be a string, got 1"],
            'delay_abort null' => ['{"expr":"p95 < 1s","abort_on_fail":true,"delay_abort":null}', "{$at}.delay_abort must be a string, got null"],
            'delay without abort_on_fail' => ['{"expr":"p95 < 1s","delay_abort":"30s"}', $onlyWithAbort],
            'delay with abort_on_fail false' => ['{"expr":"p95 < 1s","abort_on_fail":false,"delay_abort":"30s"}', $onlyWithAbort],
            'delay "0" without abort_on_fail' => ['{"expr":"p95 < 1s","delay_abort":"0"}', $onlyWithAbort],
            'negative delay' => ['{"expr":"p95 < 1s","abort_on_fail":true,"delay_abort":"-1s"}', "{$at}.delay_abort must be a duration like '0s', '30s' or '5m', got '-1s'"],
            'delay without a unit' => ['{"expr":"p95 < 1s","abort_on_fail":true,"delay_abort":"30"}', "{$at}.delay_abort must be a duration like '0s', '30s' or '5m', got '30'"],
            'bad expr' => ['{"expr":"p95 < 500","abort_on_fail":true}', "{$at}.expr: invalid threshold \"p95 < 500\": p95 is a duration and needs a unit (us, ms, s or m); did you mean \"500ms\"?"],
            // Two problems: the expr is reported first, then delay_abort without abort_on_fail.
            'bad expr and delay without abort_on_fail' => ['{"expr":"p95 < 500","delay_abort":"30s"}', "{$at}.expr: invalid threshold \"p95 < 500\": p95 is a duration and needs a unit (us, ms, s or m); did you mean \"500ms\"?"],
            'negative delay without abort_on_fail' => ['{"expr":"p95 < 1s","delay_abort":"-1s"}', $onlyWithAbort],
            'bytes_received expr' => ['{"expr":"bytes_received < 2MiB"}', "{$at}.expr: bytes_received is not measured by the 2.0 engine yet, so a threshold on it can't pass; remove it"],
        ];
    }

    #[DataProvider('badTopLevelThresholds')]
    public function testBadTopLevelThresholdIsRefused(string $entry, string $message): void
    {
        $json = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","thresholds":["p95 < 1s",' . $entry . ']}';

        try {
            VoltTest::fromJson($json);
            $this->fail("fromJson() took {$entry}");
        } catch (ConfigException $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertStringNotContainsString('or a Threshold', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function nonListThresholds(): array
    {
        $message = 'fromJson(): thresholds must be a list of strings and threshold objects, got ';

        return [
            'string' => ['"p95 < 1s"', $message . "'p95 < 1s'"],
            'object' => ['{"expr":"p95 < 1s"}', $message . 'stdClass'],
            'null' => ['null', $message . 'null'],
        ];
    }

    #[DataProvider('nonListThresholds')]
    public function testThresholdsMustBeAList(string $value, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        VoltTest::fromJson('{"schema_version":"2.0","name":"T","virtual_users":1,"thresholds":' . $value . '}');
    }

    public function testFirstBadTopLevelThresholdIsReported(): void
    {
        $definition = static fn (string $a, string $b): string => '{"schema_version":"2.0","name":"T","virtual_users":1,"thresholds":[' . $a . ',' . $b . ']}';

        foreach ([
            [$definition('{"expr":"p95 < 1s","x":1}', '"p95 < 500"'), "fromJson(): thresholds[0] has the unknown key 'x'"],
            [$definition('"p95 < 500"', '{"expr":"p95 < 1s","x":1}'), 'fromJson(): thresholds[0]: invalid threshold "p95 < 500"'],
        ] as [$json, $start]) {
            try {
                VoltTest::fromJson($json);
                $this->fail('fromJson() took two bad thresholds');
            } catch (ConfigException $e) {
                $this->assertStringStartsWith($start, $e->getMessage());
            }
        }
    }

    public function testThresholdRulesAtEveryScopeRoundTrip(): void
    {
        $test = VoltTest::create('Rules')->thresholds([
            'p95 < 500ms',
            Threshold::errorRate(below: '1%')->abortOnFail(),
            Threshold::p99(below: '2s')->abortOnFail(delay: '30s'),
            Threshold::make('rps >= 50'),
        ]);
        $scenario = $test->scenario('Browse')->thresholds([
            'iterations > 10',
            Threshold::checkRate(atLeast: '99.5%')->abortOnFail(delay: Duration::seconds(10)),
            Threshold::failed(exactly: 0)->abortOnFail(),
        ]);
        $scenario->step('Home')->get('https://example.com/')->thresholds([
            Threshold::ttfb(below: '300ms')->abortOnFail(delay: '0s'),
            'p90 < 1s',
            Threshold::p95(below: '800ms'),
            Threshold::errorRate(below: '5%')->abortOnFail(),
        ]);
        $json = $test->toJson();
        $definition = $test->toArray();

        $this->assertSame(['expr' => 'error_rate < 1%', 'abort_on_fail' => true], self::at($definition, 'thresholds', 1));
        $this->assertSame(['expr' => 'p99 < 2s', 'abort_on_fail' => true, 'delay_abort' => '30s'], self::at($definition, 'thresholds', 2));
        $this->assertSame('rps >= 50', self::at($definition, 'thresholds', 3));
        $this->assertSame(['expr' => 'check_rate >= 99.5%', 'abort_on_fail' => true, 'delay_abort' => '10s'], self::at($definition, 'scenarios', 0, 'thresholds', 1));
        $this->assertSame(['expr' => 'failed == 0', 'abort_on_fail' => true], self::at($definition, 'scenarios', 0, 'thresholds', 2));
        $this->assertSame(['expr' => 'ttfb < 300ms', 'abort_on_fail' => true, 'delay_abort' => '0s'], self::at($definition, 'scenarios', 0, 'steps', 0, 'thresholds', 0));
        $this->assertSame('p95 < 800ms', self::at($definition, 'scenarios', 0, 'steps', 0, 'thresholds', 2));
        $this->assertSame(['expr' => 'error_rate < 5%', 'abort_on_fail' => true], self::at($definition, 'scenarios', 0, 'steps', 0, 'thresholds', 3));

        $this->assertSame($json, VoltTest::fromJson($json)->toJson());
    }

    public function testImportedStepIterationThresholdIsKeptTheEngineIsTheAuthority(): void
    {
        // Step::thresholds() refuses iteration metrics; fromJson() does not check imported steps, Parse in the engine does.
        try {
            VoltTest::create('T')->scenario('S')->step('A')->thresholds(['iterations > 0']);
            $this->fail('Step::thresholds() took an iteration metric');
        } catch (ConfigException $e) {
            $this->assertStringContainsString('iterations', $e->getMessage());
        }

        $step = '{"name":"A","request":{"method":"GET","url":"https://e.example/"},"thresholds":["iterations > 0",{"expr":"iteration_duration < 5s"}]}';
        foreach (self::withAndWithoutScan('{"name":"S","steps":[' . $step . ']}') as $json) {
            $definition = VoltTest::fromJson($json)->toArray();

            $this->assertSame('iterations > 0', self::at($definition, 'scenarios', 0, 'steps', 0, 'thresholds', 0));
            $this->assertSame(self::scenariosText($json), self::scenariosText(VoltTest::fromJson($json)->toJson()));
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function extractAndThresholdCaseVariantKeys(): array
    {
        $entry = static fn (string $members): string => '"extract":[{"variable_name":"v","selector":"$.a","type":"json",' . $members . '}]';

        return [
            'Pick beside pick' => [$entry('"pick":"first","Pick":"all"'), 'extract', '[{"variable_name":"v","selector":"$.a","type":"json","pick":"first","Pick":"all"}]'],
            'Pick before pick' => [$entry('"Pick":"all","pick":"first"'), 'extract', '[{"variable_name":"v","selector":"$.a","type":"json","Pick":"all","pick":"first"}]'],
        ];
    }

    /**
     * A case variant is another key, kept as written; the engine refuses it as unknown.
     */
    #[DataProvider('extractAndThresholdCaseVariantKeys')]
    public function testExtractCaseVariantKeysAreKeptAsWritten(string $members, string $key, string $expected): void
    {
        $step = '{"name":"A","request":{"method":"GET","url":"https://e.example/"},' . $members . '}';

        foreach (self::withAndWithoutScan('{"name":"S","steps":[' . $step . ']}') as $json) {
            $definition = VoltTest::fromJson($json)->toArray();

            $this->assertSame('2.0', $definition['schema_version']);
            $this->assertSame(
                $expected,
                json_encode(self::at($definition, 'scenarios', 0, 'steps', 0, $key), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
            );
            $text = VoltTest::fromJson($json)->toJson();
            $this->assertSame($text, VoltTest::fromJson($text)->toJson());
        }
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function extractAndThresholdDuplicateKeys(): array
    {
        $entry = static fn (string $members): string => '"extract":[{"variable_name":"v","selector":"$.a","type":"json",' . $members . '}]';
        $first = 'scenarios[0].steps[0].extract[0]';
        $step = 'scenarios[0].steps[0]';

        return [
            'pick twice' => [$entry('"pick":"first","pick":"all"'), $first, 'pick'],
            'escaped pick after the plain one' => [$entry('"pick":"first","pi\u0063k":"last"'), $first, 'pick'],
            'required twice' => [$entry('"required":false,"required":true'), $first, 'required'],
            'required true then false' => [$entry('"required":true,"on_fail":"record","required":false'), $first, 'required'],
            'extract twice' => [
                '"extract":[{"variable_name":"a","selector":"$.a","type":"json"},{"variable_name":"b","selector":"b","type":"header"}],"extract":[{"variable_name":"c","selector":"h1","type":"html","pick":"all"}]',
                $step,
                'extract',
            ],
            'extract twice, the last longer' => [
                '"extract":[{"variable_name":"a","selector":"$.a","type":"json"}],"extract":[{"variable_name":"b","selector":"b","type":"cookie"},{"variable_name":"c","selector":"x(\\\\d+)","type":"regex","pick":"random"}]',
                $step,
                'extract',
            ],
            'thresholds twice' => ['"thresholds":["p95 < 300ms",{"expr":"failed == 0","abort_on_fail":true}],"thresholds":["p99 < 1s"]', $step, 'thresholds'],
            'thresholds twice, the last longer' => [
                '"thresholds":["p95 < 300ms"],"thresholds":[{"expr":"failed == 0","abort_on_fail":true,"delay_abort":"10s"},"p99 < 1s"]',
                $step,
                'thresholds',
            ],
            'thresholds twice, the first with a body' => ['"thresholds":[{"expr":"p95 < 1s","body_json":{"a":1.50}}],"thresholds":["p99 < 1s"]', $step, 'thresholds'],
            'extract twice, the first with a body' => [
                '"extract":[{"variable_name":"a","selector":"$.a","type":"json","body_json":{"a":1.50}}],"extract":[{"variable_name":"b","selector":"b","type":"header"}]',
                $step,
                'extract',
            ],
            'threshold object keys twice' => [
                '"thresholds":[{"expr":"p95 < 300ms","abort_on_fail":false,"expr":"p99 < 1s","abort_on_fail":true}]',
                'scenarios[0].steps[0].thresholds[0]',
                'expr',
            ],
        ];
    }

    #[DataProvider('extractAndThresholdDuplicateKeys')]
    public function testExtractAndThresholdDuplicateKeysAreRefused(string $members, string $path, string $key): void
    {
        $step = '{"name":"A","request":{"method":"GET","url":"https://e.example/"},' . $members . '}';

        foreach (self::scenarioTexts('{"name":"S","steps":[' . $step . ']}') as $json) {
            try {
                VoltTest::fromJson($json);
                $this->fail("a repeated {$key} was read");
            } catch (ConfigException $e) {
                $this->assertSame("fromJson(): the key '{$key}' appears more than once in {$path}; keep one", $e->getMessage());
            }
        }
    }

    /**
     * A test whose one step uses every extractor method and option, with scenario and step thresholds.
     */
    private static function everyExtractorTest(): VoltTest
    {
        $test = VoltTest::create('Extractors')->target('https://shop.example.com');
        $scenario = $test->scenario('Shop')->thresholds(['p95 < 800ms', 'iterations > 10']);
        $step = $scenario->step('Everything')->get('/products')
            ->extractJson('token', 'data.token')
            ->extractJson('json_first', 'items[*].id', pick: Pick::First)
            ->extractJson('json_last', 'items[*].id', pick: Pick::Last)
            ->extractJson('json_random', 'items[*].id', pick: Pick::Random)
            ->extractJson('json_all', '[*].id', pick: Pick::All)
            ->extractJson('json_picked', 'items[*].sku', pick: Pick::Random, required: true, onFail: OnFail::Record)
            ->extractRegex('csrf', 'name="_token" value="([^"]+)"')
            ->extractRegex('regex_first', 'data-id="(\d+)"', pick: Pick::First)
            ->extractRegex('regex_last', 'data-id="(\d+)"', pick: Pick::Last)
            ->extractRegex('regex_random', 'data-id="(\d+)"', pick: Pick::Random)
            ->extractRegex('regex_all', 'data-id="(\d+)"', pick: Pick::All)
            ->extractHtml('title', 'h1')
            ->extractHtml('html_value', 'input[name=_token]', 'value')
            ->extractHtml('html_first', 'a.product', attribute: 'href', pick: Pick::First)
            ->extractHtml('html_last', 'a.product', pick: Pick::Last)
            ->extractHtml('html_random', 'a.product', attribute: 'href', pick: Pick::Random)
            ->extractHtml('html_all', 'li.tag', pick: Pick::All)
            ->extractHtml('html_text_first', 'p.price', pick: Pick::First)
            ->extractHtml('html_attr_required', 'meta[name=csrf]', 'content', required: true)
            ->extractHtml('html_attr_record', 'form', 'action', required: true, onFail: OnFail::Record)
            ->extractHeader('request_id', 'X-Request-Id')
            ->extractCookie('session', 'session_id')
            ->thresholds(['p95 < 300ms', 'check_rate > 99.5%', 'ttfb_p99 < 200ms']);
        $selectors = ['json' => 'data.id', 'regex' => 'order-(\d+)', 'html' => 'span.order', 'header' => 'Location', 'cookie' => 'XSRF-TOKEN'];
        foreach ($selectors as $type => $selector) {
            foreach ([null, OnFail::Abort, OnFail::Fail, OnFail::Record] as $onFail) {
                $variable = $type . '_required_' . ($onFail === null ? 'default' : $onFail->value);
                match ($type) {
                    'json' => $step->extractJson($variable, $selector, required: true, onFail: $onFail),
                    'regex' => $step->extractRegex($variable, $selector, required: true, onFail: $onFail),
                    'html' => $step->extractHtml($variable, $selector, required: true, onFail: $onFail),
                    'header' => $step->extractHeader($variable, $selector, required: true, onFail: $onFail),
                    'cookie' => $step->extractCookie($variable, $selector, required: true, onFail: $onFail),
                };
            }
        }

        return $test;
    }

    /**
     * The definition text with $scenario as its only scenario, and the same with a sibling step whose check
     * number makes fromJson() run the scanner over the whole text.
     *
     * @return list<string>
     */
    private static function withAndWithoutScan(string $scenario): array
    {
        $texts = self::scenarioTexts($scenario);
        self::assertSame('1.50', self::rawAt(VoltTest::fromJson($texts[1])->toArray(), 'scenarios', 0, 'steps', 1, 'checks', 0, 'equals'));

        return $texts;
    }

    /**
     * withAndWithoutScan() without reading the texts, for a scenario that fromJson() refuses.
     *
     * @return list<string>
     */
    private static function scenarioTexts(string $scenario): array
    {
        $head = '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","scenarios":[';
        $scanned = '{"name":"B","checks":[{"type":"json","selector":"$.v","equals":1.50}]}';
        self::assertSame(']}', substr($scenario, -2), 'the scenario must end with its steps list');
        $withScan = substr($scenario, 0, -2) . ',' . $scanned . ']}';

        return [$head . $scenario . ']}', $head . $withScan . ']}'];
    }

    // --- helpers ---

    /**
     * The value at $path in a tree of arrays and stdClass objects.
     */
    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if ($value instanceof \stdClass) {
                $value = get_object_vars($value)[(string) $key] ?? null;
            } elseif (is_array($value)) {
                $value = $value[$key] ?? null;
            } else {
                self::fail('no value at ' . implode('.', $path));
            }
        }

        return $value;
    }

    /**
     * The RawJson text at $path.
     */
    private static function rawAt(mixed $value, string|int ...$path): string
    {
        $raw = self::at($value, ...$path);
        self::assertInstanceOf(RawJson::class, $raw);

        return $raw->json;
    }

    /**
     * What run() writes to the engine for $test.
     */
    private function runPayload(VoltTest $test): string
    {
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);
        $test->run();

        return $processManager->getWrittenInput();
    }

    /**
     * A definition text with $http, written as given, under the top-level $key.
     */
    /**
     * A definition text with the top-level load $load and the extra top-level members $extra
     * (each starting with a comma), written as given.
     */
    private function loadDefinition(string $load, string $extra = '', string $key = 'load'): string
    {
        return '{"schema_version":"2.0","name":"T","' . $key . '":' . $load . $extra
            . ',"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}';
    }

    private function httpDefinition(string $http, string $key = 'http'): string
    {
        return '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","' . $key . '":' . $http
            . ',"scenarios":[{"name":"S","steps":[{"name":"A","request":{"method":"GET","url":"https://e.example/"}}]}]}';
    }

    /**
     * A definition text with one scenario whose only step is $step, written as given.
     */
    private function definitionText(string $step): string
    {
        return '{"schema_version":"2.0","name":"T","virtual_users":1,"duration":"30s","scenarios":[{"name":"S","steps":[' . $step . ']}]}';
    }

    /**
     * A definition text whose only step has the check objects $checks, written as given.
     */
    private function checksDefinition(string $checks): string
    {
        return $this->definitionText('{"name":"A","request":{"method":"GET","url":"https://e.example/"},"checks":[' . $checks . ']}');
    }

    /**
     * A definition text whose only step posts $body as body_json, written as given.
     */
    private function bodyDefinition(string $body): string
    {
        return $this->definitionText('{"name":"A","request":{"method":"POST","url":"https://e.example/","body_type":"json","body_json":' . $body . '}}');
    }

    private function fixture(string $name): string
    {
        $json = file_get_contents(self::FIXTURES . '/' . $name . '.json');
        $this->assertIsString($json);

        return $json;
    }

    /**
     * A minimal valid definition with $fields merged in; arrays with string keys become JSON objects.
     *
     * @param array<string, mixed> $fields
     */
    private function definition(array $fields): string
    {
        return json_encode(
            array_merge(['schema_version' => '2.0', 'name' => 'T', 'virtual_users' => 1, 'duration' => '30s'], $fields),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * The value text of the top-level "scenarios" member, with whitespace outside strings removed.
     * A byte scan, so {} vs [], number literals, key order and dropped keys all show.
     */
    private static function scenariosText(string $json): string
    {
        $len = strlen($json);
        $depth = 0;
        $inString = false;
        $stringStart = 0;
        $valueStart = null;
        for ($i = 0; $i < $len; $i++) {
            $c = $json[$i];
            if ($inString) {
                if ($c === '\\') {
                    $i++;
                } elseif ($c === '"') {
                    $inString = false;
                    if ($depth === 1 && $valueStart === null) {
                        $j = $i + 1;
                        while ($j < $len && ctype_space($json[$j])) {
                            $j++;
                        }
                        if ($j < $len && $json[$j] === ':' && json_decode(substr($json, $stringStart, $i - $stringStart + 1)) === 'scenarios') {
                            $valueStart = $j + 1;
                            $i = $j;
                        }
                    }
                }

                continue;
            }
            if ($c === '"') {
                $inString = true;
                $stringStart = $i;
            } elseif ($c === '{' || $c === '[') {
                $depth++;
            } elseif ($c === '}' || $c === ']') {
                if ($depth === 1 && $valueStart !== null) {
                    return self::stripWhitespace(substr($json, $valueStart, $i - $valueStart));
                }
                $depth--;
            } elseif ($c === ',' && $depth === 1 && $valueStart !== null) {
                return self::stripWhitespace(substr($json, $valueStart, $i - $valueStart));
            }
        }

        return '';
    }

    /**
     * $json with every string token rewritten as its decoded value re-encoded, so only escapes
     * differ from the original; numbers, keys' order and structure are left byte for byte.
     */
    private static function decodedStrings(string $json): string
    {
        return (string) preg_replace_callback(
            '/"(?:[^"\\\\]++|\\\\.)*+"/s',
            static fn (array $m): string => json_encode(
                json_decode($m[0], false, 512, JSON_THROW_ON_ERROR),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ),
            $json
        );
    }

    private static function replaceOnce(string $text, string $from, string $to): string
    {
        $out = str_replace($from, $to, $text, $count);
        self::assertSame(1, $count, "{$from} is not in the text once");

        return $out;
    }

    private static function stripWhitespace(string $json): string
    {
        $out = '';
        $inString = false;
        $len = strlen($json);
        for ($i = 0; $i < $len; $i++) {
            $c = $json[$i];
            if ($inString) {
                $out .= $c;
                if ($c === '\\') {
                    $out .= $json[++$i];
                } elseif ($c === '"') {
                    $inString = false;
                }
            } elseif ($c === '"') {
                $inString = true;
                $out .= $c;
            } elseif (! ctype_space($c)) {
                $out .= $c;
            }
        }

        return $out;
    }

    /**
     * The document re-encoded without white space, keys in the order they were written.
     */
    private static function compact(string $json): string
    {
        return json_encode(json_decode($json, false, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The top level without scenarios and zero values, keys sorted, as JSON text.
     */
    private static function normalisedTopLevel(string $json): string
    {
        $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $decoded);
        $fields = get_object_vars($decoded);
        unset($fields['scenarios']);
        $fields = array_filter(
            $fields,
            static fn (mixed $value, string $key): bool => $value !== '' && $value !== false && $value !== []
                && ! ($key === 'virtual_users' && $value === 0),
            ARRAY_FILTER_USE_BOTH
        );

        return json_encode(self::sortKeys((object) $fields), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $fields = get_object_vars($value);
            ksort($fields, SORT_STRING);

            return (object) array_map(self::sortKeys(...), $fields);
        }
        if (is_array($value)) {
            return array_map(self::sortKeys(...), $value);
        }

        return $value;
    }
}
