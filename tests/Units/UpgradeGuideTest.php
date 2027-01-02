<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SavedEnv;
use VoltTest\Cloud\CloudClient;
use VoltTest\Cloud\CloudRun;
use VoltTest\Data\Csv;
use VoltTest\Engine;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Platform;
use VoltTest\Result\Progress;
use VoltTest\Result\Result;
use VoltTest\Scenario;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * Holds UPGRADE.md to the code: every 1.x method has a row, every 2.0 replacement builds what the
 * row promises, and the examples build. The wording around the code is free to change.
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

    private SavedEnv $env;

    /**
     * run() and dispatch() stop at an engine that is not there, so no test here starts or downloads one.
     */
    protected function setUp(): void
    {
        $this->env = new SavedEnv();
        $this->env->set('VOLTTEST_BINARY', __DIR__ . '/no-engine');
    }

    protected function tearDown(): void
    {
        $this->env->restore();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    /**
     * @param string $method the 1.x name, up to its opening bracket
     */
    #[DataProvider('oldMethods')]
    public function testEveryOldMethodHasARow(string $table, string $method): void
    {
        $named = array_filter(
            self::rows($table),
            static fn (array $cells): bool => preg_match('/(?<!\w)' . preg_quote($method, '/') . '/', $cells[0]) === 1
        );

        $this->assertNotSame([], $named, "No row under \"{$table}\" has {$method} in its 1.x cell");
    }

    #[DataProvider('replacements')]
    public function testRowGivesTheReplacement(string $table, string $old, string $new, \Closure $build, mixed $expected): void
    {
        $this->assertTrue(self::hasRow($table, $old, $new), "No row under \"{$table}\" turns {$old} into {$new}");
    }

    /**
     * @param \Closure(): array<string, mixed> $build
     * @param array<string, mixed> $expected the part of the definition that matters for the row
     */
    #[DataProvider('replacements')]
    public function testReplacementBuildsWhatTheRowPromises(string $table, string $old, string $new, \Closure $build, array $expected): void
    {
        // As the engine reads it, so an object such as headers is an array here.
        $definition = json_decode((string) json_encode($build()), true);

        $this->assertIsArray($definition);
        $this->assertSame(array_replace_recursive($definition, $expected), $definition);
    }

    #[DataProvider('rowsWithoutADefinition')]
    public function testRowWithoutADefinitionSaysWhy(string $table, string $old, string $new): void
    {
        $this->assertTrue(self::hasRow($table, $old, $new), "No row under \"{$table}\" says \"{$new}\" for {$old}");
    }

    #[DataProvider('tablesOfNewNames')]
    public function testEveryRowHasACase(string $table): void
    {
        $cases = array_filter(
            [...self::replacements(), ...self::rowsWithoutADefinition()],
            static fn (array $case): bool => $case[0] === $table
        );

        $rows = self::rows($table);
        $this->assertNotSame([], $rows);
        foreach ($rows as $cells) {
            $covered = array_filter($cases, static fn (array $case): bool => self::isRow($cells, $case[1], $case[2]));
            $this->assertNotSame([], $covered, "Add a case for this row of \"{$table}\": " . implode(' | ', $cells));
        }
    }

    public function testRunTakesTheArgumentsOfItsRows(): void
    {
        $test = self::test();
        $test->scenario('Buyer')->step('Home')->get('/');

        self::assertStopsAtTheEngine(static fn (): Result => $test->run());
        self::assertStopsAtTheEngine(static fn (): Result => $test->run(static fn (Progress $p): null => null));
        self::assertStopsAtTheEngine(static fn (): Result => $test->run(printResult: false));
    }

    public function testOldTestStopsWithTheQuotedErrors(): void
    {
        // Without a class scope, as in a script.
        // @phpstan-ignore new.privateConstructor, arguments.count
        $create = \Closure::bind(static fn (): VoltTest => new VoltTest('x'), null, null);
        $this->assertInstanceOf(\Closure::class, $create);

        $this->assertStringContainsString("```\n" . self::errorOf($create) . "\n```", self::opening());
        // @phpstan-ignore method.notFound
        $oldName = self::errorOf(static fn (): mixed => self::test()->setVirtualUsers(10));
        $this->assertStringContainsString("`{$oldName}`", self::opening());
        $oldBody = self::errorOf(static fn (): mixed => self::scenario()->step('Login')->post('/login', '{"id": 7}'));
        $this->assertStringContainsString("`post(\$url, \$body)` gives `{$oldBody}`", self::opening());
    }

    public function testOldArgumentsGiveATypeErrorAsTheOpeningSays(): void
    {
        $this->assertStringContainsString("`run(true)` and `scenario('Buyer', 'Buys a lamp')` give a `TypeError`", self::opening());

        $calls = [
            // @phpstan-ignore argument.type
            static fn (): mixed => self::test()->run(true),
            // @phpstan-ignore argument.type
            static fn (): mixed => self::test()->scenario('Buyer', 'Buys a lamp'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('No error');
            } catch (\TypeError $e) {
                $this->assertStringContainsString('must be of type', $e->getMessage());
            }
        }
    }

    public function testCatchForAGoneExceptionNeverMatches(): void
    {
        foreach (['InvalidJsonPathException', 'InvalidRegexException'] as $gone) {
            $this->assertTrue(self::hasRow('## Old habits that give no error', "`catch ({$gone} \$e)`", '`catch (VoltTestException $e)`'), $gone);
            $this->assertFileDoesNotExist(self::path("src/Exceptions/{$gone}.php"));
        }
        foreach ([ConfigException::class, EngineException::class] as $thrown) {
            $this->assertTrue((new \ReflectionClass($thrown))->isSubclassOf(VoltTestException::class), $thrown);
        }
    }

    public function testInstanceofAnOldClassIsNeverTrue(): void
    {
        $this->assertTrue(self::hasRow('## Old habits that give no error', '`$result instanceof TestResult`', '`$result->passed()`'));
        $this->assertTrue(self::hasRow('## Old habits that give no error', '`$scenario instanceof Scenario`', '`ScenarioBuilder`'));

        $this->assertFileDoesNotExist(self::path('src/TestResult.php'));
        $this->assertNotContains(Scenario::class, (array) class_parents(self::scenario()));
    }

    public function testOwnContentTypeWinsOverTheOneOfTheBody(): void
    {
        $this->assertStringContainsString('Keep any other value, such as `application/vnd.api+json`', self::section('### Step'));

        $own = ['Content-Type', 'application/vnd.api+json'];
        $steps = [
            self::step()->post('/orders')->header(...$own)->json('{}'),
            self::step()->post('/orders')->json('{}')->header(...$own),
            self::step()->post('/orders')->form(['q' => 'lamp'])->header(...$own),
            self::step()->post('/orders')->body('q', contentType: 'text/plain')->header(...$own),
        ];
        foreach ($steps as $step) {
            /** @var array{request: array{headers: array<string, string>}} $definition */
            $definition = json_decode((string) json_encode($step->toArray()), true);
            $this->assertSame(['Content-Type' => 'application/vnd.api+json'], $definition['request']['headers']);
        }
    }

    public function testExtractorWithoutRequiredLetsTheRequestPass(): void
    {
        $this->assertTrue(self::hasRow('## Old habits that give no error', 'an extractor without `required: true`', 'lets the request pass'));

        /** @var array{extract: list<array{required?: bool}>} $definition */
        $definition = self::step()->get('/orders')->extractJson('token', 'data.token')->toArray();

        $this->assertFalse($definition['extract'][0]['required'] ?? false);
    }

    public function testCookiesAreSentUnlessTurnedOff(): void
    {
        $this->assertTrue(self::hasRow('## Old habits that give no error', 'a scenario without `->autoHandleCookies()`', '`->cookies(false)`'));

        $this->assertNotFalse(self::scenario()->toArray()['auto_handle_cookies'] ?? null);
        $this->assertFalse(self::scenario()->cookies(false)->toArray()['auto_handle_cookies'] ?? null);
    }

    public function testLimitOnTheWaitForTheAnswerBuilds(): void
    {
        $this->assertStringContainsString("`\$test->thresholds(['ttfb_p95 < 200ms'])`", self::section('### Response times'));

        $definition = self::test()->thresholds(['ttfb_p95 < 200ms'])->toArray();

        $this->assertSame(['ttfb_p95 < 200ms', 'failed < 1'], $definition['thresholds'] ?? null);
    }

    #[DataProvider('guides')]
    public function testHostOfAnEnvValueCanShow(string $file, string $heading): void
    {
        $this->assertStringContainsString('except the host of an address', self::section($heading, $file));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function guides(): array
    {
        return [
            'upgrade guide' => ['UPGRADE.md', '### What run() prints'],
            'guide' => ['docs/guide.md', '## What run() prints'],
        ];
    }

    public function testClassesTheGuideCallsFinalAreFinal(): void
    {
        $this->assertStringContainsString('`VoltTest`, `Step` and `Platform` are `final`', self::section('## New names'));
        foreach ([VoltTest::class, Step::class, Platform::class] as $class) {
            $this->assertTrue((new \ReflectionClass($class))->isFinal(), $class);
        }
    }

    public function testOldIdleTimeoutArgumentIsIgnored(): void
    {
        $this->assertTrue(self::hasRow('## Old habits that give no error', "->target(\$url, '60s')", "->target(\$url)->http(idleTimeout: '60s')"));

        // @phpstan-ignore arguments.count
        $definition = self::test()->target('https://shop.example.com', '60s')->toArray();

        $this->assertSame(['url' => 'https://shop.example.com', 'base_url' => 'https://shop.example.com'], $definition['target']);
    }

    #[DataProvider('refusedTargets')]
    public function testTargetIsRefusedAsItsRowSays(string $url): void
    {
        $this->assertTrue(self::hasRow('### Test', '->target($url)', 'a query string or a `#fragment` is refused'));

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('must not contain a query string or fragment');
        VoltTest::create('Shop')->target($url);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedTargets(): array
    {
        return ['query string' => ['https://shop.example.com/?lang=en'], 'fragment' => ['https://shop.example.com/#top']];
    }

    public function testOldNumericDescriptionIsAWeight(): void
    {
        $this->assertTrue(self::hasRow('## Old habits that give no error', "->scenario('Buyer', '12')", "->scenario('Buyer', description: '12')"));

        // @phpstan-ignore argument.type
        $this->assertSame(12, self::test()->scenario('Buyer', '12')->getWeight());
        $this->assertNull(self::test()->scenario('Buyer', description: '12')->getWeight());
    }

    public function testCloudAloneStartsNothing(): void
    {
        $this->assertStringContainsString(
            "If you call `cloud()`, don't keep what it returns, and then call `run()`, you get a `ConfigException`.",
            self::section('## Cloud runs')
        );

        $test = self::test();
        $test->scenario('Buyer')->step('Home')->get('/');
        $test->cloud('vt_...');

        try {
            $test->run();
            $this->fail('run() started a run');
        } catch (ConfigException $e) {
            $this->assertStringStartsWith('cloud() was called, but no cloud run was started', $e->getMessage());
        }
        $client = $test->cloud('vt_...');
        $this->assertInstanceOf(CloudClient::class, $client);

        // The engine makes every request to the cloud, so nothing is sent before a call that needs it.
        self::assertStopsAtTheEngine(static fn (): CloudRun => $client->dispatch());
    }

    public function testCloudNamesExist(): void
    {
        foreach (['id', 'testId'] as $property) {
            $this->assertTrue(property_exists(CloudRun::class, $property), $property);
        }
        foreach (['dashboardUrl', 'status', 'wait', 'result'] as $method) {
            $this->assertTrue(method_exists(CloudRun::class, $method), $method);
        }

        $test = self::test();
        $test->scenario('Buyer')->step('Home')->get('/');
        $key = getenv('VOLTTEST_API_KEY');
        putenv('VOLTTEST_API_KEY=vt_...');

        try {
            self::assertStopsAtTheEngine(static fn (): CloudRun => $test->cloud()->dispatch());
            self::assertStopsAtTheEngine(static fn (): CloudRun => $test->cloud(regions: ['us-east-1' => 60, 'eu-west-1' => 40])->dispatch());
        } finally {
            putenv($key === false ? 'VOLTTEST_API_KEY' : "VOLTTEST_API_KEY={$key}");
        }
    }

    public function testCloudWaitTakesTheArgumentTheGuideNames(): void
    {
        $this->assertStringContainsString('`wait(printResult: false)`', self::section('## Cloud runs'));
        $names = array_map(
            static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
            (new \ReflectionMethod(CloudRun::class, 'wait'))->getParameters()
        );
        $this->assertSame(['timeout', 'printResult'], $names);
    }

    public function testEveryPhpBlockParses(): void
    {
        preg_match_all('/^```php\n(.*?)^```$/ms', self::file('UPGRADE.md'), $blocks);

        foreach ($blocks[1] as $code) {
            try {
                $this->assertNotSame([], token_get_all(str_starts_with($code, '<?php') ? $code : "<?php\n" . $code, TOKEN_PARSE));
            } catch (\ParseError $e) {
                $this->fail("{$e->getMessage()} on line {$e->getLine()} of:\n{$code}");
            }
        }
    }

    public function testNewExampleBuilds(): void
    {
        preg_match_all('/^```php\n(<\?php\n.*?)^```$/ms', self::section('## The same test in 1.x and 2.0'), $examples);
        $this->assertCount(2, $examples[1], 'The section has two whole files: 1.x, then 2.0');
        // Three rows don't last a 10 s test in the mode "unique".
        $this->assertStringContainsString("new DataSourceConfiguration('users.csv', 'sequential', true)", $examples[1][0]);
        $example = $examples[1][1];
        $run = strpos($example, '$result = $test->run();');
        $this->assertNotFalse($run, 'The 2.0 example has no line "$result = $test->run();"');
        $build = substr($example, 0, $run);
        // It is included below, so nothing in it may start an engine or end PHP.
        $this->assertDoesNotMatchRegularExpression('/->(run|dispatch)\(|\bexit\b/', $build);

        $dir = sys_get_temp_dir() . '/volt-test-guide-' . bin2hex(random_bytes(6));
        $files = [
            'vendor/autoload.php' => '<?php',
            'users.csv' => "email,password\nann@example.com,secret1\n",
            'example.php' => $build . 'return $test;',
        ];
        $cwd = (string) getcwd();
        mkdir($dir . '/vendor', recursive: true);

        try {
            foreach ($files as $name => $content) {
                file_put_contents("{$dir}/{$name}", $content);
            }
            $test = include $dir . '/example.php';
            $this->assertInstanceOf(VoltTest::class, $test);

            /** @var array{http?: array{follow_redirects?: bool}, scenarios: list<array{data_config?: array{mode?: string}, steps: list<array{extract?: list<array{required?: bool}>}>}>} $definition */
            $definition = $test->toArray();
            $this->assertFalse($definition['http']['follow_redirects'] ?? null);
            $this->assertTrue($definition['scenarios'][0]['steps'][0]['extract'][0]['required'] ?? null);
            $this->assertSame('sequential', $definition['scenarios'][0]['data_config']['mode'] ?? null);

            // run() reads users.csv from the current directory.
            chdir($dir);
            self::assertStopsAtTheEngine(static fn (): Result => $test->run());
        } finally {
            chdir($cwd);
            array_map(static fn (string $name): bool => @unlink("{$dir}/{$name}"), array_keys($files));
            @rmdir($dir . '/vendor');
            @rmdir($dir);
        }
    }

    /**
     * Only what would mislead a reader when it's wrong, as short as it can be.
     */
    #[DataProvider('facts')]
    public function testSectionStatesTheFact(string $heading, string $fact): void
    {
        $this->assertStringContainsString($fact, self::section($heading));
    }

    public function testFailedRequestSectionHasBothStatusRanges(): void
    {
        $this->assertMatchesRegularExpression(
            '/200 to 399.*1\.x.*200 to 499/s',
            self::section('### One failed request makes the result Failed')
        );
    }

    public function testAddedErrorLimitIsTheOneTheSdkAdds(): void
    {
        $thresholds = self::test()->toArray()['thresholds'] ?? null;

        $this->assertIsArray($thresholds);
        $this->assertCount(1, $thresholds);
        preg_match_all('/`(failed < \d+)`/', self::section('### One failed request makes the result Failed'), $quoted);
        $this->assertSame([$thresholds[0]], array_unique($quoted[1]));
    }

    public function testEngineLookupOrder(): void
    {
        preg_match_all('/^\d\. (.+)$/m', self::section('### The engine'), $places);
        $variable = (new \ReflectionClassConstant(Engine::class, 'BINARY_ENV'))->getValue();

        $this->assertIsString($variable);
        $this->assertCount(3, $places[1]);
        $this->assertStringContainsString("`{$variable}`", $places[1][0]);
        $this->assertStringContainsString('on `PATH`', $places[1][1]);
        $this->assertStringStartsWith('`vendor/bin`', $places[1][2]);
        // Also when Composer's bin-dir is another directory.
        $this->assertSame('bin', basename(dirname(Platform::getBinaryPath())));
    }

    public function testRequirementsAreThoseOfComposerJson(): void
    {
        /** @var array{require: array<string, string>} $composer */
        $composer = json_decode(self::file('composer.json'), true);
        $php = 'PHP ' . ltrim($composer['require']['php'], '^');
        $readme = self::section('## Requirements', 'README.md');

        $this->assertStringContainsString($php, self::opening());
        $this->assertStringContainsString($php, $readme);

        preg_match_all('/\bext-\w+/', (string) preg_replace('/^.*\boptional\b.*$/m', '', $readme), $listed);
        $this->assertEqualsCanonicalizing(preg_grep('/^ext-/', array_keys($composer['require'])), $listed[0]);

        $packages = array_filter(array_keys($composer['require']), static fn (string $name): bool => str_contains($name, '/'));
        $this->assertNotSame([], $packages);
        foreach ($packages as $package) {
            $this->assertStringContainsString("the package `{$package}`", self::opening());
            $this->assertStringContainsString("the package `{$package}`", self::section('### The engine'));
        }
    }

    public function testLinksPointAtHeadingsThatExist(): void
    {
        preg_match_all('/\]\((?!https?:)([^)#]*)(?:#([^)]+))?\)/', self::prose('UPGRADE.md'), $links, PREG_SET_ORDER);
        $this->assertNotSame([], $links);

        foreach ($links as $link) {
            $file = $link[1] === '' ? 'UPGRADE.md' : $link[1];
            $this->assertFileExists(self::path($file));
            if (isset($link[2])) {
                $this->assertContains($link[2], self::anchors($file), "{$file} has no heading for #{$link[2]}");
            }
        }
    }

    /**
     * The public methods of the 1.x classes, by the table their row is in. Left out is what only the
     * SDK called: the constructors of Step, TestResult and CloudRun, and DataSourceConfiguration's
     * toArray() and validate().
     *
     * @return array<string, array{string, string}>
     */
    public static function oldMethods(): array
    {
        $classes = [
            'VoltTest' => [
                '### Test' => [
                    'new VoltTest', 'setName', 'setDescription', 'target', 'setIdleTimeout', 'setTarget', 'setHttpTimeout',
                    'setHttpDebug', 'scenario', 'run',
                ],
                '### Load' => ['setVirtualUsers', 'setDuration', 'setRampUp', 'stage', 'hasStages'],
                '## Cloud runs' => ['cloud', 'regions', 'setCloudTimeout', 'setOnConflictPrompt'],
            ],
            'Scenario' => [
                '### Scenario' => [
                    'new Scenario', 'step', 'setWeight', 'setThinkTime', 'getWeight', 'autoHandleCookies',
                    'setDataSourceConfiguration', 'toArray',
                ],
            ],
            'DataSourceConfiguration' => [
                '### Scenario' => ['new DataSourceConfiguration'],
            ],
            'Step' => [
                '### Step' => [
                    'get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'header', 'validateStatus', 'extractFromJson',
                    'extractFromHeader', 'extractFromCookie', 'extractFromRegex', 'extractFromHtml', 'setThinkTime',
                    'toArray',
                ],
            ],
            'TestResult' => [
                self::SECTION => [
                    'getDuration', 'getTotalRequests', 'getSuccessRate', 'getRequestsPerSecond', 'getSuccessRequests',
                    'getFailedRequests', 'getMinResponseTime', 'getMaxResponseTime', 'getAvgResponseTime', 'getMedianResponseTime',
                    'getP95ResponseTime', 'getP99ResponseTime', 'getRawOutput', 'getAllMetrics',
                ],
            ],
            'CloudRun' => [
                '## Cloud runs' => ['getRunId', 'getTestId', 'getStatus', 'getDashboardUrl', 'isSuccessful'],
            ],
        ];

        $cases = [];
        foreach ($classes as $class => $tables) {
            foreach ($tables as $table => $methods) {
                foreach ($methods as $method) {
                    $cases["{$class}: {$method}()"] = [$table, $method . '('];
                }
            }
        }

        return $cases;
    }

    /**
     * The table, code of its 1.x cell, code of its 2.0 cell, that code run, and the part of the
     * definition it must give. A row that says "no change" is run as its 1.x cell has it.
     *
     * @return array<string, array{string, string, string, \Closure(): array<string, mixed>, array<string, mixed>}>
     */
    public static function replacements(): array
    {
        $url = 'https://shop.example.com/orders';
        $body = '{"id": 7}';
        $extract = static fn (string $type, string $variable, string $selector, string ...$more): array => [
            'extract' => [['variable_name' => $variable, 'selector' => $selector, 'type' => $type, 'required' => true] + $more],
        ];
        $request = static fn (string $method, string $url): array => ['request' => ['method' => $method, 'url' => $url]];
        $json = static fn (string $method): array => [
            'request' => ['method' => $method, 'headers' => ['Content-Type' => 'application/json'], 'body' => $body],
        ];

        return [
            'create' => [
                '### Test', "new VoltTest('Orders', 'Peak hour')", "VoltTest::create('Orders', 'Peak hour')",
                static fn (): array => VoltTest::create('Orders', 'Peak hour')->toArray(),
                ['name' => 'Orders', 'description' => 'Peak hour'],
            ],
            'setName and setDescription' => [
                '### Test', "->setName('Orders')`, `->setDescription('Peak hour')", 'no change',
                static fn (): array => self::test()->setName('Orders')->setDescription('Peak hour')->toArray(),
                ['name' => 'Orders', 'description' => 'Peak hour'],
            ],
            'target' => [
                '### Test', '->target($url)', 'no change',
                static fn (): array => VoltTest::create('Shop')->target($url)->toArray(),
                ['target' => ['url' => $url, 'base_url' => $url]],
            ],
            'a path in a step' => [
                '### Test', '->target($url)', "->get('/orders')",
                static fn (): array => self::step()->get('/orders')->toArray(),
                $request('GET', '/orders'),
            ],
            'target with an idle timeout' => [
                '### Test', "->target(\$url, '60s')", "->target(\$url)->http(idleTimeout: '60s')",
                static fn (): array => VoltTest::create('Shop')->target($url)->http(idleTimeout: '60s')->toArray(),
                ['target' => ['url' => $url, 'idle_timeout' => '60s']],
            ],
            'setIdleTimeout and setTarget' => [
                '### Test', "->setIdleTimeout('60s')`, `->setTarget('60s')", "->http(idleTimeout: '60s')",
                static fn (): array => self::test()->http(idleTimeout: '60s')->toArray(),
                ['target' => ['idle_timeout' => '60s']],
            ],
            'setHttpTimeout' => [
                '### Test', "->setHttpTimeout('10s')", "->http(timeout: '10s')",
                static fn (): array => self::test()->http(timeout: '10s')->toArray(),
                ['http_timeout' => '10s'],
            ],
            'setHttpDebug' => [
                '### Test', '->setHttpDebug(true)', '->http(debug: true)',
                static fn (): array => self::test()->http(debug: true)->toArray(),
                ['http_debug' => true],
            ],
            'scenario with a description' => [
                '### Test', "->scenario('Buyer', 'Buys a lamp')", "->scenario('Buyer', description: 'Buys a lamp')",
                static fn (): array => self::test()->scenario('Buyer', description: 'Buys a lamp')->toArray(),
                ['name' => 'Buyer', 'description' => 'Buys a lamp'],
            ],

            'constant load' => [
                '### Load', "->setVirtualUsers(10)`, `->setDuration('1m')`, `->setRampUp('10s')",
                "->load(Load::constant(virtualUsers: 10, duration: '1m', rampUp: '10s'))",
                static fn (): array => self::test()->load(Load::constant(virtualUsers: 10, duration: '1m', rampUp: '10s'))->toArray(),
                ['virtual_users' => 10, 'duration' => '1m', 'ramp_up' => '10s'],
            ],
            'stage' => [
                '### Load', "->stage('5m', 100)", "->load(Load::stages()->rampTo(100, over: '5m'))",
                static fn (): array => self::test()->load(Load::stages()->rampTo(100, over: '5m'))->toArray(),
                ['stages' => [['duration' => '5m', 'target' => 100]]],
            ],
            'stage that holds' => [
                '### Load', "->stage('10m', 100)", "->hold('10m')",
                static fn (): array => Load::stages()->rampTo(100, over: '5m')->hold('10m')->toArray(),
                ['stages' => [1 => ['duration' => '10m', 'target' => 100]]],
            ],
            'stage that ramps to the same users' => [
                '### Load', "->stage('10m', 100)", "->rampTo(100, over: '10m')",
                static fn (): array => Load::stages()->rampTo(100, over: '5m')->rampTo(100, over: '10m')->toArray(),
                ['stages' => [1 => ['duration' => '10m', 'target' => 100]]],
            ],

            'setWeight' => [
                '### Scenario', '->setWeight(70)', "->scenario('Buyer', weight: 70)",
                static fn (): array => self::test()->scenario('Buyer', weight: 70)->toArray(),
                ['weight' => 70],
            ],
            'think time of a scenario' => [
                '### Scenario', "->setThinkTime('2s')", "->thinkTime('2s')",
                static fn (): array => self::scenario()->thinkTime('2s')->toArray(),
                ['think_time' => '2s'],
            ],
            'think time in milliseconds' => [
                '### Scenario', "->setThinkTime('2s')", "'150ms'",
                static fn (): array => self::scenario()->thinkTime('150ms')->toArray(),
                ['think_time' => '150ms'],
            ],
            'random think time' => [
                '### Scenario', "->setThinkTime('2s')", "'1s-3s'",
                static fn (): array => self::scenario()->thinkTime('1s-3s')->toArray(),
                ['think_time' => '1s-3s'],
            ],
            'without autoHandleCookies' => [
                '### Scenario', '->autoHandleCookies()', '->cookies(false)',
                static fn (): array => self::scenario()->cookies(false)->toArray(),
                ['auto_handle_cookies' => false],
            ],
            'setDataSourceConfiguration' => [
                '### Scenario', "->setDataSourceConfiguration(new DataSourceConfiguration(\$file, 'unique', true))",
                "->data(Csv::file(\$file, mode: 'unique', header: true))",
                static fn (): array => self::scenario()->data(Csv::file('users.csv', mode: 'unique', header: true))->toArray(),
                ['data_config' => ['data_source' => 'users.csv', 'data_format' => 'csv', 'has_header' => true, 'mode' => 'unique']],
            ],
            'step' => [
                '### Scenario', "->step('Login')", 'no change',
                static fn (): array => self::scenario()->step('Login')->get($url)->toArray(),
                ['name' => 'Login'],
            ],
            'getWeight' => [
                '### Scenario', '->getWeight()', 'null',
                static fn (): array => ['weight' => self::scenario()->getWeight()],
                ['weight' => null],
            ],
            'toArray' => [
                '### Scenario', '->toArray()', 'same name',
                static fn (): array => self::scenario()->toArray(),
                ['name' => 'Buyer', 'steps' => []],
            ],
            'Scenario as a type' => [
                '### Scenario', 'VoltTest\Scenario', '`VoltTest\ScenarioBuilder`',
                static fn (): array => ['type' => self::test()->scenario('Buyer')::class],
                ['type' => ScenarioBuilder::class],
            ],

            'get' => [
                '### Step', '->get($url)', 'no change',
                static fn (): array => self::step()->get($url)->toArray(),
                $request('GET', $url),
            ],
            'delete' => [
                '### Step', '->delete($url)', 'no change',
                static fn (): array => self::step()->delete($url)->toArray(),
                $request('DELETE', $url),
            ],
            'head' => [
                '### Step', '->head($url)', 'no change',
                static fn (): array => self::step()->head($url)->toArray(),
                $request('HEAD', $url),
            ],
            'options' => [
                '### Step', '->options($url)', 'no change',
                static fn (): array => self::step()->options($url)->toArray(),
                $request('OPTIONS', $url),
            ],
            'post' => [
                '### Step', '->post($url, $body)', '->post($url)->json($body)',
                static fn (): array => self::step()->post($url)->json($body)->toArray(),
                $json('POST'),
            ],
            'put' => [
                '### Step', '->put($url, $body)', '`put()`',
                static fn (): array => self::step()->put($url)->json($body)->toArray(),
                $json('PUT'),
            ],
            'patch' => [
                '### Step', '->patch($url, $body)', '`patch()`',
                static fn (): array => self::step()->patch($url)->json($body)->toArray(),
                $json('PATCH'),
            ],
            'header' => [
                '### Step', "->header('Accept', 'text/html')", 'no change',
                static fn (): array => self::step()->get($url)->header('Accept', 'text/html')->toArray(),
                ['request' => ['headers' => ['Accept' => 'text/html']]],
            ],
            'validateStatus' => [
                '### Step', "->validateStatus('ok', 200)", "->checkStatus(200, name: 'ok')",
                static fn (): array => self::step()->get($url)->checkStatus(200, name: 'ok')->toArray(),
                ['checks' => [['type' => 'status', 'in' => [200], 'name' => 'ok']]],
            ],
            'extractFromJson' => [
                '### Step', "->extractFromJson('token', 'data.token')", "->extractJson('token', 'data.token', required: true)",
                static fn (): array => self::step()->get($url)->extractJson('token', 'data.token', required: true)->toArray(),
                $extract('json', 'token', '$.data.token'),
            ],
            'extractFromHeader' => [
                '### Step', "->extractFromHeader('sid', 'X-Session-Id')", "->extractHeader('sid', 'X-Session-Id', required: true)",
                static fn (): array => self::step()->get($url)->extractHeader('sid', 'X-Session-Id', required: true)->toArray(),
                $extract('header', 'sid', 'X-Session-Id'),
            ],
            'extractFromCookie' => [
                '### Step', "->extractFromCookie('session', 'PHPSESSID')", "->extractCookie('session', 'PHPSESSID', required: true)",
                static fn (): array => self::step()->get($url)->extractCookie('session', 'PHPSESSID', required: true)->toArray(),
                $extract('cookie', 'session', 'PHPSESSID'),
            ],
            'extractFromRegex' => [
                '### Step', "->extractFromRegex('csrf', 'name=\"_token\" value=\"([^\"]+)\"')",
                "->extractRegex('csrf', 'name=\"_token\" value=\"([^\"]+)\"', required: true)",
                static fn (): array => self::step()->get($url)
                    ->extractRegex('csrf', 'name="_token" value="([^"]+)"', required: true)->toArray(),
                $extract('regex', 'csrf', 'name="_token" value="([^"]+)"'),
            ],
            'extractFromHtml' => [
                '### Step', "->extractFromHtml('id', 'a.product', 'data-id')",
                "->extractHtml('id', 'a.product', attribute: 'data-id', required: true)",
                static fn (): array => self::step()->get($url)
                    ->extractHtml('id', 'a.product', attribute: 'data-id', required: true)->toArray(),
                $extract('html', 'id', 'a.product', attribute: 'data-id'),
            ],
            'think time of a step' => [
                '### Step', "->setThinkTime('1s')", "->thinkTime('1s')",
                static fn (): array => self::step()->get($url)->thinkTime('1s')->toArray(),
                ['think_time' => '1s'],
            ],
            'toArray of a step' => [
                '### Step', '->toArray()', 'same name',
                static fn (): array => self::step()->get($url)->toArray(),
                ['name' => 'Orders', 'request' => ['method' => 'GET', 'url' => $url]],
            ],
        ];
    }

    /**
     * Rows whose 2.0 cell builds nothing. The two run() rows are covered by
     * testRunTakesAProgressFunctionOrNothing(), the cloud rows by testCloudNamesExist().
     *
     * @return array<string, array{string, string, string}>
     */
    public static function rowsWithoutADefinition(): array
    {
        return [
            'run with output' => ['### Test', '->run(true)', '`->run()`'],
            'run with live output' => ['### Test', '->run(true)', '`->run(fn (Progress $p) => ...)`'],
            'run without output' => ['### Test', '->run(false)', '`->run(printResult: false)`'],
            'cloud settings' => ['### Test', '->cloud($apiKey)', '(#cloud-runs)'],
            'hasStages' => ['### Load', '->hasStages()', 'gone'],
            'autoHandleCookies' => ['### Scenario', '->autoHandleCookies()', '(#every-iteration-is-a-new-visitor)'],

            'cloud and run' => ['## Cloud runs', '->cloud($apiKey)`, then `->run()', '->cloud($apiKey)->dispatch()->wait()'],
            'regions' => ['## Cloud runs', '->regions([...])', '->cloud(regions: [...])'],
            'setCloudTimeout' => ['## Cloud runs', '->setCloudTimeout($seconds)', '$run->wait($seconds)'],
            'setOnConflictPrompt' => ['## Cloud runs', '->setOnConflictPrompt(...)', 'gone'],
            'CloudRun as a type' => ['## Cloud runs', '`VoltTest\CloudRun`', '`' . CloudRun::class . '`'],
            'ids and address of a run' => [
                '## Cloud runs', '$run->getRunId()`, `getTestId()`, `getDashboardUrl()', '`$run->id`, `$run->testId`, `$run->dashboardUrl()`',
            ],
            'getStatus' => ['## Cloud runs', '$run->getStatus()', '`$run->status()`'],
            'isSuccessful' => ['## Cloud runs', '$run->isSuccessful()', '$run->wait()->result()->passed()'],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function tablesOfNewNames(): array
    {
        return [
            'Test' => ['### Test'],
            'Load' => ['### Load'],
            'Scenario' => ['### Scenario'],
            'Step' => ['### Step'],
            'Cloud runs' => ['## Cloud runs'],
        ];
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function facts(): array
    {
        return [
            'run() prints, but does not set the exit code' => ['## Old habits that give no error', 'prints the result, but ends with 0'],
            'a login page passes' => ['## Old habits that give no error', '`->http(followRedirects: false)`'],
            'a script without exit()' => ['## Old habits that give no error', '`exit($result->passed() ? 0 : 1);`'],
            'keep 1.x redirects' => ['### Redirects are followed', '`$test->http(followRedirects: false)`'],
            'log in once' => ['### Every iteration is a new visitor', '`oncePerVu()`'],
            'start with 0 users' => ['### Start and end of a test', '`Load::stages(initialVirtualUsers: 0)`'],
            'stop grace' => ['### Start and end of a test', 'up to 30 seconds'],
            'limit on cut-off iterations' => ['### Start and end of a test', '`interrupted_iterations < 1`'],
            'bytes kept of a response' => ['### Headers and large responses', '1 MiB'],
            'PHP warnings' => ['### PHP warnings no longer stop the script', 'PHP prints the warning and goes on'],
            'times are objects' => [self::SECTION, '`toMilliseconds()`'],
            'the result is printed' => ['### What run() prints', '`run()` prints a short result'],
            'the text can be turned off' => ['### What run() prints', '`run(printResult: false)`'],
            'a value that is not printed' => ['### What run() prints', '`${env.NAME}`'],
            'a Failed test does not throw' => [self::SECTION, '`passed()` false'],
            'times without a finished request' => [self::SECTION, '`max` and the percentiles are null, and `min` and `avg` are 0'],
            'a JSON null is missing' => ['### Step', 'A JSON `null` now counts as missing'],
            'success rate without a finished request' => [self::SECTION, 'When no request finished, `errorRate` is 0'],
            'a last scenario with weight 1' => ['### Scenario', '1.x never ran the last scenario when its weight was 1'],
            'a 503 can be right' => ['### One failed request makes the result Failed', '`checkStatus(503)`'],
            'where a cookie goes' => ['### Every iteration is a new visitor', 'only to the host and path it was set for'],
            'numbers stay as they came' => ['### What the app gets', '`1.234567e+06`'],
            'cookies are decoded' => ['### What the app gets', '`extractCookie()` decodes `a%20b` to `a b`'],
            'a dollar sign is kept' => ['### What the app gets', '`{"price":"$5"}`'],
            'the engine cannot run the test' => ['### Errors and exit codes', '`run()` throws an `EngineException`'],
            'Ctrl-C' => ['### Errors and exit codes', '`RunStoppedException`'],
            'response times include the download' => ['### Response times', 'includes the download of the answer'],
        ];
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
            'getSuccessRate' => ['`100 - $result->summary->errorRate`', static fn (Result $r): float => 100 - $r->summary->errorRate, 82.2034],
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
     * Every row of the TestResult table, getter => replacement cell; a line of the table that
     * is not a getter row is kept under its own text, so it fails the comparison.
     *
     * @return array<string, string>
     */
    private static function tableRows(): array
    {
        $rows = [];
        foreach (explode("\n", self::section(self::SECTION)) as $line) {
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
     * Every row of the section's table, without its header, as the text of its cells.
     *
     * @return list<non-empty-list<string>>
     */
    private static function rows(string $heading): array
    {
        $rows = [];
        foreach (explode("\n", self::section($heading)) as $line) {
            if (str_starts_with($line, '|')) {
                $rows[] = explode(' | ', trim($line, '| '));
            }
        }

        return array_slice($rows, 2);
    }

    /**
     * Whether a table has a row with $old in its first cell and $new in a later one.
     */
    private static function hasRow(string $heading, string $old, string $new): bool
    {
        return array_filter(self::rows($heading), static fn (array $cells): bool => self::isRow($cells, $old, $new)) !== [];
    }

    /**
     * @param non-empty-list<string> $cells
     */
    private static function isRow(array $cells, string $old, string $new): bool
    {
        return str_contains($cells[0], $old) && str_contains(implode(' | ', array_slice($cells, 1)), $new);
    }

    /**
     * The guide up to its first "## " heading.
     */
    private static function opening(): string
    {
        return explode("\n## ", self::file('UPGRADE.md'), 2)[0];
    }

    /**
     * A section from below its heading to the next heading of its level or above.
     */
    private static function section(string $heading, string $file = 'UPGRADE.md'): string
    {
        $parts = explode("\n{$heading}\n", self::file($file), 2);
        self::assertCount(2, $parts, "{$file} has no \"{$heading}\" section");

        return (string) preg_replace('/^#{2,' . strspn($heading, '#') . '} .*/ms', '', $parts[1]);
    }

    /**
     * The file without its code blocks.
     */
    private static function prose(string $file): string
    {
        return (string) preg_replace('/^```.*?^```$/ms', '', self::file($file));
    }

    /**
     * The anchors GitHub gives the file's headings.
     *
     * @return list<string>
     */
    private static function anchors(string $file): array
    {
        preg_match_all('/^#+ (.+)$/m', self::prose($file), $headings);

        return array_map(
            static fn (string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^\w -]/', '', strtolower($heading))),
            $headings[1]
        );
    }

    private static function file(string $name): string
    {
        return (string) file_get_contents(self::path($name));
    }

    private static function path(string $name): string
    {
        return dirname(self::GUIDE) . '/' . $name;
    }

    private static function test(): VoltTest
    {
        return VoltTest::create('Shop')->target('https://shop.example.com');
    }

    private static function scenario(): ScenarioBuilder
    {
        return self::test()->scenario('Buyer');
    }

    private static function step(): Step
    {
        return self::scenario()->step('Orders');
    }

    /**
     * The call accepts the test and its data files, and then finds no engine: see setUp().
     *
     * @param \Closure(): (Result|CloudRun) $call
     */
    private static function assertStopsAtTheEngine(\Closure $call): void
    {
        try {
            $call();
            self::fail('The call needs no engine');
        } catch (ConfigException $e) {
            self::assertStringContainsString('VOLTTEST_BINARY', $e->getMessage());
        }
    }

    /**
     * @param \Closure(): mixed $code
     */
    private static function errorOf(\Closure $code): string
    {
        try {
            $code();
        } catch (\Error|ConfigException $e) {
            return $e->getMessage();
        }
        self::fail('No error');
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
