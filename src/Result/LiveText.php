<?php

namespace VoltTest\Result;

use VoltTest\ProgressStream;

/**
 * What a running test is doing, as one line of ASCII behind its name. Reads the engine's events, and
 * shows nothing the engine wrote except its numbers. The line is for people: its words can change in
 * any version. Every time here is in seconds on the same monotonic clock.
 *
 * @internal
 */
final class LiveText
{
    /** One less than the usual 80, because some terminals wrap after the last column. */
    public const TERMINAL_WIDTH = 79;

    private const NAME_LIMIT = 100;

    // Seconds. The first and the last window can be a few milliseconds long, and their rate says nothing.
    private const FULL_WINDOW = 0.9;

    private const CLOUD_STARTING = ['pending', 'provisioning', 'starting', 'ready'];

    private const CLOUD_ENDED = ['completed', 'failed', 'aborted', 'stopped'];

    private bool $started = false;

    private bool $stopping = false;

    private bool $limit = false;

    private ?float $runOnceAt = null;

    private ?float $loadAt = null;

    private ?float $teardownAt = null;

    // How long the load runs, and how long its last users then get, in seconds.
    private ?float $duration = null;

    private ?float $grace = null;

    private bool $timeIsUp = false;

    // The latest time at which the last users, or the stop of a cloud run, end.
    private ?float $endsBy = null;

    private ?int $users = null;

    private ?float $rate = null;

    private int $failed = 0;

    /** @var 'starting'|'running'|'ended'|null */
    private ?string $cloudStatus = null;

    private float $cloudStatusAt = 0.0;

    private bool $sawCloudStart = false;

    public function __construct(private readonly string $name, private readonly bool $cloud, private readonly float $openedAt)
    {
    }

