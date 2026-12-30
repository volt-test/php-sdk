<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\ProgressStream;

/**
 * What the SDK reads from the engine's events: progress windows, and the stop state (started,
 * aborting and completed).
 */
class ProgressStreamTest extends TestCase
{
    public function testEventsSetTheStopState(): void
    {
        $stream = new ProgressStream();
        $stream->write('{"event":"started","time":"2026-12-19T10:00:00Z"}' . "\n");
        $this->assertSame([true, false, false], self::state($stream));

        $stream->write('{"event":"aborting","reason":"threshold"}' . "\n" . '{"event":"aborting","reason":"signal"}' . "\n");
        $this->assertSame([true, true, false], self::state($stream));
        $this->assertSame('threshold', $stream->abortReason());

        $stream->write('{"event":"completed"}' . "\n");
        $this->assertSame([true, true, true], self::state($stream));
    }

    public function testPartialEdgeWindowsAreDeliveredAsIs(): void
    {
        $stream = new ProgressStream();
        $stream->write(
            // 20 ms, closed before any virtual user started.
            self::window('2026-12-20T08:12:07.98Z', '2026-12-20T08:12:08Z', 'load', 0, 0)
            . self::window('2026-12-20T08:12:12Z', '2026-12-20T08:12:13Z', 'load', 2, 88)
            // 0.3 ms: its elapsed is only 0.3 ms past the previous window's.
            . self::window('2026-12-20T08:12:13Z', '2026-12-20T08:12:13.0003Z', 'grace', 0, 0)
        );

        $progress = $stream->takeProgress();

        $this->assertSame([20.0, 5020.0, 5020.3], array_map(fn ($p) => $p->elapsed->toMilliseconds(), $progress));
        $this->assertSame([0, 2, 0], array_map(fn ($p) => $p->activeVirtualUsers, $progress));
        $this->assertSame(['load', 'load', 'grace'], array_map(fn ($p) => $p->phase, $progress));
        $this->assertSame([0, 88, 0], array_map(fn ($p) => $p->requests, $progress));
        $this->assertNull($progress[2]->p95);
    }

    public function testLineCutBetweenTwoWritesIsOneWindow(): void
    {
        $stream = new ProgressStream();
        $line = self::window('2026-12-20T08:12:12Z', '2026-12-20T08:12:13Z', 'load', 2, 88);
        $half = intdiv(strlen($line), 2);

        $stream->write(substr($line, 0, $half));
        $this->assertSame([], $stream->takeProgress());

        $stream->write(substr($line, $half));
        $this->assertSame([88], array_map(fn ($p) => $p->requests, $stream->takeProgress()));
        $this->assertSame('', $stream->errorText());
    }

