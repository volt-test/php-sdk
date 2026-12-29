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
