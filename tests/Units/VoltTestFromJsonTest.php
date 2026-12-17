<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\TestableProcessManager;
use VoltTest\VoltTest;

class VoltTestFromJsonTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/files/contract-v0.10.0';

    // Contract v0.10.0 testdata/v2/valid fixtures that fromJson() reads and writes back unchanged.
    private const ROUND_TRIP = [
        'body_form', 'body_form_empty', 'cloud_body_base64', 'cloud_env_literal', 'cloud_multipart_content',
        'cloud_multipart_fields', 'cloud_multipart_path', 'load_lifecycle', 'minimal', 'multipart',
        'once_per_vu', 'run_once', 'scenario_load', 'setup_teardown', 'staged', 'stages_empty_constant',
        'templated_base', 'think_time_range',
    ];

    // The rest, with the key the refusal must name.
    private const REFUSED = [
        'body_json' => 'scenarios[0].steps[0].request.body_json',
        'checks' => 'scenarios[0].steps[3].checks[3].equals',
        'cookies_vars' => "'cookies'",
        'dynamic_steps' => "'vars'",
        'full' => "'region_config'",
        'http_tier2' => "'http'",
        'http_tls' => "'http'",
        'http_tls_zero' => "'http'",
        'load_rate' => "'load'",
        'load_ramping_rate' => "'load'",
        'scenario_load_only' => 'virtual_users',
        'thresholds' => 'thresholds[4]',
    ];

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- contract fixtures ---

    public function testEveryFixtureIsPinned(): void
    {
        $files = array_map(static fn (string $f): string => basename($f, '.json'), glob(self::FIXTURES . '/*.json') ?: []);
        sort($files);
        $pinned = [...self::ROUND_TRIP, ...array_keys(self::REFUSED)];
        sort($pinned);

        $this->assertCount(30, $files);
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

        $this->assertContains($fixture, self::ROUND_TRIP, "{$fixture}.json is not pinned");
        $out = VoltTest::fromJson($json)->toJson();

        $this->assertStringStartsWith('[{', self::scenariosText($json), 'scenarios not found in the input');
        $this->assertSame(self::scenariosText($json), self::scenariosText($out), 'scenarios bytes changed');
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
        $processManager->setMockOutput("Success Rate: 100.00%\n");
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
            'stage with an extra key' => [
                ['virtual_users' => 0, 'duration' => '', 'stages' => [['duration' => '1m', 'target' => 5, 'rate' => 1]]],
                'stages[0].rate',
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
            'http_debug not a bool' => [['http_debug' => 'yes'], 'http_debug'],
            'description not a string' => [['description' => 1], 'description'],
            'target extra key' => [['target' => ['host' => 'x']], 'target.host'],
            'target not an object' => [['target' => 'https://example.com'], 'target'],
            'bad base_url' => [['target' => ['base_url' => 'ftp://x']], 'target.base_url'],
            'bad status' => [['expected_statuses' => [200, 99]], 'expected_statuses[1]'],
            'blank threshold' => [['thresholds' => ['p95 < 1s', '']], 'thresholds[1]'],
            'object threshold' => [['thresholds' => [['expr' => 'p95 < 1s']]], 'thresholds[0]'],
            'scenario not an object' => [['scenarios' => ['S']], 'scenarios[0]'],
            'scenario without name' => [['scenarios' => [['steps' => []]]], 'scenarios[0].name'],
            'float in a scenario' => [['scenarios' => [['name' => 'S', 'x' => [1, 2.5]]]], 'scenarios[0].x[1]'],
            'deep body_json' => [['scenarios' => [['name' => 'S', 'a' => ['b' => ['body_json' => []]]]]], 'scenarios[0].a.b.body_json'],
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