    #[DataProvider('eventsThatAreNotStrings')]
    public function testEventThatIsNotAStringIsIgnored(string $value): void
    {
        $stream = new ProgressStream();

        $stream->write('{"event":' . $value . ',"reason":"signal"}' . "\n");

        $this->assertSame([false, false, false], self::state($stream));
        $this->assertNull($stream->abortReason());
        $this->assertSame('', $stream->errorText());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function eventsThatAreNotStrings(): array
    {
        return ['true' => ['true'], 'zero' => ['0'], 'null' => ['null'], 'array' => ['["started"]']];
    }

    /**
     * files/engine-log.json: what the public 2.0.0-preview.3 engine wrote to its log for one failing
     * request in a runOnce() or teardown() scenario, and what is left of it. Each address has the
     * user bob, the password PW9... and the token TOK9..., except the one of "no such host".
     *
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function engineLogs(): iterable
    {
        $logs = json_decode((string) file_get_contents(__DIR__ . '/files/engine-log.json'), true);
        self::assertIsArray($logs);
        foreach ($logs as $name => $log) {
            self::assertIsArray($log);
            yield (string) $name => [self::lines($log['engine'] ?? null), self::lines($log['shown'] ?? null)];
        }
    }

    /**
     * @param list<string> $engine
     * @param list<string> $shown
     */
    #[DataProvider('engineLogs')]
    public function testErrorTextShowsNoSecretOfAnAddress(array $engine, array $shown): void
    {
        foreach (['log events' => self::log(...$engine), 'plain lines' => implode("\n", $engine) . "\n"] as $as => $written) {
            $stream = new ProgressStream();
            $stream->write($written);

            $this->assertSame(implode("\n", $shown), $stream->errorText(), $as);
            $this->assertDoesNotMatchRegularExpression('/bob|PW9|TOK9/', $stream->errorText());
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function moreRequests(): array
    {
        return [
            'a method from a definition' => ['step "S": get /pay?t=TOK9: http_500', 'step "S": get /pay?...: http_500'],
            'an address in the name of the step' => [
                'step "http://bob:PW9@h/x": GET http://h/y: http_500',
                'step "http://h/x": GET http://h/y: http_500',
            ],
            'the same without a reason' => ['step "http://bob:PW9@h/x": GET http://h/y', 'step "http://h/x": GET http://...'],
            'a path without a reason' => ['step "S": GET /pay?t=TOK9', 'step "S": GET /pay?...'],
            'more than one place for the reason' => ['step "S": GET http://bob:PW9: a@h/x: http_500', 'step "S": GET http://h/x: http_500'],
        ];
    }

    #[DataProvider('moreRequests')]
    public function testRequestShowsNoSecret(string $engine, string $shown): void
    {
        $stream = new ProgressStream();

        $stream->write(self::log('teardown scenario "L" failed: ' . $engine));

        $this->assertSame('teardown scenario "L" failed: ' . $shown, $stream->errorText());
    }

    public function testAddressIsCleanedBeforeALineIsCut(): void
    {
        $stream = new ProgressStream();

        $stream->write(self::log('run_once scenario "L" failed: step "S": GET http://bob:' . str_repeat('PW9', 3000) . '@h/x: http_500'));

        $this->assertSame('run_once scenario "L" failed: step "S": GET http://h/x: http_500', $stream->errorText());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function linesOfTheEngine(): iterable
    {
        foreach ([
            'Engine error: test failed (engine status FAILED)', 'Error: test definition: name: is required', 'Error writing the result: disk full',
            'run_once scenarios done; starting the load', 'teardown scenario "L" failed: no iteration', 'Running teardown scenario "L"',
            'Run failed: x', 'Run aborted: x', 'Load duration reached: 1 virtual user', 'repeat until at step 2: x', 'foreach at step 2: x',
            'Received signal: interrupt', 'The test did not stop within 5s', 'WARNING: x', 'panic: x', 'fatal error: out of memory', 'runtime: out of memory',
            'goroutine 1 [running]:', 'SIGQUIT: quit',
        ] as $line) {
            yield strtok($line, ':') . '' => [$line];
        }
    }

    #[DataProvider('linesOfTheEngine')]
    public function testLineOfTheEngineIsNotAPartOfTheAddressBeforeIt(string $line): void
    {
        $stream = new ProgressStream();

        $stream->write(self::log('run_once scenario "L" failed: step "S": GET http://bob:PW9a', $line));

        // The address was cut, so nothing shows whether "PW9a" is a password or a port.
        $this->assertSame('run_once scenario "L" failed: step "S": GET http://...' . "\n" . $line, $stream->errorText());
    }

    public function testRestOfAnAddressThatLooksLikeALineOfTheEngineIsHidden(): void
    {
        foreach (['Error: ', 'Running ', 'Received '] as $start) {
            $stream = new ProgressStream();

            $stream->write(self::log(
                'run_once scenario "L" failed: step "S": GET http://bob:PW1',
                $start . 'PW2@h/500?token=TOK9: net/url: invalid control character in URL; the load did not start',
                'Engine error: x'
            ));

            $this->assertSame(
                'run_once scenario "L" failed: step "S": GET http://h/500?...: invalid control character in URL; the load did not start' . "\nEngine error: x",
                $stream->errorText()
            );
        }
    }

    public function testRestOfAnAddressWithoutItsStartIsHidden(): void
    {
        $stream = new ProgressStream();

        $stream->write(self::log('PW9b@h/x: net/url: invalid control character in URL', 'x', 'PW9b@h/x: expression_error in only_if: y: z'));

        $this->assertSame("...: net/url: invalid control character in URL\nx\n...: expression_error in only_if: y: z", $stream->errorText());
    }

    public function testAddressWithoutAnEndStaysHidden(): void
    {
        $stream = new ProgressStream();

        $stream->write(self::log('GET http://bob:PW9a', ...array_fill(0, 100, str_repeat('PW9', 1000)), ...['PW9@h/x: http_500']));

        $this->assertSame('GET http://...', $stream->errorText());
    }

    /**
     * The engine writes a block a line at a time, and each line of a body is a log event of its own.
     *
     * @return array<string, array{0: list<string>, 1: string, 2?: bool}> the log, what is kept of it with
     *                                                                debug on, and whether a part is left out
     */
    public static function debugLogs(): array
    {
        $end = '===================';
        $failed = 'run_once scenario "L" failed: step "S": GET http://h/x: http_500';

        return [
            'killed behind a block' => [['=== Response Received ===', 'Body           : PW9', 'Headers        : map[X:[PW9]]', $end], ''],
            'killed in a body that looks like an error' => [
                ['=== Step ===', 'VU             : 1', $end, '=== Prepared Request ===', 'Body           : a1', 'Engine error: PW9', 'PW9'],
                '',
            ],
            'two virtual users at the same time' => [
                ['=== Prepared Request ===', '=== Prepared Request ===', 'Body           : a1', $end, 'Engine error: PW9'],
                '',
            ],
            'a body with the line that ends a block' => [
                ['=== Prepared Request ===', 'Body           : a1', $end, 'Engine error: PW9', $end, '=== Executing Request ===', $end],
                '',
            ],
            'more ends than starts' => [[$end, $end, '=== Step ===', 'Engine error: PW9'], ''],
            'a line that is not in a block' => [['Load duration reached: PW9'], ''],
            'an error behind the load' => [['=== Step ===', $end, 'Engine error: disk full'], 'Engine error: disk full'],
            'an error before the load' => [
                ['Running run_once scenario "L"', $failed . '; the load did not start', 'Engine error: test failed', $failed],
                "Running run_once scenario \"L\"\n{$failed}; the load did not start\nEngine error: test failed\n{$failed}",
                false,
            ],
            'an address with a line break in it' => [
                ['run_once scenario "L" failed: step "S": GET http://bob:PW9', 'PW9@h/x: expression_error in only_if: x'],
                'run_once scenario "L" failed: step "S": GET http://h/x: expression_error in only_if: x',
                false,
            ],
            'a request before a block' => [['run_once scenario "L" failed: step "S": GET http://h/PW9: x', '=== Step ===', $end], ''],
        ];
    }

    /**
     * @param list<string> $log
     */
    #[DataProvider('debugLogs')]
    public function testDebugModeKeepsOnlyTheErrorsOfTheEngine(array $log, string $kept, bool $leftOut = true): void
    {
        $stream = new ProgressStream(debug: true);
        $stream->write(self::log(...$log));

        $this->assertSame($kept, $stream->errorText());
        $this->assertSame($leftOut, $stream->leftOut());

        $stream = new ProgressStream();
        $stream->write(self::log(...$log));
        $this->assertFalse($stream->leftOut());
        $this->assertNotSame('', $stream->errorText());
    }

    public function testDebugModeKeepsEachErrorOfTheEngine(): void
    {
        $errors = [
            'Engine error: x', 'Error: test definition: x', 'run_once scenario "L" failed: x', 'teardown scenario "L" failed: x',
            'Running run_once scenario "L"', 'Running teardown scenario "L"', 'Error building x', 'Error waiting x', 'Error writing x', 'Error closing x',
            'Error starting x', 'Error initializing x', 'Error decoding x', 'Error reporting x', 'Error stopping x', 'The test did not stop within 5s',
        ];
        $stream = new ProgressStream(debug: true);
        $stream->write(self::log(...$errors));
        $this->assertSame(implode("\n", $errors), $stream->errorText());
        $this->assertFalse($stream->leftOut());

        // Not the engine's own words, or in the middle of a line.
        $stream->write(self::log('=== Step ===', '===================', 'Error: x', 'Error x', 'x Engine error: x'));
        $this->assertSame('', $stream->errorText());
    }

    public function testDebugModeLeavesOutAnEventThatWasCut(): void
    {
        foreach (['{"event":"log","message":"Body           : PW9', ' { "event" : "log", "message": "X-Key: PW9', '{"eve'] as $cut) {
            $stream = new ProgressStream(debug: true);
            $stream->write("panic: x\n" . $cut);
            $stream->finish();
            $this->assertSame('panic: x', $stream->errorText());
            $this->assertTrue($stream->leftOut());

            $stream = new ProgressStream();
            $stream->write("panic: x\n" . $cut);
            $stream->finish();
            $this->assertSame("panic: x\n" . trim($cut), $stream->errorText());
            $this->assertFalse($stream->leftOut());
        }
    }

    public function testDebugModeKeepsPlainLines(): void
    {
        $stream = new ProgressStream(debug: true);

        $stream->write(self::log('=== Step ===') . "panic: x\n" . self::log('Body           : PW9', '===================') . "goroutine 1 [running]:\n");

        $this->assertSame("panic: x\ngoroutine 1 [running]:", $stream->errorText());
        $this->assertTrue($stream->leftOut());
    }

    public function testTextWithoutAnAddressStays(): void
    {
        $stream = new ProgressStream();
        $stream->write("\n  EOF while reading a/b?c#d@e: x\nusage: volt-test \"x\"\n");
        $this->assertSame("EOF while reading a/b?c#d@e: x\nusage: volt-test \"x\"", $stream->errorText());

        $lines = [str_repeat('x', 4100), 'last'];
        $stream = new ProgressStream();
        $stream->write(implode("\n", $lines) . "\n");
        $this->assertSame('...' . str_repeat('x', 3992) . "...\nlast", $stream->errorText());

        $stream = new ProgressStream();
        $stream->write(self::log(...array_map(static fn (int $i): string => "line {$i}", range(1, 25))));
        $this->assertSame(implode("\n", array_map(static fn (int $i): string => "line {$i}", range(6, 25))), $stream->errorText());
    }

    private static function log(string ...$messages): string
    {
        return implode('', array_map(
            static fn (string $message): string => json_encode(['event' => 'log', 'message' => $message], JSON_THROW_ON_ERROR) . "\n",
            $messages
        ));
    }

    /**
     * @return list<string>
     */
    private static function lines(mixed $lines): array
    {
        self::assertIsArray($lines);

        return array_map(static fn (mixed $line): string => is_string($line) ? $line : self::fail('Not a line of text'), array_values($lines));
    }

    /**
     * A window event shaped like the engine's; one with no requests has no percentiles.
     */
    private static function window(string $start, string $end, string $phase, int $users, int $requests): string
    {
        $event = [
            'event' => 'window',
            'time' => $end,
            'window_start' => $start,
            'window_end' => $end,
            'phase' => $phase,
            'active_virtual_users' => $users,
            'total_requests' => $requests,
            'failed_requests' => 0,
            'requests_per_second' => (float) $requests,
            'error_rate' => 0,
        ];
        if ($requests > 0) {
            $event['percentiles'] = ['p50' => 1.756, 'p95' => 2.289, 'p99' => 13.055];
        }

        return json_encode($event, JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @return array{bool, bool, bool}
     */
    private static function state(ProgressStream $stream): array
    {
        return [$stream->started(), $stream->aborting(), $stream->completed()];
    }
}
