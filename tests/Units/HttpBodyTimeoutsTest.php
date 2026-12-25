<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * http(maxBodySize:, discardBodies:, connectTimeout:, tlsHandshakeTimeout:, responseHeaderTimeout:),
 * Step::timeout() and Step::discardBody().
 */
class HttpBodyTimeoutsTest extends TestCase
{
    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- http() ---

    public function testHttpWritesTheBodyAndConnectionKeysAfterTheRedirectKeys(): void
    {
        $test = self::test()->http(
            followRedirects: false,
            maxRedirects: 5,
            version: '1.1',
            maxBodySize: '4mib',
            discardBodies: true,
            connectTimeout: '3s',
            tlsHandshakeTimeout: '4s',
            responseHeaderTimeout: '20s',
        );

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame([
            'follow_redirects' => false,
            'max_redirects' => 5,
            'version' => '1.1',
            'max_body_size' => '4mib',
            'discard_bodies' => true,
            'connect_timeout' => '3s',
            'tls_handshake_timeout' => '4s',
            'response_header_timeout' => '20s',
        ], $array['http']);
    }

    /**
     * @return array<string, array{callable(VoltTest): VoltTest, array<string, mixed>}>
     */
    public static function singleArguments(): array
    {
        return [
            'maxBodySize' => [static fn (VoltTest $t): VoltTest => $t->http(maxBodySize: '512kb'), ['max_body_size' => '512kb']],
            'discardBodies' => [static fn (VoltTest $t): VoltTest => $t->http(discardBodies: true), ['discard_bodies' => true]],
            'connectTimeout' => [static fn (VoltTest $t): VoltTest => $t->http(connectTimeout: '5s'), ['connect_timeout' => '5s']],
            'tlsHandshakeTimeout' => [static fn (VoltTest $t): VoltTest => $t->http(tlsHandshakeTimeout: '5s'), ['tls_handshake_timeout' => '5s']],
            'responseHeaderTimeout' => [static fn (VoltTest $t): VoltTest => $t->http(responseHeaderTimeout: '5s'), ['response_header_timeout' => '5s']],
            'Duration timeouts' => [
                static fn (VoltTest $t): VoltTest => $t->http(
                    connectTimeout: Duration::milliseconds(1500),
                    tlsHandshakeTimeout: Duration::seconds(2),
                    responseHeaderTimeout: Duration::minutes(1),
                ),
                ['connect_timeout' => '1s500ms', 'tls_handshake_timeout' => '2s', 'response_header_timeout' => '1m'],
            ],
        ];
    }

    /**
     * @param callable(VoltTest): VoltTest $call
     * @param array<string, mixed> $http
     */
    #[DataProvider('singleArguments')]
    public function testHttpWritesOnlyTheArgumentsGiven(callable $call, array $http): void
    {
        $test = $call(self::test());

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame($http, $array['http']);
    }

    public function testDiscardBodiesFalseWritesNothing(): void
    {
        $test = self::test()->http(discardBodies: false);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertArrayNotHasKey('http', $array);
        $this->assertStringNotContainsString('discard_bodies', $test->toJson());
    }

