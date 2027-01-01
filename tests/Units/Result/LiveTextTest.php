<?php

namespace Tests\Units\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Result\LiveText;

/**
 * What the line of a running test says, from recorded streams of the engine and from made-up events.
 */
class LiveTextTest extends TestCase
{
    private const STREAMS = __DIR__ . '/../files/live/';

    // Seconds between two looks at the line of a recorded stream.
    private const LOOK_EVERY = 0.5;

    /**
     * @return array<string, array{string, bool, list<string>}>
     */
    public static function streams(): array
    {
        return [
            'runOnce() and teardown()' => ['run-once-teardown', false, [
                'starting',
                'runOnce() is running',
                'runOnce() is running, 1s',
                'runOnce() is running, 2s',
                '0s of 4s',
                '1s of 4s',
                '2s of 4s',
                '2s of 4s, 2 users, 15 requests per second, 0 failed',
                '3s of 4s, 2 users, 15 requests per second, 0 failed',
                '3s of 4s, 2 users, 20 requests per second, 0 failed',
                'teardown() is running',
                'teardown() is running, 1s',
                'teardown() is running, 2s',
            ]],
            // The request of runOnce() is in the first window, which has no users.
            'a runOnce() that takes no time' => ['quick-run-once', false, [
                'starting',
                '0s of 2s',
                '1s of 2s',
            ]],
            // At 2.01 s the time is up, and then windows from before that arrive.
            'the last users' => ['waiting', false, [
                'starting',
                '0s of 2s',
                '1s of 2s',
                'time is up, waiting for the last 3 users, 6s at most, 0 failed',
                'time is up, waiting for the last 3 users, 5s at most, 0 failed',
                'time is up, waiting for the last 3 users, 4s at most, 0 failed',
            ]],
            // A window from before the end still has 5 users.
            'scenarios with their own load' => ['scenario-loads', false, [
                'starting',
                '0s of 3s',
                '1s of 3s',
                '2s of 3s, 5 users, 0 failed',
                'time is up, waiting for the last 3 users, 28s at most, 0 failed',
                'time is up, waiting for the last 3 users, 27s at most, 0 failed',
            ]],
            'users that leave one by one' => ['users-leave', false, [
                'starting',
                '0s of 2s',
                '1s of 2s',
                'time is up, waiting for the last 3 users, 30s at most, 0 failed',
                'time is up, waiting for the last 3 users, 29s at most, 0 failed',
                'time is up, waiting for the last 3 users, 28s at most, 0 failed',
                'time is up, waiting for the last 3 users, 27s at most, 0 failed',
                'time is up, waiting for the last user, 27s at most, 0 failed',
            ]],
            'stages' => ['stages', false, [
                'starting',
                '0s of 4s',
                '1s of 4s',
                '2s of 4s',
                '3s of 4s, 2 users, 2 requests per second, 0 failed',
                'time is up, waiting for the last 4 users, 4s at most, 0 failed',
            ]],
            'no duration' => ['no-duration', false, [
                'starting',
                'running for 0s',
                'running for 1s',
                'running for 2s',
                'running for 3s, 5 users, 0 requests per second, 0 failed',
            ]],
            'a limit ends it' => ['limit', false, [
                'starting',
                '0s of 20s',
                'teardown() is running',
                'teardown() is running, 1s',
                'teardown() is running, 2s',
            ]],
            'Ctrl-C' => ['ctrl-c', false, [
                'starting',
                '0s of 4s',
                '1s of 4s',
                '2s of 4s, 5 users, 0 failed',
            ]],
            'a cloud run' => ['cloud', true, [
                'waiting for the cloud',
                'servers are starting',
                ...self::seconds('servers are starting, %ds', 1, 8),
                'running in the cloud',
                ...self::seconds('running in the cloud, %ds', 1, 5),
            ]],
            'a cloud run that already ran' => ['cloud-already-running', true, [
                'waiting for the cloud',
                'running in the cloud',
                ...self::seconds('running in the cloud, waited %ds', 1, 5),
            ]],
            'Ctrl-C in a cloud run' => ['cloud-ctrl-c', true, [
                'waiting for the cloud',
                'servers are starting',
                ...self::seconds('servers are starting, %ds', 1, 8),
                'running in the cloud',
            ]],
        ];
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('streams')]
    public function testTheLineOfARecordedRun(string $file, bool $cloud, array $expected): void
    {
        $text = new LiveText('Checkout', $cloud, 0.0);
        $events = self::recorded($file);
        $end = max(array_column($events, 0));
        $seen = [];

        for ($now = 0.0; $now < $end; $now += self::LOOK_EVERY) {
            foreach ($events as $i => [$at, $name, $event]) {
                if ($at <= $now) {
                    $text->event($name, $event, $at);
                    unset($events[$i]);
                }
            }
            $line = $text->line($now);
            if ($line !== end($seen)) {
                $seen[] = $line;
            }
        }

        $this->assertSame(array_map(static fn (string $line): string => 'Checkout: ' . $line, $expected), $seen);
    }

