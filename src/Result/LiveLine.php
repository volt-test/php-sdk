<?php

namespace VoltTest\Result;

/**
 * Shows on stderr that a test is running: one line that changes in a terminal, and now and then a new
 * line in a log file. The run never depends on it: it doesn't wait for a stderr that takes nothing,
 * and after an error of its own it is off.
 *
 * @internal
 */
final class LiveLine
{
    private const LOOK_EVERY = 0.1;

    // Seconds: a log file gets a first line for a load that takes this long, and then a line this often.
    private const LOG_FROM = 30.0;

    private const LOG_EVERY = 60.0;

    // Bytes. POSIX calls a pipe ready for a write when it has room for this many, and macOS does.
    private const WRITE_LIMIT = 512;

    // Bytes of a link. A longer one is left out, because a link that was cut opens nothing.
    private const LINK_LIMIT = 250;

    /** @var \Closure(): float */
    private readonly \Closure $clock;

    private bool $off = false;

    private string $shown = '';

    private float $lookedAt = -INF;

    private ?float $loggedAt = null;

    private bool $logged = false;

    private bool $downloadLogged = false;

    /**
     * @param LiveText $text on the same clock as $clock
     * @param mixed $stream an open stream; one that was closed since gets nothing
     * @param bool $moves whether $stream is a terminal, which shows one line that changes
     * @param string|null $link the page of a cloud run, for a log file
     * @param (\Closure(): float)|null $clock seconds; null is the monotonic clock
     */
    public function __construct(
        private readonly LiveText $text,
        private readonly mixed $stream,
        private readonly bool $moves,
        private readonly ?string $link = null,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? self::now(...);
    }

    /**
     * The line of a run that starts now, or null where nothing should be written: in a web request, in
     * a PHPUnit or Pest test, and without a stderr. Writes nothing yet.
     */
    public static function open(string $name, bool $cloud = false, ?string $link = null): ?self
    {
        // PHPUnit makes an error of anything on stderr when a test runs in a process of its own.
        if (ResultPrinter::$muted || PHP_SAPI !== 'cli' || ! defined('STDERR') || ! is_resource(STDERR)
            || class_exists('PHPUnit\Framework\TestCase', false)) {
            return null;
        }

        $moves = self::moves(
            stream_isatty(STDERR),
            (string) getenv('TERM'),
            (string) getenv('CI'),
            PHP_OS_FAMILY !== 'Windows' || sapi_windows_vt100_support(STDERR)
        );

        return new self(new LiveText($name, $cloud, self::now()), STDERR, $moves, $link);
    }

    /**
     * Whether stderr shows one line that changes. Otherwise it gets lines as a log file does.
     */
    public static function moves(bool $terminal, string $term, string $ci, bool $codes): bool
    {
        return $terminal && $codes && $term !== 'dumb' && in_array($ci, ['', '0', 'false'], true);
    }

    /**
     * Takes an event of the engine, of any shape. tick() shows it.
     */
    public function event(string $name, #[\SensitiveParameter] \stdClass $event): void
    {
        if ($this->off) {
            return;
        }

        try {
            $this->text->event($name, $event, ($this->clock)());
        } catch (\Error) {
            $this->turnOff();
        }
    }

    /**
     * Writes the line when it is time to. Call it often.
     *
     * @param bool $stopping whether PHP got a stop signal
     */
    public function tick(bool $stopping = false): void
    {
        if ($this->off) {
            return;
        }

        try {
            $now = ($this->clock)();
            if ($now - $this->lookedAt < self::LOOK_EVERY) {
                return;
            }
            $this->lookedAt = $now;
            if ($stopping) {
                $this->text->stop();
            }
            $this->moves ? $this->show($this->text->line($now, LiveText::TERMINAL_WIDTH)) : $this->log($now);
            // Only \Error, so a mistake in here ends the line and not the run. An exception is from a
            // signal handler of the app, which PHP can call at any time, and it has to get out.
        } catch (\Error) {
            $this->turnOff();
        }
    }

    /**
     * @param int $done bytes so far
     * @param int $total bytes of the file, 0 while that is unknown
     */
    public function download(string $version, string $platform, int $done, int $total): void
    {
        if ($this->off) {
            return;
        }

        try {
            $text = 'Downloading the VoltTest engine ' . $version;
            if ($this->moves) {
                // The answer before a redirect is a few bytes long.
                $this->show($text . ($total < 1_000_000 ? '' : sprintf(', %d of %d MB', round($done / 1e6), round($total / 1e6))));

                return;
            }
            $this->downloadLogged = $this->downloadLogged || $this->write($text . ' for ' . $platform . "\n");
            $this->loggedAt = ($this->clock)();
        } catch (\Error) {
            $this->turnOff();
        }
    }

    /**
     * Takes the line off the terminal. Call it before anything else is printed there.
     */
    public function clear(): void
    {
        if ($this->moves && $this->shown !== '' && $this->write("\r\e[K")) {
            $this->shown = '';
        }
    }

    private function show(string $text): void
    {
        // Without line wrap, so a narrow window cuts the line and doesn't start another one.
        if ($text !== $this->shown && $this->write("\r\e[?7l" . $text . "\e[K\e[?7h")) {
            $this->shown = $text;
        }
    }

    private function log(float $now): void
    {
        $this->loggedAt ??= $now;
        $isFirst = ! $this->logged && $this->text->isWorthALine(self::LOG_FROM);
        if (! $isFirst && $now - $this->loggedAt < self::LOG_EVERY) {
            return;
        }

        $link = $this->logged ? '' : Line::clean((string) $this->link);
        if ($this->write($this->text->line($now) . ($link === '' || strlen($link) > self::LINK_LIMIT ? '' : ', see ' . $link) . "\n")) {
            $this->logged = true;
            $this->loggedAt = $now;
        }
    }

    /**
     * @return bool false when stderr takes nothing now
     */
    private function write(string $bytes): bool
    {
        if (! is_resource($this->stream) || strlen($bytes) > self::WRITE_LIMIT) {
            return false;
        }

        // A closed pipe gives a warning, and the app's own error handler can throw on one, also with "@".
        set_error_handler(static fn (): bool => true);

        try {
            // A write to a full pipe or a stopped terminal would hold up the run. Never with a
            // non-blocking stderr instead: the shell and other programs share that setting. Windows
            // can't tell for a pipe or a console.
            if (PHP_OS_FAMILY !== 'Windows') {
                $read = $except = null;
                $write = [$this->stream];
                if (stream_select($read, $write, $except, 0) !== 1) {
                    return false;
                }
            }

            return fwrite($this->stream, $bytes) === strlen($bytes);
        } finally {
            restore_error_handler();
        }
    }

    private function turnOff(): void
    {
        $this->clear();
        $this->off = true;
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