    /**
     * Takes an event of any shape: one it can't read changes nothing.
     */
    public function event(string $name, #[\SensitiveParameter] \stdClass $event, float $now): void
    {
        $message = $event->message ?? null;
        match ($name) {
            'started' => $this->started($event->load ?? null, $now),
            'window' => $this->window($event, $now),
            'aborting' => $this->aborting($event, $now),
            'log' => is_string($message) ? ($this->cloud ? $this->cloudLog($message, $now) : $this->log($message, $event, $now)) : null,
            default => null,
        };
    }

    /**
     * PHP got a stop signal.
     */
    public function stop(): void
    {
        $this->stopping = true;
    }

    /**
     * Whether a log file gets a line before the first minute is over: the load is planned to take
     * $seconds or more, or a cloud run is on its way.
     */
    public function isWorthALine(float $seconds): bool
    {
        return $this->cloud
            ? in_array($this->cloudStatus, ['starting', 'running'], true)
            : $this->loadAt !== null && $this->duration >= $seconds;
    }

    /**
     * Example: "Checkout: 1m 05s of 5m, 50 users, 48 requests per second, 2 failed"
     *
     * @param int|null $width the most bytes, and so columns, of the line; its name gets shorter to fit
     */
    public function line(float $now, ?int $width = null): string
    {
        $text = ': ' . ($this->cloud ? $this->cloudRun($now) : $this->localRun($now));
        $name = Line::clean($this->name);
        $room = $width === null ? self::NAME_LIMIT : $width - strlen($text);

        return (strlen($name) <= $room ? $name : ResultText::cut($name, max(0, $room - 3))) . $text;
    }

    private function started(mixed $load, float $now): void
    {
        $this->started = true;
        if ($this->runOnceAt === null) {
            $this->loadAt ??= $now;
        }
        if ($load instanceof \stdClass) {
            $this->duration = self::seconds($load->duration_ms ?? null);
            $this->grace = self::seconds($load->stop_grace_ms ?? null);
        }
    }

    private function window(\stdClass $event, float $now): void
    {
        $failed = $event->failed_requests ?? null;
        $this->failed += is_int($failed) ? max(0, $failed) : 0;

        $users = $event->active_virtual_users ?? null;
        if (! is_int($users) || $users < 0) {
            return;
        }
        if ($this->timeIsUp) {
            // Windows arrive a second or two late: one from before the end still counts users that have left.
            if ($users > 0 && ($event->phase ?? null) === 'grace') {
                $this->users = $users;
            }

            return;
        }
        // A runOnce() scenario has requests but no users, and users start a little after the load.
        if ($users === 0 && $this->users === null) {
            return;
        }
        $this->users = $users;
        // Should the engine not have said that runOnce() is done.
        $this->loadAt ??= $now;

        $rate = $event->requests_per_second ?? null;
        $start = ProgressStream::time($event->window_start ?? null);
        $end = ProgressStream::time($event->window_end ?? null);
        if ((is_int($rate) || is_float($rate)) && $start !== null && $end !== null && self::between($start, $end) >= self::FULL_WINDOW) {
            $this->rate = (float) $rate;
        }
    }

    private function aborting(\stdClass $event, float $now): void
    {
        if (($event->reason ?? null) === 'threshold') {
            $this->limit = true;

            return;
        }
        $this->stopping = true;
        $grace = self::seconds($event->grace_ms ?? null);
        $this->endsBy = $grace === null ? null : $now + $grace;
    }

    private function log(#[\SensitiveParameter] string $message, \stdClass $event, float $now): void
    {
        if (str_starts_with($message, 'Running run_once scenario ')) {
            $this->runOnceAt ??= $now;
            $this->loadAt = null;
        } elseif (str_starts_with($message, 'run_once scenarios done')) {
            $this->loadAt = $now;
        } elseif (str_starts_with($message, 'Running teardown scenario ')) {
            $this->teardownAt ??= $now;
        } elseif (preg_match('~^Load duration reached: ([1-9]\d*) virtual users?\b(?:.* until (\S+) at the latest)?~', $message, $match) === 1) {
            $this->timeIsUp = true;
            $this->users = (int) $match[1];
            // A time of day when scenarios have their own load, each with its own grace.
            $said = ProgressStream::time($event->time ?? null);
            $until = ProgressStream::time($match[2] ?? null);
            $left = $said !== null && $until !== null ? self::between($said, $until) : $this->grace;
            $this->endsBy = $left === null ? null : $now + $left;
        }
    }

    private function cloudLog(#[\SensitiveParameter] string $message, float $now): void
    {
        if (preg_match('~^run \S+ is ([a-z]+)~', $message, $match) !== 1) {
            return;
        }
        $status = match (true) {
            in_array($match[1], self::CLOUD_STARTING, true) => 'starting',
            $match[1] === 'running' => 'running',
            in_array($match[1], self::CLOUD_ENDED, true) => 'ended',
            default => null,
        };
        $this->sawCloudStart = $this->sawCloudStart || $status === 'starting';
        if ($status !== $this->cloudStatus) {
            $this->cloudStatus = $status;
            $this->cloudStatusAt = $now;
        }
    }

    private function localRun(float $now): string
    {
        return match (true) {
            $this->stopping => 'stopping',
            ! $this->started => 'starting',
            $this->teardownAt !== null => 'teardown() is running' . self::since($this->teardownAt, $now),
            $this->limit => 'stopped early by a limit',
            $this->loadAt === null => 'runOnce() is running' . self::since($this->runOnceAt ?? $now, $now),
            $this->timeIsUp => 'time is up, waiting for the last ' . ($this->users === 1 ? 'user' : $this->users . ' users')
                . $this->atMost($now) . ', ' . $this->failed . ' failed',
            default => $this->load($now - $this->loadAt),
        };
    }

    private function load(float $ran): string
    {
        // No "5m of 5m" for long: without the engine's word for it, nothing says that the time is up.
        $text = $this->duration === null || $ran >= $this->duration + 1
            ? 'running for ' . self::time($ran)
            : self::time(min($ran, $this->duration)) . ' of ' . self::time(ceil($this->duration));
        if ($this->users === null) {
            return $text;
        }
        $text .= ', ' . $this->users . ($this->users === 1 ? ' user' : ' users');
        if ($this->rate !== null) {
            $rate = number_format($this->rate, 0, '.', '');
            $text .= ', ' . $rate . ($rate === '1' ? ' request' : ' requests') . ' per second';
        }

        return $text . ', ' . $this->failed . ' failed';
    }

    private function cloudRun(float $now): string
    {
        $since = self::since($this->cloudStatusAt, $now);

        return match (true) {
            // Before the stop, because an ended run is not stopped any more.
            $this->cloudStatus === 'ended' => 'the run has ended, reading the results' . $since,
            $this->stopping => 'stopping the cloud run' . $this->atMost($now),
            $this->cloudStatus === 'starting' => 'servers are starting' . $since,
            // It ran before the wait() began, so nobody knows here for how long.
            $this->cloudStatus === 'running' && ! $this->sawCloudStart => 'running in the cloud' . self::since($this->cloudStatusAt, $now, 'waited '),
            $this->cloudStatus === 'running' => 'running in the cloud' . $since,
            default => 'waiting for the cloud' . self::since($this->openedAt, $now),
        };
    }

    private function atMost(float $now): string
    {
        $left = $this->endsBy === null ? 0.0 : ceil($this->endsBy - $now);

        return $left <= 0 ? '' : ', ' . self::time($left) . ' at most';
    }

    private static function since(float $at, float $now, string $word = ''): string
    {
        return $now - $at < 1 ? '' : ', ' . $word . self::time($now - $at);
    }

    /**
     * "45s", "1m 05s" or "5m".
     */
    private static function time(float $seconds): string
    {
        $seconds = (int) $seconds;
        $rest = $seconds % 60;

        return $seconds < 60 ? $seconds . 's' : intdiv($seconds, 60) . 'm' . ($rest === 0 ? '' : sprintf(' %02ds', $rest));
    }

    private static function seconds(mixed $ms): ?float
    {
        return is_int($ms) && $ms > 0 ? $ms / 1000 : null;
    }

    private static function between(\DateTimeImmutable $from, \DateTimeImmutable $to): float
    {
        return (float) $to->format('U.u') - (float) $from->format('U.u');
    }
}
