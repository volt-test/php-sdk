<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * http(followRedirects:, maxRedirects:, version:) and Step::followRedirects().
 */
class HttpRedirectsTest extends TestCase
{
    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testHttpWithEveryRedirectArgumentEmitsTheHttpObject(): void
    {
        $test = self::test()->http(followRedirects: false, maxRedirects: 5, version: '1.1');

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['follow_redirects' => false, 'max_redirects' => 5, 'version' => '1.1'], $array['http']);
        // Right before the scenarios, so the flat http_* keys keep their place.
        $keys = array_keys($array);
        $this->assertSame(['http', 'scenarios'], array_slice($keys, -2));
    }

    /**
     * @return array<string, array{bool|null, int|null, string|null, array<string, mixed>}>
     */
    public static function singleArguments(): array
    {
        return [
            'followRedirects true' => [true, null, null, ['follow_redirects' => true]],
            'followRedirects false' => [false, null, null, ['follow_redirects' => false]],
            'maxRedirects' => [null, 1, null, ['max_redirects' => 1]],
            'version' => [null, null, '1.1', ['version' => '1.1']],
        ];
    }

    /**
     * @param array<string, mixed> $http
     */
    #[DataProvider('singleArguments')]
    public function testHttpEmitsOnlyTheArgumentsGiven(?bool $follow, ?int $max, ?string $version, array $http): void
    {
        $test = self::test()->http(followRedirects: $follow, maxRedirects: $max, version: $version);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame($http, $array['http']);
    }

    public function testNoRedirectArgumentEmitsNoHttpKey(): void
    {
        $test = self::test()->http(timeout: '10s', idleTimeout: '20s', debug: true);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertArrayNotHasKey('http', $array);
        $this->assertStringNotContainsString('"http"', $test->toJson());
    }

    public function testFollowRedirectsFalseWithMaxRedirectsIsKept(): void
    {
        // The contract reads a test-level max_redirects even when follow_redirects is false: a step can follow again.
        $test = self::test()->http(followRedirects: false, maxRedirects: 3);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['follow_redirects' => false, 'max_redirects' => 3], $array['http']);
    }

    public function testLaterHttpCallKeepsArgumentsItLeavesOut(): void
    {
        $test = self::test()
            ->http(followRedirects: false, maxRedirects: 4, version: '1.1')
            ->http(maxRedirects: 2);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['follow_redirects' => false, 'max_redirects' => 2, 'version' => '1.1'], $array['http']);
    }

    public function testHttpReachesTheRunPayload(): void
    {
        $test = self::test()->http(followRedirects: false, maxRedirects: 2);

        $payload = json_decode(self::runPayload($test), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame(['follow_redirects' => false, 'max_redirects' => 2], $payload['http']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function badMaxRedirects(): array
    {
        return ['zero' => [0], 'negative' => [-1], 'min int' => [PHP_INT_MIN]];
    }

    #[DataProvider('badMaxRedirects')]
    public function testMaxRedirectsBelowOneIsRefused(int $max): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(sprintf('http() maxRedirects must be 1 or more, got %d; to stop following redirects, use followRedirects: false', $max));

        self::test()->http(maxRedirects: $max);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badVersions(): array
    {
        return ['version 2' => ['2'], '2.0' => ['2.0'], '1.0' => ['1.0'], 'HTTP/1.1' => ['HTTP/1.1'], 'empty' => [''], 'padded' => [' 1.1']];
    }

    #[DataProvider('badVersions')]
    public function testVersionOtherThanOneOneIsRefused(string $version): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("http() version takes only '1.1', which forces HTTP/1.1; leave version out to use HTTP/2 when the server offers it");

        self::test()->http(version: $version);
    }

    public function testARefusedArgumentChangesNothing(): void
    {
        $test = self::test()->http(timeout: '5s', followRedirects: true);

        try {
            $test->http(timeout: '10s', followRedirects: false, maxRedirects: 0);
            $this->fail('maxRedirects 0 was accepted');
        } catch (ConfigException) {
        }

        try {
            $test->http(timeout: '10s', maxRedirects: 3, version: '2');
            $this->fail("version '2' was accepted");
        } catch (ConfigException) {
        }

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame('5s', $array['http_timeout']);
        $this->assertSame(['follow_redirects' => true], $array['http']);
    }

    // --- Step::followRedirects() ---

    public function testStepFollowRedirectsFalseEmitsFollowRedirectsOnly(): void
    {
        $step = self::step()->followRedirects(false);

        $this->assertSame(['follow_redirects' => false], self::added($step));
    }

    public function testStepFollowRedirectsDefaultsToTrue(): void
    {
        $this->assertSame(['follow_redirects' => true], self::added(self::step()->followRedirects()));
    }

    public function testStepFollowRedirectsWithMaxEmitsBoth(): void
    {
        // 1 is the smallest max.
        $this->assertSame(['follow_redirects' => true, 'max_redirects' => 1], self::added(self::step()->followRedirects(true, max: 1)));
    }

    public function testStepRedirectKeysComeAfterThresholdsAndBeforeOncePerVu(): void
    {
        // The contract's field order, so a definition read back writes the same text.
        $step = self::step()->thinkTime('1s')->thresholds(['p95 < 1s'])->oncePerVu()->followRedirects(true, max: 2);

        $this->assertSame(
            ['name', 'request', 'think_time', 'thresholds', 'follow_redirects', 'max_redirects', 'once_per_vu'],
            array_keys($step->toArray())
        );
    }

    public function testLaterStepFollowRedirectsReplacesBothKeys(): void
    {
        // Otherwise max_redirects 3 would stay beside follow_redirects false, which the engine refuses.
        $step = self::step()->followRedirects(true, max: 3)->followRedirects(false);

        $this->assertSame(['follow_redirects' => false], self::added($step));
    }

    public function testStepFollowRedirectsInATestDefinition(): void
    {
        $test = self::test(withStep: false)->http(followRedirects: false);
        $scenario = $test->scenario('S');
        $scenario->step('Old link')->get('https://example.com/old');
        $scenario->step('Login')->get('https://example.com/login')->followRedirects(true, max: 3);

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['follow_redirects' => false], $array['http']);
        $this->assertIsArray($array['scenarios']);
        $this->assertIsArray($array['scenarios'][0]);
        $this->assertIsArray($array['scenarios'][0]['steps']);
        $this->assertIsArray($array['scenarios'][0]['steps'][0]);
        $this->assertArrayNotHasKey('follow_redirects', $array['scenarios'][0]['steps'][0]);
        $this->assertIsArray($array['scenarios'][0]['steps'][1]);
        $this->assertTrue($array['scenarios'][0]['steps'][1]['follow_redirects']);
        $this->assertSame(3, $array['scenarios'][0]['steps'][1]['max_redirects']);
    }

    #[DataProvider('badMaxRedirects')]
    public function testStepMaxBelowOneIsRefused(int $max): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(sprintf("step 'Home': followRedirects() max must be 1 or more, got %d; to stop following redirects, use followRedirects(false)", $max));

        self::step()->followRedirects(true, max: $max);
    }

    public function testStepMaxWithoutFollowingIsRefused(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Home': followRedirects() max only applies when the step follows redirects; leave max out with followRedirects(false)");

        self::step()->followRedirects(false, max: 3);
    }

    public function testRefusedStepFollowRedirectsChangesNothing(): void
    {
        $step = self::step()->followRedirects(true, max: 2);

        try {
            $step->followRedirects(false, max: 1);
            $this->fail('max with followRedirects(false) was accepted');
        } catch (ConfigException) {
        }

        $this->assertSame(['follow_redirects' => true, 'max_redirects' => 2], self::added($step));
    }

    private static function test(bool $withStep = true): VoltTest
    {
        $test = VoltTest::create('Redirects');
        if ($withStep) {
            $test->scenario('S')->step('Home')->get('https://example.com/');
        }

        return $test;
    }

    private static function step(): Step
    {
        return (new Step('Home'))->get('https://example.com/');
    }

    /**
     * The keys followRedirects() added to a plain step.
     *
     * @return array<string, mixed>
     */
    private static function added(Step $step): array
    {
        return array_diff_key($step->toArray(), self::step()->toArray());
    }

    private static function runPayload(VoltTest $test): string
    {
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);
        $test->run();

        return $processManager->getWrittenInput();
    }
}
