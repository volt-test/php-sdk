<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalServer;
use VoltTest\Data\Data;
use VoltTest\Engine;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

/**
 * Real runs of the engine Composer installed in vendor/bin, against a local `php -S` server that
 * logs each request's target: vars() on the test and a scenario, Data::json() rows, and run()'s env.
 */
#[Group('engine-smoke')]
class EngineVarsDataSmokeTest extends TestCase
{
    private LocalServer $server;

    private string $dataFile;

    protected function setUp(): void
    {
        parent::setUp();
        ErrorHandler::register();

        $this->dataFile = sys_get_temp_dir() . '/volt-test-users-' . bin2hex(random_bytes(6)) . '.json';
        $this->server = new LocalServer();
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        if (is_file($this->dataFile)) {
            unlink($this->dataFile);
        }
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testVarsOfBothLevelsAndEveryJsonRowReachTheServer(): void
    {
        file_put_contents($this->dataFile, json_encode([
            ['email' => 'ada@example.com', 'qty' => 1],
            ['email' => 'bob@example.com', 'qty' => 2],
        ], JSON_THROW_ON_ERROR));
        $test = VoltTest::create('Vars and JSON data')->engine(self::engine());
        // One virtual user takes the rows in file order, the next one on each iteration.
        $test->load(Load::constant(virtualUsers: 1, duration: '1s'));
        // currency is set on the test only, channel at both levels, and qty is a key of each row too.
        $test->vars(['currency' => 'EUR', 'channel' => 'from-test', 'qty' => 'from-var']);
        $test->scenario('Shop')->vars(['channel' => 'from-scenario'])->data(Data::json($this->dataFile, mode: Data::SEQUENTIAL))
            ->step('Buy')
            ->get($this->server->url() . '/buy?email=${email}&qty=${qty}&channel=${channel}&currency=${currency}')
            ->thinkTime('20ms')
            ->checkStatus(200);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertTrue($result->passed());
        $queries = $this->queriesTo('/buy');
        $this->assertGreaterThanOrEqual(3, count($queries), 'Too few requests to see both rows and the first again');
        foreach ($queries as $i => $query) {
            $row = $i % 2 === 0 ? ['email' => 'ada@example.com', 'qty' => '1'] : ['email' => 'bob@example.com', 'qty' => '2'];
            $this->assertSame($row + ['channel' => 'from-scenario', 'currency' => 'EUR'], $query, "Request {$i}");
        }
    }

    public function testAKeyARowLacksIsEmptyAndAVarIsNoFallbackForIt(): void
    {
        file_put_contents($this->dataFile, json_encode([
            ['id' => 1, 'coupon' => 'SAVE10'],
            ['id' => 2],
        ], JSON_THROW_ON_ERROR));
        $test = VoltTest::create('Rows with different keys')->engine(self::engine());
        $test->load(Load::constant(virtualUsers: 1, duration: '1s'));
        $test->vars(['coupon' => 'FROM-VAR']);
        $test->scenario('Shop')->data(Data::json($this->dataFile, mode: Data::SEQUENTIAL))
            ->step('Cart')
            ->get($this->server->url() . '/cart?id=${id}&coupon=${coupon}&filled=${coupon|default:"NONE"}')
            ->thinkTime('20ms')
            ->checkStatus(200);

        $result = $test->run();

        $this->assertTrue($result->passed());
        $queries = $this->queriesTo('/cart');
        $this->assertGreaterThanOrEqual(3, count($queries), 'Too few requests to see both rows and the first again');
        foreach ($queries as $i => $query) {
            $expected = $i % 2 === 0
                ? ['id' => '1', 'coupon' => 'SAVE10', 'filled' => 'SAVE10']
                : ['id' => '2', 'coupon' => '', 'filled' => 'NONE'];
            $this->assertSame($expected, $query, "Request {$i}");
        }
    }

    public function testEnvValuesReachTheEngine(): void
    {
        $env = ['TOKEN' => 'SENTINELTOKEN', 'NAME' => 'SENTINELNAME-é'];
        $test = VoltTest::create('Env values')->engine(self::engine());
        // Long enough for an OS that takes a second or two to refuse a connection.
        $test->load(Load::constant(virtualUsers: 1, duration: '3s'));
        $scenario = $test->scenario('Shop')->thinkTime('50ms');
        // NAME is URL-encoded because php -S refuses a request line with a raw é.
        $scenario->step('Buy')->get($this->server->url() . '/buy?token=${env.TOKEN}&name=${env.NAME|urlencode}')->checkStatus(200);
        // Nothing listens on port 1.
        $scenario->step('Refused')->get('http://127.0.0.1:1/refused?token=${env.TOKEN}&name=${env.NAME}')->checkStatus(200);

        $result = $test->run(env: $env);

        $queries = $this->queriesTo('/buy');
        $this->assertNotEmpty($queries, 'No request reached the server');
        foreach ($queries as $i => $query) {
            $this->assertSame(['token' => $env['TOKEN'], 'name' => $env['NAME']], $query, "Request {$i}");
        }
        // Both kinds of request are in the result, and neither shows a value.
        $this->assertSame(0, $result->scenario('Shop')->step('Buy')->failedRequests);
        $this->assertGreaterThan(0, $result->scenario('Shop')->step('Refused')->failedRequests);
        $this->assertStringContainsString('/refused?token=', implode("\n", array_column($result->errors, 'message')));
        $this->assertStringNotContainsString('SENTINEL', $result->toJson());
    }

    /**
     * The decoded query of each request to $path, in order: the server handles one at a time.
     *
     * @return list<array<array-key, mixed>>
     */
    private function queriesTo(string $path): array
    {
        $log = $this->server->logFile();
        $this->assertNotNull($log);
        clearstatcache(true, $log);
        preg_match_all('/^request: [A-Z]+ (\S+?)\r?$/m', (string) file_get_contents($log), $matches);
        $queries = [];
        foreach ($matches[1] as $target) {
            if (parse_url($target, PHP_URL_PATH) !== $path) {
                continue;
            }
            parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
            $queries[] = $query;
        }

        return $queries;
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