    public function testAStoppedCloudRunSaysHowLongItCanStillTake(): void
    {
        $text = new LiveText('Checkout', true, 0.0);
        foreach (self::recorded('cloud-ctrl-c') as [$at, $name, $event]) {
            $text->event($name, $event, $at);
            if ($name === 'aborting') {
                break;
            }
        }

        $this->assertSame('Checkout: stopping the cloud run, 35s at most', $text->line(10.01));
        $this->assertSame('Checkout: stopping the cloud run, 30s at most', $text->line(15.5));
        $this->assertSame('Checkout: stopping the cloud run', $text->line(45.5));
    }

    public function testAnEndedCloudRunIsNotBeingStopped(): void
    {
        $text = new LiveText('Checkout', true, 0.0);
        self::log($text, 'run 7f3c2a9e is running', 1.0);
        self::log($text, 'run 7f3c2a9e is completed', 5.0);
        $text->stop();

        $this->assertSame('Checkout: the run has ended, reading the results', $text->line(5.5));
        $this->assertSame('Checkout: the run has ended, reading the results, 5s', $text->line(10.5));
    }

    public function testACloudRunThatIsBeingStoppedBeforeTheEngineSaysSo(): void
    {
        $text = new LiveText('Checkout', true, 0.0);
        self::log($text, 'run 7f3c2a9e is running', 1.0);
        $text->stop();

        $this->assertSame('Checkout: stopping the cloud run', $text->line(3.0));
    }

    public function testALimitWithoutATeardown(): void
    {
        $text = self::started(['duration_ms' => 20000]);
        self::window($text, 4, 4, 4);
        $text->event('aborting', (object) ['reason' => 'threshold'], 2.0);

        $this->assertSame('Checkout: stopped early by a limit', $text->line(3.0));
    }

    public function testAStopOnThisMachine(): void
    {
        $stopped = self::started(['duration_ms' => 20000]);
        $stopped->stop();
        $signal = self::started(['duration_ms' => 20000]);
        $signal->event('aborting', (object) ['reason' => 'signal', 'grace_ms' => 10000], 2.0);
        $unknown = self::started(['duration_ms' => 20000]);
        $unknown->event('aborting', (object) ['reason' => 'moon'], 2.0);

        foreach ([$stopped, $signal, $unknown] as $text) {
            $this->assertSame('Checkout: stopping', $text->line(3.0));
        }
    }

    public function testOneUserAndOneRequest(): void
    {
        $text = self::started(['duration_ms' => 300000]);
        self::window($text, 1, 1, 0);

        $this->assertSame('Checkout: 1m 05s of 5m, 1 user, 1 request per second, 0 failed', $text->line(65.0));
    }

    public function testFailedRequestsAddUp(): void
    {
        $text = self::started(['duration_ms' => 300000]);
        self::window($text, 50, 48, 2);
        self::window($text, 50, 51, 3);

        $this->assertSame('Checkout: 3s of 5m, 50 users, 51 requests per second, 5 failed', $text->line(3.0));
    }

