<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalServer;
use Tests\Support\Terminal;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\ProcessManager;
use VoltTest\ProgressStream;
use VoltTest\Result\LiveLine;
use VoltTest\Result\LiveText;
use VoltTest\VoltTest;

/**
 * Holds the line of a running test to the words of the engine Composer installed. It reads some of
 * them from the engine's log, so a new engine can change them.
 */
#[Group('engine-smoke')]
class EngineLiveLineSmokeTest extends TestCase
{
    private ?LocalServer $server = null;

    protected function tearDown(): void
    {
        $this->server?->stop();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testEachPartOfARun(): void
    {
        $slow = $this->serve('server.php') . '/slow?ms=';
        $test = VoltTest::create('Smoke')->load(Load::constant(virtualUsers: 1, duration: '4s', stopGrace: '20s'));
        $test->scenario('Seed')->runOnce()->step('Seed')->get($slow . '1600');
        // Two requests of the load, and the second one ends after it.
        $test->scenario('Buyer')->step('Page')->get($slow . '2800');
        $test->scenario('Clean up')->teardown()->step('Clean up')->get($slow . '1600');

        $this->assertInOrder([
            '~^starting$~',
            '~^runOnce\(\) is running, 1s$~',
            '~^1s of 4s~',
            '~^[2-4]s of 4s, 1 user, [01] requests? per second, 0 failed$~',
            '~^time is up, waiting for the last user, 19s at most, 0 failed$~',
            '~^teardown\(\) is running, 1s$~',
        ], $this->lines($test));
    }

    public function testTheLastUsersOfScenariosWithTheirOwnLoad(): void
    {
        $url = $this->serve('server.php');
        $test = VoltTest::create('Smoke');
        $test->scenario('Short')->load(Load::constant(virtualUsers: 1, duration: '1s', stopGrace: '5s'))->step('Page')->get($url . '/')->thinkTime('50ms');
        $test->scenario('Long')->load(Load::constant(virtualUsers: 1, duration: '2s', stopGrace: '20s'))->step('Page')->get($url . '/slow?ms=3500');

        // The local server answers one request at a time, so both users can wait. The engine gives the end
        // as a time in whole seconds.
        $this->assertInOrder(['~^[01]s of 2s~', '~^time is up, waiting for the last (?:user|2 users), (?:19|20)s at most, 0 failed$~'], $this->lines($test));
    }

    public function testAnEndThatNobodyWaitsFor(): void
    {
        $url = $this->serve('server.php');
        $test = VoltTest::create('Smoke')->load(Load::stages(initialVirtualUsers: 1, rampDownGrace: '1s', stopGrace: '1s')->rampTo(2, over: '1s')->hold('1s'));
        $test->scenario('Buyer')->step('Page')->get($url . '/')->thinkTime('20ms');
        $lines = $this->lines($test);

        $this->assertInOrder(['~^starting$~', '~^0s of 2s$~', '~^1s of 2s~'], $lines);
        $this->assertSame([], preg_grep('~runOnce|teardown|limit|stopping~', $lines));
    }

    public function testEachPartOfACloudRun(): void
    {
        $url = $this->serve('cloud.php');
        $run = sprintf('%08x-4b1d-4e8a-9c2f-1a2b3c4d5e6f', time());
        $test = VoltTest::create('Smoke');
        $test->scenario('Buyer')->step('Page')->get('https://example.com/');

        $process = $this->manager()->startCloud(
            ['--cloud', '--attach', $run, '--output', 'json', '--progress', 'jsonl', '--cloud-timeout', '30s'],
            $test->toJson(),
            ['VOLTTEST_API_KEY' => 'vt_localsmoketest', 'VOLTTEST_CLOUD_BASE_URL' => $url]
        );
        [$live, $written] = self::line(cloud: true);
        $stream = new ProgressStream(live: $live);
        do {
            $running = $process->isRunning();
            $stream->write($process->getIncrementalErrorOutput());
            $live->tick();
            usleep(20000);
        } while ($running);
        // The end comes with the results here, so there was no time to show it.
        usleep(100_000);
        $live->tick();

        $this->assertSame(0, $process->getExitCode(), $stream->errorText());
        $this->assertInOrder([
            '~^waiting for the cloud$~',
            '~^servers are starting$~',
            '~^servers are starting, 1s$~',
            '~^running in the cloud$~',
            '~^running in the cloud, 1s$~',
            '~^the run has ended, reading the results$~',
        ], $written());
    }

    // --- helpers ---

    private function serve(string $fixture): string
    {
        $this->server = new LocalServer(__DIR__ . '/fixtures/' . $fixture);
        $this->server->start();

        return $this->server->url();
    }

    /**
     * Runs the test and returns each text its line had.
     *
     * @return list<string>
     */
    private function lines(VoltTest $test): array
    {
        $payload = (new \ReflectionMethod($test, 'runPayload'))->invoke($test);
        $this->assertIsArray($payload);
        [$live, $written] = self::line();
        $live->tick();

        $this->assertTrue($this->manager()->execute($payload, live: $live)->passed());

        return $written();
    }

    /**
     * A line that moves. open() gives none here, because this is PHPUnit.
     *
     * @return array{LiveLine, \Closure(): list<string>} the line, and what returns each text it had
     */
    private static function line(bool $cloud = false): array
    {
        $stream = tmpfile();
        self::assertIsResource($stream);

        return [
            new LiveLine(new LiveText('Smoke', $cloud, hrtime(true) / 1e9), $stream, moves: true),
            static fn (): array => str_replace('Smoke: ', '', Terminal::lines((string) stream_get_contents($stream, -1, 0))),
        ];
    }

    private function manager(): ProcessManager
    {
        $path = dirname(__DIR__) . '/vendor/bin/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test');
        $this->assertFileExists($path, 'Run composer install to download the engine');

        return new ProcessManager($path);
    }

    /**
     * @param list<string> $patterns
     * @param list<string> $lines
     */
    private function assertInOrder(array $patterns, array $lines): void
    {
        $at = 0;
        foreach ($patterns as $pattern) {
            while ($at < count($lines) && preg_match($pattern, $lines[$at]) !== 1) {
                $at++;
            }
            $this->assertLessThan(count($lines), $at, "No line matches {$pattern}, or it came too early:\n" . implode("\n", $lines));
        }
    }
}
