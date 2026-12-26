<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\InvalidRequestValidationException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
use VoltTest\Steps;
use VoltTest\VoltTest;

/**
 * cookies() on the test, a scenario and a step, Step::clearCookies(), header() with a list of
 * values, and Step::host().
 */
class CookiesHeadersTest extends TestCase
{
    private const SENTINEL = 'zzSENTINELcookievalue';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- cookies() at three levels ---

    public function testCookiesAreWrittenAtTheTestScenarioAndStepLevels(): void
    {
        $test = self::test()->cookies(['locale' => 'en-GB', 'ab' => '${variant}']);
        $test->scenario('S')->cookies(['locale' => 'de-DE'])
            ->step('A')->get('https://example.com/')->cookies(['session' => '${session_id}', 'empty' => '']);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['locale' => 'en-GB', 'ab' => '${variant}'], $array['cookies']);
        $scenario = self::firstScenario($array);
        $this->assertEquals((object) ['locale' => 'de-DE'], $scenario['cookies']);
        $this->assertEquals((object) ['session' => '${session_id}', 'empty' => ''], self::firstStep($array)['cookies']);
        $json = $test->toJson();
        $this->assertStringContainsString('"cookies": {', $json);
    }

    public function testTopLevelCookiesComeAfterTlsAndScenarioCookiesAfterStartAt(): void
    {
        $test = self::test()->tls(insecureSkipVerify: true)->cookies(['a' => '1']);
        $test->scenario('S')->cookies(['b' => '2'])
            ->step('A')->get('https://example.com/')->cookies(['c' => '3'])->clearCookies()->discardBody();

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $keys = array_keys($array);
        $this->assertSame(['tls', 'cookies', 'scenarios'], array_slice($keys, (int) array_search('tls', $keys, true)));
        $this->assertSame(['name', 'description', 'steps', 'cookies'], array_keys(self::firstScenario($array)));
        $this->assertSame(['name', 'request', 'discard_body', 'cookies', 'clear_cookies'], array_keys(self::firstStep($array)));
    }

    /**
     * @return array<string, array{callable(VoltTest, ScenarioBuilder, Step, array<array-key, mixed>): mixed, callable(array<array-key, mixed>): mixed}>
     */
    public static function levels(): array
    {
        return [
            'test' => [
                static fn (VoltTest $t, ScenarioBuilder $sc, Step $st, array $c): VoltTest => $t->cookies($c),
                static fn (array $a): mixed => $a['cookies'] ?? null,
            ],
            'scenario' => [
                static fn (VoltTest $t, ScenarioBuilder $sc, Step $st, array $c): ScenarioBuilder => $sc->cookies($c),
                static fn (array $a): mixed => self::firstScenario($a)['cookies'] ?? null,
            ],
            'step' => [
                static fn (VoltTest $t, ScenarioBuilder $sc, Step $st, array $c): Step => $st->cookies($c),
                static fn (array $a): mixed => self::firstStep($a)['cookies'] ?? null,
            ],
        ];
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, Step, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testANumericNameIsWrittenAsAnObjectKey(callable $set, callable $read): void
    {
        [$test, $scenario, $step] = self::parts();
        $set($test, $scenario, $step, ['1' => 'x', '2' => 'y']);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['1' => 'x', '2' => 'y'], $read($array));
        $this->assertStringContainsString('"cookies":{"1":"x","2":"y"}', (string) json_encode($array));
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, Step, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testANonAsciiValueIsAccepted(callable $set, callable $read): void
    {
        [$test, $scenario, $step] = self::parts();
        $set($test, $scenario, $step, ['city' => 'München']);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['city' => 'München'], $read($array));
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, Step, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testAnEmptyArrayWritesNothingAndClearsEarlierCookies(callable $set, callable $read): void
    {
        [$test, $scenario, $step] = self::parts();
        $set($test, $scenario, $step, []);
        $this->assertNull($read($test->toArray()));

        $set($test, $scenario, $step, ['a' => '1']);
        $set($test, $scenario, $step, []);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertNull($read($array));
        $this->assertStringNotContainsString('cookies', (string) json_encode($array));
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, Step, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testALaterCallReplacesEveryEarlierCookie(callable $set, callable $read): void
    {
        [$test, $scenario, $step] = self::parts();
        $set($test, $scenario, $step, ['a' => '1', 'b' => '2']);
        $set($test, $scenario, $step, ['c' => '3']);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['c' => '3'], $read($array));
    }

    /**
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function badCookies(): array
    {
        return [
            'a space in the name' => [['a b' => 'x'], 'cookies() name "a b" is not a cookie name'],
            "'=' in the name" => [['a=b' => 'x'], 'cookies() name "a=b" is not a cookie name'],
            "';' in the name" => [['a;' => 'x'], 'cookies() name "a;" is not a cookie name'],
            'an empty name' => [['' => 'x'], 'cookies() name "" is not a cookie name'],
            'a trailing newline in the name' => [["a\n" => 'x'], 'cookies() name "a\n" is not a cookie name'],
            'a non-ASCII name' => [['é' => 'x'], 'cookies() name "é" is not a cookie name'],
            'an int value' => [['a' => 1], "cookies() value of 'a' must be a string, got int"],
            'a null value' => [['a' => null], "cookies() value of 'a' must be a string, got null"],
            'an array value' => [['a' => ['x']], "cookies() value of 'a' must be a string, got array"],
            'a CR in the value' => [['a' => "x\ry"], "cookies() value of 'a' must not contain a line break (CR or LF) or NUL"],
            'a LF in the value' => [['a' => "x\ny"], "cookies() value of 'a' must not contain a line break (CR or LF) or NUL"],
            'a NUL in the value' => [['a' => "x\0y"], "cookies() value of 'a' must not contain a line break (CR or LF) or NUL"],
            'invalid UTF-8 in the value' => [['a' => "\xff"], "cookies() value of 'a' must be valid UTF-8"],
        ];
    }

    /**
     * @param array<array-key, mixed> $cookies
     */
    #[DataProvider('badCookies')]
    public function testTestCookiesAreRefused(array $cookies, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage($message);

        self::test()->cookies($cookies);
    }

    /**
     * @param array<array-key, mixed> $cookies
     */
    #[DataProvider('badCookies')]
    public function testScenarioCookiesAreRefusedNamingTheScenario(array $cookies, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'S': " . $message);

        self::test()->scenario('S')->cookies($cookies);
    }

    /**
     * @param array<array-key, mixed> $cookies
     */
    #[DataProvider('badCookies')]
    public function testStepCookiesAreRefusedNamingTheStep(array $cookies, string $message): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'A': " . $message);

        (new Step('A'))->cookies($cookies);
    }

    /**
     * @param callable(VoltTest, ScenarioBuilder, Step, array<array-key, mixed>): mixed $set
     * @param callable(array<array-key, mixed>): mixed $read
     */
    #[DataProvider('levels')]
    public function testARefusedCallKeepsTheEarlierCookies(callable $set, callable $read): void
    {
        [$test, $scenario, $step] = self::parts();
        $set($test, $scenario, $step, ['a' => '1']);

        try {
            $set($test, $scenario, $step, ['b' => '2', 'c d' => '3']);
            $this->fail('the cookies were accepted');
        } catch (ConfigException) {
        }

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['a' => '1'], $read($array));
    }

    /**
     * @return array<string, array{array<array-key, mixed>}>
     */
    public static function valuesNotEchoed(): array
    {
        return [
            'a CR' => [['session' => self::SENTINEL . "\r"]],
            'a LF' => [['session' => "\n" . self::SENTINEL]],
            'a NUL' => [['session' => self::SENTINEL . "\0"]],
            'invalid UTF-8' => [['session' => self::SENTINEL . "\xff"]],
            'a bad name beside it' => [['session' => self::SENTINEL, 'a b' => self::SENTINEL]],
        ];
    }

    /**
     * Each message, and each one before it, never holds the value, and nor does any frame's
     * arguments: the three methods and the checker take the cookies as a sensitive parameter.
     *
     * @param array<array-key, mixed> $cookies
     */
    #[DataProvider('valuesNotEchoed')]
    public function testMessagesAndTracesNeverHoldACookieValue(array $cookies): void
    {
        foreach ([
            static fn () => self::test()->cookies($cookies),
            static fn () => self::test()->scenario('S')->cookies($cookies),
            static fn () => (new Step('A'))->cookies($cookies),
        ] as $call) {
            $e = $this->assertThrowsWithoutTheValue($call);
            $this->assertStringContainsString('cookies()', $e->getMessage());
        }
    }

    public function testCookiesParametersAreSensitive(): void
    {
        foreach ([[VoltTest::class, 'cookies'], [ScenarioBuilder::class, 'cookies'], [Step::class, 'cookies']] as [$class, $method]) {
            $parameter = (new \ReflectionMethod($class, $method))->getParameters()[0];
            $this->assertCount(1, $parameter->getAttributes(\SensitiveParameter::class), "{$class}::{$method}()");
        }
    }

    public function testTheRunPayloadHasTheCookiesAtEachLevel(): void
    {
        $test = self::test()->cookies(['t' => '1']);
        $test->scenario('S')->cookies(['s' => '2'])->step('A')->get('https://example.com/')->cookies(['p' => '3'])->clearCookies();
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        $test->run();

        $payload = json_decode($processManager->getWrittenInput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame(['t' => '1'], $payload['cookies']);
        $scenario = self::firstScenario($payload);
        $this->assertSame(['s' => '2'], $scenario['cookies']);
        $this->assertSame(['p' => '3'], self::firstStep($payload)['cookies']);
        $this->assertTrue(self::firstStep($payload)['clear_cookies']);
    }

    // --- ScenarioBuilder::cookies(bool) and cookies(array) ---

    public function testScenarioCookiesBoolAndArrayAreTwoSettings(): void
    {
        $test = self::test();
        $scenario = $test->scenario('S');
        $scenario->step('A')->get('https://example.com/');

        $scenario->cookies(false)->cookies(['a' => '1']);
        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertFalse(self::firstScenario($array)['auto_handle_cookies']);
        $this->assertEquals((object) ['a' => '1'], self::firstScenario($array)['cookies']);

        $scenario->cookies(true);
        $this->assertTrue(self::firstScenario($test->toArray())['auto_handle_cookies']);
        $this->assertEquals((object) ['a' => '1'], self::firstScenario($test->toArray())['cookies']);

        $scenario->cookies([]);
        $this->assertTrue(self::firstScenario($test->toArray())['auto_handle_cookies']);
        $this->assertArrayNotHasKey('cookies', self::firstScenario($test->toArray()));
    }

    public function testScenarioWithoutCookiesWritesNeitherKey(): void
    {
        $test = self::test();
        $test->scenario('S')->step('A')->get('https://example.com/');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertArrayNotHasKey('cookies', $array);
        $this->assertArrayNotHasKey('cookies', self::firstScenario($array));
        $this->assertArrayNotHasKey('auto_handle_cookies', self::firstScenario($array));
        $this->assertArrayNotHasKey('clear_cookies', self::firstStep($array));
    }

    // --- clearCookies() ---

    public function testClearCookiesWritesTrue(): void
    {
        $test = self::test();
        $test->scenario('S')->step('A')->get('https://example.com/')->clearCookies();

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertTrue(self::firstStep($array)['clear_cookies']);
    }

    public function testClearCookiesIsAllowedWithCookiesTrue(): void
    {
        $test = self::test();
        $test->scenario('S')->cookies(true)->step('A')->get('https://example.com/')->clearCookies();

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertTrue(self::firstStep($array)['clear_cookies']);
    }

    /**
     * @return array<string, array{\Closure(VoltTest): mixed}>
     */
    public static function builds(): array
    {
        return [
            'toArray' => [static fn (VoltTest $t): mixed => $t->toArray()],
            'toJson' => [static fn (VoltTest $t): mixed => $t->toJson()],
            'run' => [static fn (VoltTest $t): mixed => $t->run()],
            'cloud' => [static fn (VoltTest $t): mixed => $t->cloud(apiKey: 'vt_test')],
        ];
    }

    /**
     * @param \Closure(VoltTest): mixed $build
     */
    #[DataProvider('builds')]
    public function testClearCookiesIsRefusedWhenTheScenarioHasCookiesFalse(\Closure $build): void
    {
        $test = self::test();
        $scenario = $test->scenario('S');
        $scenario->step('A')->get('https://example.com/');
        $scenario->step('B')->get('https://example.com/b')->clearCookies();
        // Set after the steps: the rule is checked when the test is built.
        $scenario->cookies(false);
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        try {
            $build($test);
            $this->fail('the test was built');
        } catch (ConfigException $e) {
            $this->assertSame(
                "scenario 'S', step 'B': clearCookies() has no effect when the scenario has cookies(false), "
                    . 'which keeps no cookies from responses; remove one of them',
                $e->getMessage()
            );
        }
        $this->assertSame('', $processManager->getWrittenInput());
    }

    /**
     * @return array<string, array{\Closure(VoltTest): mixed, \Closure(VoltTest): void, string}>
     */
    public static function buildRefusals(): array
    {
        $secrets = static fn (Step $step): Step => $step->get('https://example.com/')
            ->cookies(['session' => self::SENTINEL])->bearer(self::SENTINEL)->header('X-Api-Key', [self::SENTINEL, 'b']);
        $refusals = [
            'clearCookies() under cookies(false)' => [
                static function (VoltTest $test) use ($secrets): void {
                    $scenario = $test->scenario('S')->cookies(false)->cookies(['sc' => self::SENTINEL]);
                    $secrets($scenario->step('A'))->clearCookies();
                },
                "scenario 'S', step 'A': clearCookies() has no effect",
            ],
            'no request after a step with secrets' => [
                static function (VoltTest $test) use ($secrets): void {
                    $scenario = $test->scenario('S')->cookies(['sc' => self::SENTINEL]);
                    $secrets($scenario->step('A'));
                    $scenario->step('B');
                },
                "step 'B': no request",
            ],
            'no request in a later scenario' => [
                static function (VoltTest $test) use ($secrets): void {
                    $secrets($test->scenario('S')->cookies(['sc' => self::SENTINEL])->step('A'));
                    $test->scenario('T')->step('B');
                },
                "step 'B': no request",
            ],
            'no request after a step with secrets in a step group' => [
                static function (VoltTest $test) use ($secrets): void {
                    $test->scenario('S')->cookies(['sc' => self::SENTINEL])->steps(static fn (Steps $s) => $s->repeat('G', 'a', 2, static function (Steps $group) use ($secrets): void {
                        $secrets($group->step('A'));
                        $group->step('B');
                    }));
                },
                "step 'B': no request",
            ],
            'oncePerVu() in a step group' => [
                static function (VoltTest $test) use ($secrets): void {
                    $test->scenario('S')->cookies(['sc' => self::SENTINEL])
                        ->steps(static fn (Steps $s) => $s->repeat('G', 'a', 2, static fn (Steps $group) => $secrets($group->step('A'))->oncePerVu()));
                },
                "scenario 'S', step 'A': once_per_vu does not apply to a step inside step group 'G'",
            ],
        ];
        $rows = [];
        foreach (self::builds() as $buildName => [$build]) {
            foreach ($refusals as $name => [$define, $message]) {
                $rows["{$name}, {$buildName}"] = [$build, $define, $message];
            }
        }

        return $rows;
    }

    /**
     * A refusal while the test is built leaves no step's or scenario's cookies, bearer or headers
     * in any frame's arguments.
     *
     * @param \Closure(VoltTest): mixed $build
     * @param \Closure(VoltTest): void $define
     */
    #[DataProvider('buildRefusals')]
    public function testABuildRefusalTraceNeverHoldsACookieOrHeaderValue(\Closure $build, \Closure $define, string $message): void
    {
        $test = self::test()->cookies(['t' => self::SENTINEL]);
        $define($test);
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, new TestableProcessManager('/never/used'));

        $e = $this->assertThrowsWithoutTheValue(static fn () => $build($test));

        $this->assertInstanceOf(ConfigException::class, $e);
        $this->assertStringContainsString($message, $e->getMessage());
    }

    public function testLifecycleRulesAreStillCheckedBeforeClearCookies(): void
    {
        $test = self::test();
        $test->scenario('Load')->step('X')->get('https://example.com/');
        $scenario = $test->scenario('S')->runOnce()->cookies(false);
        $scenario->step('A')->get('https://example.com/')->oncePerVu()->clearCookies();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'S', step 'A': once_per_vu does not apply to a run_once scenario, which runs once");

        $test->toArray();
    }

    // --- header() with a list ---

    public function testAHeaderListIsWrittenAsAnArrayAndAStringAsAString(): void
    {
        $step = (new Step('A'))->get('https://example.com/')
            ->header('Accept', ['application/json', 'text/plain'])
            ->header('X-One', ['only'])
            ->header('X-Request-Id', '${uuid}');

        $request = $step->toArray()['request'];
        $this->assertIsArray($request);

        $this->assertEquals((object) [
            'Accept' => ['application/json', 'text/plain'],
            'X-One' => ['only'],
            'X-Request-Id' => '${uuid}',
        ], $request['headers']);
        $this->assertStringContainsString(
            '"headers":{"Accept":["application/json","text/plain"],"X-One":["only"],"X-Request-Id":"${uuid}"}',
            (string) json_encode($request, JSON_UNESCAPED_SLASHES)
        );
    }

    public function testAHeaderListInATestKeepsSchemaVersion(): void
    {
        $test = self::test();
        $test->scenario('S')->step('A')->get('https://example.com/')->header('X-Rep', ['a', 'b']);

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['X-Rep' => ['a', 'b']], self::headers(self::firstStep($array)));
    }

    public function testALaterHeaderCallReplacesAListOrAStringInAnyCase(): void
    {
        $step = (new Step('A'))->get('https://example.com/')
            ->header('X-Rep', ['a', 'b'])
            ->header('x-rep', 'c')
            ->header('Accept', 'text/html')
            ->header('ACCEPT', ['application/json', 'text/plain']);

        $this->assertEquals((object) ['x-rep' => 'c', 'ACCEPT' => ['application/json', 'text/plain']], self::headers($step->toArray()));
    }

    public function testAContentTypeListReplacesTheBodysContentType(): void
    {
        $step = (new Step('A'))->post('https://example.com/')->body('<a/>', contentType: 'application/xml')
            ->header('Content-Type', ['text/xml']);

        $this->assertEquals((object) ['Content-Type' => ['text/xml']], self::headers($step->toArray()));
    }

    /**
     * @return array<string, array{string, array<array-key, mixed>, string}>
     */
    public static function badHeaderLists(): array
    {
        return [
            'empty' => ['X-Rep', [], "step 'A': header 'X-Rep' needs at least one value; pass a string, or a list of strings to send it once per value"],
            'keys' => ['X-Rep', ['a' => 'x'], "step 'A': header 'X-Rep' takes a string or a list of strings such as ['a', 'b'], not an array with keys"],
            'keys out of order' => ['X-Rep', [1 => 'x', 0 => 'y'], "step 'A': header 'X-Rep' takes a string or a list of strings such as ['a', 'b'], not an array with keys"],
            'an int' => ['X-Rep', ['a', 2], "step 'A': header 'X-Rep' value [1] must be a string, got int"],
            'a null' => ['X-Rep', [null], "step 'A': header 'X-Rep' value [0] must be a string, got null"],
            'a nested list' => ['X-Rep', [['a']], "step 'A': header 'X-Rep' value [0] must be a string, got array"],
            'a CR' => ['X-Rep', ['a', "b\rc"], "step 'A': Header value cannot contain CR or LF characters"],
            'a LF' => ['X-Rep', ["a\nb"], "step 'A': Header value cannot contain CR or LF characters"],
            'two Host values' => ['Host', ['a.example', 'b.example'], "step 'A': the Host header takes one value, got 2: a request has one Host"],
            'two host values, lower case' => ['host', ['a.example', 'b.example'], "step 'A': the Host header takes one value, got 2: a request has one Host"],
        ];
    }

    /**
     * @param array<array-key, mixed> $values
     */
    #[DataProvider('badHeaderLists')]
    public function testABadHeaderListIsRefused(string $name, array $values, string $message): void
    {
        $this->expectException(InvalidRequestValidationException::class);
        $this->expectExceptionMessage($message);

        (new Step('A'))->get('https://example.com/')->header($name, $values);
    }

    public function testARefusedHeaderListKeepsTheEarlierHeader(): void
    {
        $step = (new Step('A'))->get('https://example.com/')->header('X-Rep', 'keep');

        try {
            $step->header('x-rep', ['a', "b\n"]);
            $this->fail('the header was accepted');
        } catch (InvalidRequestValidationException) {
        }

        $this->assertEquals((object) ['X-Rep' => 'keep'], self::headers($step->toArray()));
    }

    public function testAHeaderListMessageNeverHoldsAValue(): void
    {
        foreach ([[self::SENTINEL, "\n"], [self::SENTINEL, 2], ['Host' => self::SENTINEL]] as $values) {
            try {
                (new Step('A'))->get('https://example.com/')->header('Authorization', $values);
                $this->fail('the header was accepted');
            } catch (InvalidRequestValidationException $e) {
                $this->assertStringNotContainsString(self::SENTINEL, $e->getMessage());
            }
        }
    }

    public function testAHeaderNameWithATrailingNewlineIsRefused(): void
    {
        $this->expectException(InvalidRequestValidationException::class);
        $this->expectExceptionMessage('Invalid header name');

        (new Step('A'))->get('https://example.com/')->header("X-Rep\n", 'a');
    }

    public function testBearerAndBasicAuthStillWriteOneString(): void
    {
        $bearer = (new Step('A'))->get('https://example.com/')->header('Authorization', ['x', 'y'])->bearer('t');
        $basic = (new Step('B'))->get('https://example.com/')->basicAuth('u', 'p');

        $this->assertEquals((object) ['Authorization' => 'Bearer t'], self::headers($bearer->toArray()));
        $this->assertEquals((object) ['Authorization' => 'Basic ' . base64_encode('u:p')], self::headers($basic->toArray()));
    }

    // --- host() ---

    public function testHostSetsTheHostHeaderToOneString(): void
    {
        $test = self::test();
        $test->scenario('S')->step('A')->get('http://10.0.0.5/health')->host('shop.example.com');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertEquals((object) ['Host' => 'shop.example.com'], self::headers(self::firstStep($array)));
    }

    public function testHostReplacesAHostHeaderInAnyCaseAndALaterHeaderReplacesIt(): void
    {
        $step = (new Step('A'))->get('https://example.com/')->header('host', 'a.example')->host('${host}');
        $this->assertEquals((object) ['Host' => '${host}'], self::headers($step->toArray()));

        $step->header('HOST', ['b.example']);
        $this->assertEquals((object) ['HOST' => ['b.example']], self::headers($step->toArray()));
    }

    /**
     * @return array<string, array{string, class-string<VoltTestException>, string}>
     */
    public static function badHosts(): array
    {
        return [
            'empty' => ['', ConfigException::class, "step 'A': host() is blank; pass a host name such as 'shop.example.com'"],
            'spaces' => [" \t", ConfigException::class, "step 'A': host() is blank"],
            'not UTF-8' => ["\xff", ConfigException::class, "step 'A': host() host must be valid UTF-8"],
            'a line break' => ["a.example\r\nX: y", InvalidRequestValidationException::class, "step 'A': Header value cannot contain CR or LF characters"],
        ];
    }

    /**
     * @param class-string<VoltTestException> $exception
     */
    #[DataProvider('badHosts')]
    public function testABadHostIsRefused(string $host, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);

        (new Step('A'))->get('https://example.com/')->host($host);
    }

    // --- helpers ---

    /**
     * Runs $call with exception arguments on and checks the message and every frame's arguments
     * outside the tests, in the exception and each previous one.
     */
    private function assertThrowsWithoutTheValue(\Closure $call): VoltTestException
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            $call();
        } catch (VoltTestException $e) {
            $arguments = '';
            for ($error = $e; $error !== null; $error = $error->getPrevious()) {
                $this->assertStringNotContainsString(self::SENTINEL, $error->getMessage() . $error->getTraceAsString());
                foreach ($error->getTrace() as $frame) {
                    if (! str_starts_with($frame['class'] ?? '', 'Tests\\') && ! str_starts_with($frame['class'] ?? '', 'PHPUnit\\')) {
                        $arguments .= print_r($frame['args'] ?? [], true);
                    }
                }
            }
            $this->assertStringNotContainsString(self::SENTINEL, $arguments);
            $this->assertStringContainsString('SensitiveParameterValue', $arguments, 'The trace has no arguments to check');

            return $e;
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
        $this->fail('Nothing was thrown');
    }

    /**
     * A test with one scenario 'S' and its step 'A'.
     *
     * @return array{VoltTest, ScenarioBuilder, Step}
     */
    private static function parts(): array
    {
        $test = self::test();
        $scenario = $test->scenario('S');
        $step = $scenario->step('A')->get('https://example.com/');

        return [$test, $scenario, $step];
    }

    /**
     * @param array<array-key, mixed> $array
     *
     * @return array<array-key, mixed>
     */
    private static function firstScenario(array $array): array
    {
        $scenarios = $array['scenarios'] ?? null;
        self::assertIsArray($scenarios);
        $scenario = $scenarios[0] ?? null;
        self::assertIsArray($scenario);

        return $scenario;
    }

    /**
     * @param array<array-key, mixed> $array
     *
     * @return array<array-key, mixed>
     */
    private static function firstStep(array $array): array
    {
        $steps = self::firstScenario($array)['steps'] ?? null;
        self::assertIsArray($steps);
        $step = $steps[0] ?? null;
        self::assertIsArray($step);

        return $step;
    }

    /**
     * The headers object of the request, as toArray() writes it.
     *
     * @param array<array-key, mixed> $step
     */
    private static function headers(array $step): mixed
    {
        $request = $step['request'] ?? null;
        self::assertIsArray($request);

        return $request['headers'] ?? null;
    }

    private static function test(): VoltTest
    {
        return VoltTest::create('T');
    }
}