    /**
     * The first window can be a few milliseconds long, and its rate says nothing.
     */
    public function testTheRateOfAPartOfASecondIsNotShown(): void
    {
        $text = self::started(['duration_ms' => 300000]);
        self::window($text, 50, 5, 1, rate: 188.6, seconds: 0.026);
        $this->assertSame('Checkout: 2s of 5m, 50 users, 1 failed', $text->line(2.0));

        self::window($text, 50, 48, 0);
        self::window($text, 50, 20, 0, rate: 500.0, seconds: 0.04);
        $this->assertSame('Checkout: 4s of 5m, 50 users, 48 requests per second, 1 failed', $text->line(4.0));
    }

    public function testUsersCanBeZeroOnceThereWereSome(): void
    {
        $text = self::started(['duration_ms' => 300000]);
        self::window($text, 0, 1, 0);
        $this->assertSame('Checkout: 2s of 5m', $text->line(2.0));

        self::window($text, 2, 4, 0);
        self::window($text, 0, 3, 0);
        $this->assertSame('Checkout: 4s of 5m, 0 users, 3 requests per second, 0 failed', $text->line(4.0));
    }

    public function testTheLastUsersAreNeverNone(): void
    {
        $text = self::started(['duration_ms' => 4000, 'stop_grace_ms' => 30000]);
        self::log($text, 'Load duration reached: 3 virtual users finishing their iterations, for up to 30s (stop_grace)', 4.0);
        $text->event('window', (object) ['phase' => 'grace', 'active_virtual_users' => 2, 'failed_requests' => 1], 5.0);
        $text->event('window', (object) ['phase' => 'grace', 'active_virtual_users' => 0, 'failed_requests' => 1], 6.0);

        $this->assertSame('Checkout: time is up, waiting for the last 2 users, 28s at most, 2 failed', $text->line(6.0));
    }

    // --- words of another engine ---

    public function testWithoutTheEndOfTheLoadItDoesNotSayThatTheTimeIsUp(): void
    {
        $text = self::started(['duration_ms' => 4000, 'stop_grace_ms' => 30000]);
        self::window($text, 3, 10, 0);
        self::log($text, 'The load has ended: 3 virtual users left', 4.0);

        $this->assertSame('Checkout: 4s of 4s, 3 users, 10 requests per second, 0 failed', $text->line(4.9));
        $this->assertSame('Checkout: running for 5s, 3 users, 10 requests per second, 0 failed', $text->line(5.0));
    }

    public function testUsersEndRunOnceWhenTheEngineDoesNotSayIt(): void
    {
        $text = new LiveText('Checkout', false, 0.0);
        self::log($text, 'Running run_once scenario "Seed"', 0.0);
        $text->event('started', (object) ['load' => (object) ['duration_ms' => 20000]], 0.0);
        self::window($text, 0, 1, 0);
        $this->assertSame('Checkout: runOnce() is running, 3s', $text->line(3.0));

        self::log($text, 'On with the load', 3.0);
        self::window($text, 2, 9, 0, at: 5.0);
        $this->assertSame('Checkout: 1s of 20s, 2 users, 9 requests per second, 0 failed', $text->line(6.0));
    }

    public function testRunOnceCanBeReportedAfterTheStart(): void
    {
        $text = self::started(['duration_ms' => 20000]);
        self::log($text, 'Running run_once scenario "Seed"', 0.1);
        self::log($text, 'Running run_once scenario "Seed more"', 2.0);

        $this->assertSame('Checkout: runOnce() is running, 2s', $text->line(2.5));
    }

    public function testAnUnknownCloudStatus(): void
    {
        $text = new LiveText('Checkout', true, 0.0);
        self::log($text, 'run 7f3c2a9e is starting', 1.0);
        self::log($text, 'run 7f3c2a9e is paused', 5.0);

        $this->assertSame('Checkout: waiting for the cloud, 8s', $text->line(8.0));
    }

    public function testNothingElseOfTheEngineChangesTheLine(): void
    {
        $text = self::started(['duration_ms' => 20000]);
        foreach ([
            'WARNING: metrics channel full, dropping metric from VU 1',
            'GET https://bob:secret@example.com/?token=abc: http_500',
            'teardown scenario "Clean" failed: http_500',
            'Load duration reached: 0 virtual users finishing their iterations, for up to 6s (stop_grace)',
            ' Load duration reached: 3 virtual users finishing their iterations',
            'run 7f3c2a9e is running',
            '',
        ] as $message) {
            self::log($text, $message, 1.0);
        }
        $text->event('moon', new \stdClass(), 1.0);

        $this->assertSame('Checkout: 2s of 20s', $text->line(2.0));
    }

