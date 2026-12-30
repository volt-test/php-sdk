<?php

namespace Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\LocalServer;
use Tests\Support\StopDriver;
use VoltTest\Engine;
use VoltTest\Exceptions\EngineException;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

/**
 * Signals and the engine Composer installed in vendor/bin, against a local `php -S` server. With
 * the stop rule each run ends with the engine's own document; a killed engine writes none. The
 * server runs in this process, out of the driver's process group, so a group signal doesn't reach it.
 */
#[Group('posix-signals')]
class StopSignalEngineTest extends TestCase
{
    private LocalServer $server;

    private StopDriver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('POSIX signals only');
        }
        if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Needs ext-pcntl and ext-posix');
        }
        $this->server = new LocalServer();
        $this->server->start();
        $this->driver = new StopDriver();
    }

    protected function tearDown(): void
    {
        if (isset($this->driver)) {
            $this->driver->cleanUp();
        }
        if (isset($this->server)) {
            $this->server->stop();
        }
        parent::tearDown();
    }

    public function testGroupSigintReturnsTheStoppedDocument(): void
    {
        $enginePid = $this->startAndWaitForProgress($this->definition());

        $this->driver->signalGroup(SIGINT);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame(130, $report['exit_code']);
        $this->assertSame([], $this->driver->sends());
        $this->assertTrue(StopDriver::waitGone($enginePid, 2), 'The engine still runs');
    }

    public function testSigtermToPhpAloneIsForwardedAndReturnsTheStoppedDocument(): void
    {
        $enginePid = $this->startAndWaitForProgress($this->definition());

        $this->driver->signalPhp(SIGTERM);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame(130, $report['exit_code']);
        $sends = $this->driver->sends();
        $this->assertSame([SIGTERM], array_column($sends, 0));
        $this->assertGreaterThanOrEqual(1.9, $sends[0][1] - $this->driver->signalledAt());
        $this->assertLessThan(3.0, $sends[0][1] - $this->driver->signalledAt());
        $this->assertTrue(StopDriver::waitGone($enginePid, 2), 'The engine still runs');
    }

    public function testGroupSigintWithASlowTeardownIsNotForwarded(): void
    {
        [$mark] = $this->driver->slowMark();
        $definition = $this->definition();
        $definition['scenarios'][] = $this->teardownScenario($mark, 4000);
        $this->startAndWaitForProgress($definition);

        $this->driver->signalGroup(SIGINT);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('stopped', $report['status']);
        $this->assertSame(130, $report['exit_code']);
        // The wind-down outlasted the 2 s gate; the aborting event kept the SDK from forwarding.
        $this->assertIsFloat($report['returned_at']);
        $this->assertGreaterThan(3.5, $report['returned_at'] - $this->driver->signalledAt(), 'The teardown did not run');
        $this->assertSame([], $this->driver->sends());
    }

    public function testGroupSigintDuringATeardownAfterAThresholdAbortKeepsTheAbortedDocument(): void
    {
        [$mark, $markFile] = $this->driver->slowMark();
        $definition = $this->definition();
        $definition['thresholds'] = [['expr' => 'p95 < 1us', 'abort_on_fail' => true]];
        $definition['scenarios'][] = $this->teardownScenario($mark, 6000);
        $this->driver->start(['engine' => 'real', 'binary' => self::binary(), 'definition' => $definition]);
        $enginePid = $this->driver->enginePid();
        // The teardown starts at the abort; the threshold's aborting event follows at the next
        // progress tick, about 1 s later. Signal once it has been read.
        $this->driver->waitForFile($markFile, 20, mark: true);
        usleep(2000000);

        $this->driver->signalGroup(SIGINT);
        $this->driver->wait();

        $report = $this->report();
        $this->assertSame('stopped', $report['outcome'], (string) json_encode($report));
        $this->assertSame('aborted', $report['status']);
        $this->assertSame(1, $report['exit_code']);
        $this->assertSame([], $this->driver->sends(), 'The SDK signalled or killed the engine');
        $this->assertTrue(StopDriver::waitGone($enginePid, 2), 'The engine still runs');
    }

    public function testKilledEngineShowsNoRequestOfTheDebugLog(): void
    {
        $test = VoltTest::create('Killed')->engine(Engine::at(self::binary()))->http(debug: true);
        $test->load(Load::constant(virtualUsers: 2, duration: '20s'));
        $test->scenario('Pay')->step('Pay')->post(str_replace('http://', 'http://bob:PW9@', $this->server->url()) . '/pay?token=TOK9')
            ->bearer('KEY9')->form(['pin' => 'PIN9'])->thinkTime('10ms');
        $killed = false;
        $kill = static function () use (&$killed): void {
            if (! $killed) {
                exec('pgrep -P ' . getmypid() . ' volt-test', $engines);
                self::assertCount(1, $engines);
                $killed = posix_kill((int) $engines[0], SIGKILL);
            }
        };
        // The printed trace has the whole arguments then, whatever php.ini says.
        $ignore = ini_set('zend.exception_ignore_args', '0');
        $length = ini_set('zend.exception_string_param_max_len', '1000000');

        try {
            $test->run($kill);
            $this->fail('run() did not throw');
        } catch (EngineException $e) {
            $this->assertStringStartsWith(
                "The engine was ended by signal 9 (exit code 137) without a complete result. The engine's log is left out, because with http(debug: true)",
                $e->getMessage()
            );
            $this->assertDoesNotMatchRegularExpression('/bob|PW9|TOK9|KEY9|PIN9/', (string) $e);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignore);
            ini_set('zend.exception_string_param_max_len', (string) $length);
        }
    }

    /**
     * Starts the real engine and waits for its first progress window.
     *
     * @param array<string, mixed> $definition
     */
    private function startAndWaitForProgress(array $definition): int
    {
        $mark = $this->driver->file('progress');
        $this->driver->start([
            'engine' => 'real',
            'binary' => self::binary(),
            'definition' => $definition,
            'progress_mark' => $mark,
        ]);
        $pid = $this->driver->enginePid();
        $this->driver->waitForFile($mark, 20, mark: true);

        return $pid;
    }

    /**
     * @return array{schema_version: string, name: string, virtual_users: int, duration: string, thresholds?: list<array<string, mixed>>, scenarios: list<array<string, mixed>>}
     */
    private function definition(): array
    {
        return [
            'schema_version' => '2.0',
            'name' => 'Stop',
            'virtual_users' => 2,
            'duration' => '30s',
            'scenarios' => [[
                'name' => 'Browse',
                'steps' => [[
                    'name' => 'Home',
                    'request' => ['method' => 'GET', 'url' => $this->server->url() . '/'],
                    'think_time' => '20ms',
                ]],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function teardownScenario(string $mark, int $milliseconds): array
    {
        return [
            'name' => 'Clean up',
            'teardown' => true,
            'steps' => [[
                'name' => 'Slow',
                'request' => ['method' => 'GET', 'url' => sprintf('%s/slow?ms=%d&mark=%s', $this->server->url(), $milliseconds, $mark)],
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function report(): array
    {
        $report = $this->driver->report();
        $this->assertNotNull($report, 'PHP died on the signal');

        return $report;
    }

    /**
     * The engine Composer installed. Fails rather than skips, so a CI job without it can't pass.
     */
    private static function binary(): string
    {
        $path = dirname(__DIR__) . '/vendor/bin/volt-test';
        if (! is_file($path)) {
            self::fail("No engine at {$path}: run composer install to download the engine");
        }

        return $path;
    }
}
