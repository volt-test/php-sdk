<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\RawServer;
use VoltTest\Engine;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\Result\Result;
use VoltTest\VoltTest;

/**
 * Real runs of the engine Composer installed in vendor/bin, against a local server that logs each
 * request's header lines as received: preset cookies, clearCookies(), header lists and host().
 */
#[Group('engine-smoke')]
class EngineCookiesHeadersSmokeTest extends TestCase
{
    private RawServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        ErrorHandler::register();

        $this->server = new RawServer();
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testCookiesHeaderListsAndHostReachTheServer(): void
    {
        $url = $this->server->url();
        $test = VoltTest::create('Cookies and headers')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 1, duration: '1s'));
        // jar is also the name of the cookie /set-cookie sets, which wins over the preset while kept.
        $test->cookies(['p' => 'test', 't' => 'test', 'jar' => 'preset']);
        $scenario = $test->scenario('Shop')->cookies(['p' => 'scenario', 's' => 'scenario'])->thinkTime('50ms');
        // The server never sets p, t or s, so these show the presets' own order.
        $scenario->step('Scenario wins')->get($url . '/scenario-wins');
        $scenario->step('Step wins')->get($url . '/step-wins')->cookies(['p' => 'step']);
        $scenario->step('Set')->get($url . '/set-cookie');
        $scenario->step('Kept')->get($url . '/kept');
        $scenario->step('Cleared')->get($url . '/cleared')->clearCookies();
        $scenario->step('Headers')->get($url . '/headers')->header('X-Rep', ['a', 'b'])->host('shop.example.test');

        $result = $test->run();

        $this->assertInstanceOf(Result::class, $result);
        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertSame(0, $result->summary->failedRequests, 'A request failed');
        $requests = $this->requestsByPath();
        foreach (['/scenario-wins', '/step-wins', '/set-cookie', '/kept', '/cleared', '/headers'] as $path) {
            $this->assertNotEmpty($requests[$path] ?? [], "No request reached {$path}");
        }

        // Every iteration, so an assertion that holds for the first only fails.
        foreach ($requests['/scenario-wins'] as $headers) {
            $this->assertSame([['jar', 'preset'], ['p', 'scenario'], ['s', 'scenario'], ['t', 'test']], self::sortedCookies($headers));
        }
        foreach ($requests['/step-wins'] as $headers) {
            $this->assertSame([['jar', 'preset'], ['p', 'step'], ['s', 'scenario'], ['t', 'test']], self::sortedCookies($headers));
        }
        // The response's jar cookie replaces the preset of that name, sent once.
        foreach ($requests['/kept'] as $headers) {
            $this->assertSame([['jar', 'from-response'], ['p', 'scenario'], ['s', 'scenario'], ['t', 'test']], self::sortedCookies($headers));
        }
        // The response's cookie is dropped; the presets are still sent.
        foreach ($requests['/cleared'] as $headers) {
            $this->assertSame([['jar', 'preset'], ['p', 'scenario'], ['s', 'scenario'], ['t', 'test']], self::sortedCookies($headers));
        }
        foreach ($requests['/headers'] as $headers) {
            $this->assertSame(['a', 'b'], self::values($headers, 'X-Rep'), 'X-Rep is not two header lines, a then b');
            $this->assertSame(['shop.example.test'], self::values($headers, 'Host'));
        }
    }

    /**
     * Each request's header lines, by path, in the order the requests arrived.
     *
     * @return array<string, list<list<string>>>
     */
    private function requestsByPath(): array
    {
        $byPath = [];
        foreach ($this->server->requests() as $request) {
            $target = explode(' ', $request['request'])[1] ?? '';
            $byPath[(string) parse_url($target, PHP_URL_PATH)][] = $request['headers'];
        }

        return $byPath;
    }

    /**
     * The value of each header line named $name in any case, one per line, in order.
     *
     * @param list<string> $headers
     *
     * @return list<string>
     */
    private static function values(array $headers, string $name): array
    {
        $values = [];
        foreach ($headers as $line) {
            $colon = strpos($line, ':');
            if ($colon !== false && strcasecmp(substr($line, 0, $colon), $name) === 0) {
                $values[] = trim(substr($line, $colon + 1));
            }
        }

        return $values;
    }

    /**
     * Every cookie of every Cookie line as [name, value], sorted by name; a name sent twice shows twice.
     *
     * @param list<string> $headers
     *
     * @return list<array{string, string}>
     */
    private static function sortedCookies(array $headers): array
    {
        $cookies = [];
        foreach (self::values($headers, 'Cookie') as $line) {
            foreach (explode(';', $line) as $pair) {
                [$name, $value] = array_pad(explode('=', trim($pair), 2), 2, '');
                $cookies[] = [$name, $value];
            }
        }
        usort($cookies, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return $cookies;
    }

    /**
     * The engine Composer installed. Fails rather than skips, so a CI job without it can't pass.
     */
    private static function engine(): Engine
    {
        $path = dirname(__DIR__) . '/vendor/bin/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test');
        if (! is_file($path)) {
            self::fail("No engine at {$path}: run composer install to download the engine");
        }

        return Engine::at($path);
    }
}