    public function testNothingTheEngineWritesIsShown(): void
    {
        $text = new LiveText('Checkout', false, 0.0);
        $text->event('started', (object) ['name' => 'SECRET', 'load' => (object) ['mode' => 'SECRET', 'duration_ms' => 20000]], 0.0);
        foreach (['Running run_once scenario "SECRET"', 'run_once scenarios done; starting the load SECRET', 'Load duration reached: 3 virtual users SECRET, until SECRET at the latest', 'Running teardown scenario "SECRET"'] as $message) {
            self::log($text, $message, 1.0);
            $this->assertStringNotContainsString('SECRET', $text->line(2.0));
        }

        $cloud = new LiveText('Checkout', true, 0.0);
        foreach (['run SECRET is running', 'run SECRET is failed: SECRET'] as $message) {
            self::log($cloud, $message, 1.0);
            $this->assertStringNotContainsString('SECRET', $cloud->line(2.0));
        }
    }

    /**
     * @return array<string, array{string, \stdClass}>
     */
    public static function oddEvents(): array
    {
        $odd = [];
        foreach (['null' => null, 'a text' => 'x', 'a list' => [1], 'an object' => new \stdClass(), 'a large number' => 1e308, 'a negative one' => -5] as $kind => $value) {
            $odd['started: ' . $kind] = ['started', (object) ['load' => $value]];
            $odd['load: ' . $kind] = ['started', (object) ['load' => (object) ['duration_ms' => $value, 'stop_grace_ms' => $value]]];
            $odd['window: ' . $kind] = ['window', (object) [
                'active_virtual_users' => $value, 'total_requests' => $value, 'failed_requests' => $value, 'requests_per_second' => $value,
                'window_start' => $value, 'window_end' => $value, 'phase' => $value,
            ]];
            $odd['aborting: ' . $kind] = ['aborting', (object) ['reason' => $value, 'grace_ms' => $value]];
            $odd['log: ' . $kind] = ['log', (object) ['message' => $value]];
        }

        return $odd;
    }

    #[DataProvider('oddEvents')]
    public function testAnOddEventIsNoProblem(string $name, \stdClass $event): void
    {
        foreach ([false, true] as $cloud) {
            $text = new LiveText('Checkout', $cloud, 0.0);
            $text->event('started', (object) ['load' => (object) ['duration_ms' => 20000]], 0.0);

            $text->event($name, $event, 1.0);

            $this->assertMatchesRegularExpression('~\ACheckout: [a-z0-9][a-z0-9 ,]*\z~', $text->line(2.0));
        }
    }