    public function testDiscardBodiesFalseTurnsOffAnEarlierTrue(): void
    {
        $test = self::test()->http(discardBodies: true, connectTimeout: '5s')->http(discardBodies: false);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['connect_timeout' => '5s'], $array['http']);
    }

    public function testALaterCallKeepsTheValuesItDoesNotGive(): void
    {
        $test = self::test()->http(maxBodySize: '2mib', connectTimeout: '5s')->http(connectTimeout: '7s', responseHeaderTimeout: '9s');

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['max_body_size' => '2mib', 'connect_timeout' => '7s', 'response_header_timeout' => '9s'], $array['http']);
    }

    public function testTheRunPayloadHasTheHttpObject(): void
    {
        $test = self::test()->http(maxBodySize: '1mb', discardBodies: true, responseHeaderTimeout: '200ms');
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        $test->run();

        $payload = json_decode($processManager->getWrittenInput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame(['max_body_size' => '1mb', 'discard_bodies' => true, 'response_header_timeout' => '200ms'], $payload['http']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function badTimeouts(): array
    {
        $rows = [];
        foreach (['connectTimeout', 'tlsHandshakeTimeout', 'responseHeaderTimeout'] as $argument) {
            foreach (['zero' => '0s', 'empty' => '', 'no unit' => '5', 'negative' => '-1s', 'not a duration' => 'soon'] as $case => $value) {
                $rows["{$argument} {$case}"] = [$argument, $value];
            }
        }

        return $rows;
    }

    #[DataProvider('badTimeouts')]
    public function testTimeoutThatIsNotAPositiveDurationIsRefused(string $argument, string $value): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("http() {$argument} must be a positive duration like '30s' or '5m'");

        match ($argument) {
            'connectTimeout' => self::test()->http(connectTimeout: $value),
            'tlsHandshakeTimeout' => self::test()->http(tlsHandshakeTimeout: $value),
            default => self::test()->http(responseHeaderTimeout: $value),
        };
    }

    public function testZeroDurationObjectIsRefused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('http() connectTimeout must be a positive duration');

        self::test()->http(connectTimeout: Duration::seconds(0));
    }

    /**
     * @return array<string, array{string, string|null}>
     */
    public static function maxBodySizes(): array
    {
        $grammar = 'must be a number of bytes, or a number and a unit (b, kb, mb, gb, kib, mib or gib) such as "4mib"';
        $cap = 'must be at most 1gib (1073741824 bytes)';
        $zero = 'must be greater than zero; to drop every body, use discardBodies: true';

        return [
            '1gib' => ['1gib', null],
            '1073741824 bytes' => ['1073741824', null],
            '1073741825 bytes' => ['1073741825', $cap],
            '1.5gib, over the cap' => ['1.5gib', $cap],
            '1024mib' => ['1024mib', null],
            '1048576kib' => ['1048576kib', null],
            '1048577kib' => ['1048577kib', $cap],
            '1024.5mib' => ['1024.5mib', $cap],
            '1023.9999mib, its whole bytes left to the engine' => ['1023.9999mib', null],
            '1gb' => ['1gb', null],
            '2gb' => ['2gb', $cap],
            '1.073741824gb' => ['1.073741824gb', null],
            '1.073741825gb' => ['1.073741825gb', $cap],
            '1073741.824kb' => ['1073741.824kb', null],
            '1073741.825kb' => ['1073741.825kb', $cap],
            '1073.741824mb' => ['1073.741824mb', null],
            '1073.741825mb' => ['1073.741825mb', $cap],
            'eleven digits' => ['10000000000b', $cap],
            'eleven digits of gib' => ['10000000000gib', $cap],
            'twenty digits of gb' => ['99999999999999999999gb', $cap],
            'leading zeros' => ['000000000001gb', null],
            'leading zeros over the cap' => ['000000000002gb', $cap],
            'leading zeros within the cap' => ['00000000001073741824', null],
            'zero' => ['0', $zero],
            '0kb' => ['0kb', $zero],
            '0.0mib' => ['0.0mib', $zero],
            '000gib' => ['000gib', $zero],
            '1MB, any case' => ['1MB', null],
            '4MiB' => ['4MiB', null],
            '1b' => ['1b', null],
            '1 byte' => ['1', null],
            '1.5kb' => ['1.5kb', null],
            '1.0b' => ['1.0b', null],
            '1.0001kib, left to the engine' => ['1.0001kib', null],
            '1.5b' => ['1.5b', 'must be a whole number of bytes'],
            '1.0005kb' => ['1.0005kb', 'must be a whole number of bytes'],
            '0.5b' => ['0.5b', 'must be a whole number of bytes'],
            'empty' => ['', $grammar],
            'leading space' => [' 1mb', $grammar],
            'trailing space' => ['1mb ', $grammar],
            'space before the unit' => ['1 mb', $grammar],
            'negative' => ['-1mb', $grammar],
            'no integer part' => ['.5mb', $grammar],
            'tb' => ['1tb', $grammar],
            'operator' => ['< 1mb', $grammar],
            'exponent' => ['1e6', $grammar],
            'Kelvin sign' => ["1\u{212A}b", $grammar],
        ];
    }

    #[DataProvider('maxBodySizes')]
    public function testMaxBodySize(string $value, ?string $problem): void
    {
        if ($problem !== null) {
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage('http() maxBodySize ' . $problem);
        }

        $test = self::test()->http(maxBodySize: $value);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        // Written as given, so a definition read back writes the same text.
        $this->assertSame(['max_body_size' => $value], $array['http']);
    }

    public function testMaxBodySizeMessageNeverRepeatsTheValue(): void
    {
        try {
            self::test()->http(maxBodySize: 'zz-sentinel');
            $this->fail('the value was accepted');
        } catch (ConfigException $e) {
            $this->assertStringNotContainsString('zz-sentinel', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{callable(VoltTest): VoltTest}>
     */
    public static function refusedCalls(): array
    {
        return [
            'bad maxBodySize beside good timeouts' => [static fn (VoltTest $t): VoltTest => $t->http(maxBodySize: '0', connectTimeout: '9s', discardBodies: true)],
            'bad responseHeaderTimeout beside a good maxBodySize' => [static fn (VoltTest $t): VoltTest => $t->http(maxBodySize: '9mib', responseHeaderTimeout: '0s')],
            'bad maxRedirects beside new keys' => [static fn (VoltTest $t): VoltTest => $t->http(maxRedirects: 0, tlsHandshakeTimeout: '9s')],
        ];
    }

    /**
     * @param callable(VoltTest): VoltTest $call
     */
    #[DataProvider('refusedCalls')]
    public function testARefusedCallChangesNothing(callable $call): void
    {
        $test = self::test()->http(maxBodySize: '2mib', connectTimeout: '5s');

        try {
            $call($test);
            $this->fail('the call was accepted');
        } catch (ConfigException) {
        }

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['max_body_size' => '2mib', 'connect_timeout' => '5s'], $array['http']);
    }

    // --- Step::timeout() ---

    public function testStepTimeoutIsTheRequestTimeout(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('A')->post('https://example.com/')->json(['a' => 1])->header('X-A', '1')->timeout('2s');

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $request = self::firstStep($array)['request'] ?? null;
        $this->assertIsArray($request);
        $this->assertSame('2s', $request['timeout']);
        $this->assertSame('timeout', array_key_last($request));
    }

    public function testStepTimeoutTakesADurationAndALaterCallReplacesIt(): void
    {
        $step = (new Step('A'))->get('https://example.com/')->timeout('2s')->timeout(Duration::milliseconds(1500));

        $this->assertSame(['method' => 'GET', 'url' => 'https://example.com/', 'timeout' => '1s500ms'], $step->toArray()['request']);
    }

    public function testStepWithoutTimeoutHasNoTimeoutKey(): void
    {
        $this->assertSame(['method' => 'GET', 'url' => 'https://example.com/'], (new Step('A'))->get('https://example.com/')->toArray()['request']);
    }

    public function testStepTimeoutBeforeTheVerbIsKept(): void
    {
        $step = (new Step('A'))->timeout('3s')->get('https://example.com/');

        $this->assertSame(['method' => 'GET', 'url' => 'https://example.com/', 'timeout' => '3s'], $step->toArray()['request']);
    }

    /**
     * @return array<string, array{Duration|string}>
     */
    public static function badStepTimeouts(): array
    {
        return ['zero' => ['0s'], 'empty' => [''], 'no unit' => ['2'], 'negative' => ['-1s'], 'zero Duration' => [Duration::seconds(0)]];
    }

    #[DataProvider('badStepTimeouts')]
    public function testStepTimeoutThatIsNotAPositiveDurationIsRefused(Duration|string $timeout): void
    {
        $step = (new Step('A'))->get('https://example.com/');

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'A': timeout() must be a positive duration like '30s' or '5m'");

        $step->timeout($timeout);
    }

    // --- Step::discardBody() ---

    public function testDiscardBodyWritesTrueAfterOncePerVu(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $scenario->step('A')->get('https://example.com/')->oncePerVu()->discardBody()->checkStatus(200);
        $scenario->step('B')->get('https://example.com/');

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $step = self::firstStep($array);
        $this->assertTrue($step['discard_body']);
        $this->assertSame(['once_per_vu', 'discard_body'], array_slice(array_keys($step), -2));
    }

    public function testDiscardBodyFalseIsWrittenToKeepTheBodyUnderDiscardBodies(): void
    {
        $test = VoltTest::create('T')->http(discardBodies: true);
        $test->scenario('S')->step('A')->get('https://example.com/')->discardBody(false);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertFalse(self::firstStep($array)['discard_body']);
    }

    public function testStepWithoutDiscardBodyHasNoKey(): void
    {
        $this->assertArrayNotHasKey('discard_body', (new Step('A'))->get('https://example.com/')->toArray());
    }

    public function testALaterDiscardBodyCallReplacesIt(): void
    {
        $step = (new Step('A'))->get('https://example.com/')->checkBodyContains('ok')->discardBody()->discardBody(false);

        $this->assertFalse($step->toArray()['discard_body']);
    }

    /**
     * @return array<string, array{callable(Step): Step, string}>
     */
    public static function bodyReaders(): array
    {
        return [
            'checkBodyEquals' => [static fn (Step $s): Step => $s->checkBodyEquals('OK'), 'checks[0] (a body check with equals)'],
            'checkBodyContains' => [static fn (Step $s): Step => $s->checkBodyContains('ok'), 'checks[0] (a body check with contains)'],
            'checkBodyNotContains' => [static fn (Step $s): Step => $s->checkBodyNotContains('error'), 'checks[0] (a body check with not_contains)'],
            'checkBodyMatches' => [static fn (Step $s): Step => $s->checkBodyMatches('^ok$'), 'checks[0] (a body check with matches)'],
            'checkJson' => [static fn (Step $s): Step => $s->checkJson('status', 'ok'), 'checks[0] (a json check)'],
            'checkJsonExists' => [static fn (Step $s): Step => $s->checkJsonExists('id'), 'checks[0] (a json check)'],
            'checkJsonCount' => [static fn (Step $s): Step => $s->checkJsonCount('items', atLeast: 1), 'checks[0] (a json check)'],
            'checkHtmlExists' => [static fn (Step $s): Step => $s->checkHtmlExists('h1'), 'checks[0] (an html check)'],
            'checkHtmlText' => [static fn (Step $s): Step => $s->checkHtmlText('h1', 'Shop'), 'checks[0] (an html check)'],
            'assert' => [static fn (Step $s): Step => $s->assert('status == 200', 'ok'), 'checks[0] (an assert check)'],
            'assert after another check' => [static fn (Step $s): Step => $s->checkStatus(200)->assert('status == 200', 'ok'), 'checks[1] (an assert check)'],
            'assert before another check' => [static fn (Step $s): Step => $s->assert('status == 200', 'ok')->checkStatus(200), 'checks[0] (an assert check)'],
            'extractJson' => [static fn (Step $s): Step => $s->extractJson('id', 'id'), 'extract[0] (a json extractor)'],
            'extractRegex' => [static fn (Step $s): Step => $s->extractRegex('id', 'id=([0-9]+)'), 'extract[0] (a regex extractor)'],
            'extractHtml' => [static fn (Step $s): Step => $s->extractHtml('title', 'h1'), 'extract[0] (an html extractor)'],
            'a body reader after other checks' => [
                static fn (Step $s): Step => $s->checkStatus(200)->checkBodySize(below: '1mb')->checkBodyContains('ok'),
                'checks[2] (a body check with contains)',
            ],
            'a check before an extractor' => [
                static fn (Step $s): Step => $s->extractJson('id', 'id')->checkJsonExists('id'),
                'checks[0] (a json check)',
            ],
        ];
    }

    /**
     * @param callable(Step): Step $reader
     */
    #[DataProvider('bodyReaders')]
    public function testDiscardBodyIsRefusedOnAStepThatReadsTheBody(callable $reader, string $what): void
    {
        $step = $reader((new Step('A'))->get('https://example.com/'))->discardBody();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'A': discardBody() cannot be combined with {$what}, which reads the response body; remove one of them");

        $step->toArray();
    }

    /**
     * @param callable(Step): Step $reader
     */
    #[DataProvider('bodyReaders')]
    public function testDiscardBodyBeforeTheReaderIsRefusedToo(callable $reader, string $what): void
    {
        $test = VoltTest::create('T');
        $reader($test->scenario('S')->step('A')->get('https://example.com/')->discardBody());

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("discardBody() cannot be combined with {$what}");

        $test->toJson();
    }

    /**
     * @param callable(Step): Step $reader
     */
    #[DataProvider('bodyReaders')]
    public function testDiscardBodyFalseIsAllowedOnAStepThatReadsTheBody(callable $reader): void
    {
        $step = $reader((new Step('A'))->get('https://example.com/'))->discardBody(false);

        $this->assertFalse($step->toArray()['discard_body']);
    }

    public function testDiscardBodyMessageLeavesOutTheLabel(): void
    {
        $step = (new Step('A'))->get('https://example.com/')->checkBodyContains('zz-sentinel')->discardBody();

        try {
            $step->toArray();
            $this->fail('the step was written');
        } catch (ConfigException $e) {
            $this->assertStringNotContainsString('zz-sentinel', $e->getMessage());
        }
    }

    public function testDiscardBodyIsAllowedWithChecksAndExtractorsThatDoNotReadTheBody(): void
    {
        $step = (new Step('A'))->get('https://example.com/')
            ->checkStatus(200)
            ->checkStatusNot(500)
            ->checkHeader('Content-Type', 'text/html')
            ->checkHeaderExists('ETag')
            ->checkBodySize(below: '1mb')
            ->checkBodyEmpty()
            ->checkResponseTime(below: '500ms')
            ->checkFinalUrlContains('/done')
            ->checkCookieExists('session')
            ->extractHeader('etag', 'ETag')
            ->extractCookie('session', 'session')
            ->discardBody();

        $array = $step->toArray();
        $this->assertTrue($array['discard_body']);
        $checks = $array['checks'];
        $this->assertIsArray($checks);
        $this->assertCount(9, $checks);
    }

    /**
     * @param array<string, mixed> $array
     *
     * @return array<array-key, mixed>
     */
    private static function firstStep(array $array): array
    {
        $scenarios = $array['scenarios'] ?? null;
        self::assertIsArray($scenarios);
        $scenario = $scenarios[0] ?? null;
        self::assertIsArray($scenario);
        $steps = $scenario['steps'] ?? null;
        self::assertIsArray($steps);
        $step = $steps[0] ?? null;
        self::assertIsArray($step);

        return $step;
    }

    private static function test(): VoltTest
    {
        $test = VoltTest::create('T');
        $test->scenario('S')->step('A')->get('https://example.com/');

        return $test;
    }
}