    // --- the name ---

    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'a line break' => ["Check\r\nout", 'Check  out: '],
            'codes for the terminal' => ["Check\e[2Jout\x07\x7F", 'Check [2Jout  : '],
            'a CI command' => ["Checkout\n::error::x", 'Checkout ::error::x: '],
            'bytes that are no text' => ["Check\xFFout", "Check\u{FFFD}out: "],
            'empty' => ['', ': '],
        ];
    }

    #[DataProvider('names')]
    public function testTheNameIsCleaned(string $name, string $shown): void
    {
        $text = new LiveText($name, false, 0.0);

        $this->assertSame($shown . 'starting', $text->line(0.0));
        $this->assertSame($shown . 'starting', $text->line(0.0, LiveText::TERMINAL_WIDTH));
    }

    public function testALongNameLeavesRoomForTheRest(): void
    {
        foreach ([str_repeat('Checkout ', 40), str_repeat("\u{00e9}", 300), str_repeat("\u{1F6D2}", 100)] as $name) {
            $text = new LiveText($name, false, 0.0);
            $text->event('started', (object) ['load' => (object) ['duration_ms' => 3_599_000]], 0.0);
            self::window($text, 10000, 45678, 45678);

            foreach ([61.0, 3_000.0] as $now) {
                $line = $text->line($now, LiveText::TERMINAL_WIDTH);
                $this->assertLessThanOrEqual(LiveText::TERMINAL_WIDTH, strlen($line));
                $this->assertSame(1, preg_match('/\.\.\.: \d+m.* of 59m 59s, 10000 users, 45678 requests per second, 45678 failed\z/u', $line), $line);
            }
            $this->assertLessThanOrEqual(200, strlen($text->line(61.0)));
        }
    }

    public function testANameThatJustFitsIsNotCut(): void
    {
        $name = str_repeat('x', LiveText::TERMINAL_WIDTH - strlen(': starting'));

        $this->assertSame($name . ': starting', (new LiveText($name, false, 0.0))->line(0.0, LiveText::TERMINAL_WIDTH));
        $this->assertSame(
            substr($name, 0, -3) . '...: starting',
            (new LiveText($name . 'x', false, 0.0))->line(0.0, LiveText::TERMINAL_WIDTH)
        );
    }

    // --- when a log file gets its first line ---

    public function testWhenALogGetsAFirstLine(): void
    {
        $text = new LiveText('Checkout', false, 0.0);
        $this->assertFalse($text->isWorthALine(30.0), 'not started');
        self::log($text, 'Running run_once scenario "Seed"', 0.0);
        $text->event('started', (object) ['load' => (object) ['duration_ms' => 30000]], 0.0);
        $this->assertFalse($text->isWorthALine(30.0), 'runOnce() still runs');
        self::log($text, 'run_once scenarios done; starting the load', 2.0);
        $this->assertTrue($text->isWorthALine(30.0));

        $this->assertFalse(self::started(['duration_ms' => 29999])->isWorthALine(30.0), 'a short test');
        $this->assertFalse(self::started(['duration_ms' => 0])->isWorthALine(30.0), 'no duration');
    }

    public function testWhenTheLogOfACloudRunGetsAFirstLine(): void
    {
        foreach (['provisioning' => true, 'running' => true, 'completed' => false, 'paused' => false] as $status => $worth) {
            $text = new LiveText('Checkout', true, 0.0);
            $this->assertFalse($text->isWorthALine(30.0));
            self::log($text, 'run 7f3c2a9e is ' . $status, 1.0);
            $this->assertSame($worth, $text->isWorthALine(30.0), $status);
        }
    }

    // --- helpers ---

    /**
     * @return non-empty-list<array{float, string, \stdClass}> the seconds, the name and the event
     */
    private static function recorded(string $file): array
    {
        $events = [];
        foreach (file(self::STREAMS . $file . '.jsonl', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            [$at, $json] = explode(' ', $line, 2) + ['', ''];
            $event = json_decode($json);
            self::assertInstanceOf(\stdClass::class, $event);
            self::assertIsString($event->event);
            $events[] = [(float) $at, $event->event, $event];
        }

        return $events === [] ? self::fail($file . '.jsonl holds no events') : $events;
    }

    /**
     * @param array<string, int> $load
     */
    private static function started(array $load): LiveText
    {
        $text = new LiveText('Checkout', false, 0.0);
        $text->event('started', (object) ['load' => (object) $load], 0.0);

        return $text;
    }

    private static function window(LiveText $text, int $users, int $requests, int $failed, ?float $rate = null, float $seconds = 1.0, float $at = 2.0): void
    {
        $start = new \DateTimeImmutable('2027-01-01T20:00:00Z');
        $text->event('window', (object) [
            'window_start' => $start->format('Y-m-d\TH:i:s.u\Z'),
            'window_end' => $start->modify('+' . (int) ($seconds * 1_000_000) . ' microseconds')->format('Y-m-d\TH:i:s.u\Z'),
            'phase' => 'load',
            'active_virtual_users' => $users,
            'total_requests' => $requests,
            'failed_requests' => $failed,
            'requests_per_second' => $rate ?? $requests,
        ], $at);
    }

    private static function log(LiveText $text, string $message, float $at): void
    {
        $text->event('log', (object) ['message' => $message], $at);
    }

    /**
     * @return list<string>
     */
    private static function seconds(string $line, int $from, int $to): array
    {
        return array_map(static fn (int $s): string => sprintf($line, $s), range($from, $to));
    }
}
