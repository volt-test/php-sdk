<?php

namespace VoltTest;

use VoltTest\Result\LiveLine;
use VoltTest\Result\Progress;

/**
 * Reads the engine's stderr during a run: progress events, one JSON object per line, and any
 * plain text such as a usage error. Never throws on what the engine writes.
 *
 * @internal
 */
final class ProgressStream
{
    // Lines of engine text kept for an error message.
    private const RING_SIZE = 20;

    private const LINE_LIMIT = 4000;

    private const MESSAGE_LIMIT = 4000;

    // Longer than any address; the engine cuts its own lines at 64 KiB too.
    private const REQUEST_LIMIT = 65536;

    // How the lines start that can follow a failed request in the engine's text. Any other line there
    // is the rest of an address with a line break in it.
    private const OWN_LINE = '~^(?:Engine error: |Error[: ]|run_once |teardown |Running |Run (?:failed|aborted): '
        . '|Load duration reached: |repeat until at |foreach at |Received |The test did not stop within |WARNING: |panic: |fatal error: |runtime: |goroutine |SIG[A-Z]+: )~';

    // The two reasons the engine gives for a request whose address can have a line break in it.
    private const END_OF_ADDRESS = '~^.*(: (?:net/url: invalid control character in URL|expression_error in ).*)$~s';

    // What is kept of the engine's log with debug on.
    private const OWN_ERROR = '~^(?:Engine error: |Error: test definition: |(?:Running )?(?:run_once|teardown) scenario "'
        . '|Error (?:building|waiting|writing|closing|starting|initializing|decoding|reporting|stopping) |The test did not stop within )~';

    // With debug on, a request or a response is written between these two lines, a line at a time.
    private const BLOCK_START = '~^=== .+ ===$~';

    private const BLOCK_END = '===================';

    // RFC 3339; the fraction has any number of digits, because Go drops trailing zeros.
    private const TIME = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/i';

    private string $buffer = '';

    private bool $readAny = false;

    /** @var list<array{string, bool}> The text, and whether it is from a log event. */
    private array $ring = [];

    // Blocks of the debug log that have no end yet. Virtual users write theirs at the same time.
    private int $blocks = 0;

    private bool $leftOut = false;

    // The last line, as the engine wrote it, while it is a request whose address may go on in the next one.
    private ?string $request = null;

    /** @var list<Progress> */
    private array $queue = [];

    private ?\DateTimeImmutable $startedAt = null;

    // Elapsed time counts from here: the first window's start, else the started event's time.
    private ?\DateTimeImmutable $origin = null;

    private bool $started = false;

    private bool $aborting = false;

    private ?string $abortReason = null;

    private bool $completed = false;

    /**
     * @param bool $debug Whether the engine writes requests and responses to its log. They can hold
     *                    passwords and tokens, so only its own errors are kept then.
     * @param LiveLine|null $live Gets every event.
     */
    public function __construct(private readonly bool $debug = false, private readonly ?LiveLine $live = null)
    {
    }

    /**
     * Adds bytes read from stderr; only lines ending in a newline are parsed.
     */
    public function write(string $chunk): void
    {
        if ($chunk === '') {
            return;
        }
        $this->readAny = true;
        $lines = explode("\n", $this->buffer . $chunk);
        $this->buffer = (string) array_pop($lines);
        foreach ($lines as $line) {
            $this->line($line);
        }
    }

    /**
     * Parses a last line that has no newline. Call once stderr is closed.
     */
    public function finish(): void
    {
        if ($this->buffer !== '') {
            $line = $this->buffer;
            $this->buffer = '';
            $this->line($line);
        }
    }

    /**
     * The windows read since the last call, in stream order.
     *
     * @return list<Progress>
     */
    public function takeProgress(): array
    {
        $queue = $this->queue;
        $this->queue = [];

        return $queue;
    }

    public function hasReadAny(): bool
    {
        return $this->readAny;
    }

    public function started(): bool
    {
        return $this->started;
    }

    public function aborting(): bool
    {
        return $this->aborting;
    }

    /**
     * The reason of the aborting event, e.g. "signal" or "threshold".
     */
    public function abortReason(): ?string
    {
        return $this->abortReason;
    }

    public function completed(): bool
    {
        return $this->completed;
    }

    /**
     * The last lines of engine text (log messages and non-JSON lines), at most 4000 bytes, or ''.
     * The addresses in it have no user name, password, query or fragment.
     */
    public function errorText(): string
    {
        $this->endRequest();
        $text = implode("\n", array_column($this->ring, 0));
        if (strlen($text) <= self::MESSAGE_LIMIT) {
            return $text;
        }
        // The end holds the error; drop a cut UTF-8 sequence at the start.
        $tail = (string) preg_replace('/^[\x80-\xBF]+/', '', substr($text, -self::MESSAGE_LIMIT));

        return '...' . $tail;
    }

    /**
     * Whether errorText() leaves out a part of the log because debug is on.
     */
    public function leftOut(): bool
    {
        return $this->leftOut;
    }

    /**
     * $text without ANSI escape sequences and control characters.
     */
    public static function printable(string $text): string
    {
        $text = preg_replace('/\e\[[0-9;?]*[ -\/]*[@-~]/', '', $text) ?? $text;

        return preg_replace('/[\x00-\x1F\x7F]/', '', $text) ?? $text;
    }

    private function line(string $line): void
    {
        if (trim($line) === '') {
            return;
        }
        $event = json_decode($line);
        if (! $event instanceof \stdClass) {
            // An event that was cut when the engine died can hold a part of a request or a response.
            if ($this->debug && str_starts_with(ltrim($line), '{')) {
                $this->leftOut = true;

                return;
            }
            $this->remember($line, isLog: false);

            return;
        }

        // A string first: switch compares loosely, so "event": true would match 'started'.
        $name = $event->event ?? null;
        if (! is_string($name)) {
            return;
        }

        if ($name !== 'log') {
            $this->live?->event($name, $event);
        }

        switch ($name) {
            case 'started':
                $this->started = true;
                $this->startedAt = self::time($event->time ?? null);

                break;
            case 'window':
                $progress = $this->window($event);
                if ($progress !== null) {
                    $this->queue[] = $progress;
                }

                break;
            case 'aborting':
                if (! $this->aborting) {
                    $this->aborting = true;
                    $this->abortReason = is_string($event->reason ?? null) ? $event->reason : null;
                }

                break;
            case 'completed':
                $this->completed = true;

                break;
            case 'log':
                if (is_string($event->message ?? null)) {
                    $this->remember($event->message, isLog: true);
                }
                // Not from a block of the debug log: what an app answers can look like the engine's own words.
                if ($this->blocks === 0) {
                    $this->live?->event($name, $event);
                }

                break;
        }
    }

    /**
     * The window as a Progress, or null when a field it needs is missing or has the wrong type, or
     * the window ends more than about 292 years after the first.
     */
    private function window(\stdClass $event): ?Progress
    {
        $start = self::time($event->window_start ?? null);
        $end = self::time($event->window_end ?? null);
        $this->origin ??= $start ?? $this->startedAt;
        if ($start === null || $end === null || $this->origin === null) {
            return null;
        }

        $users = $event->active_virtual_users ?? null;
        $requests = $event->total_requests ?? null;
        $failed = $event->failed_requests ?? null;
        $rps = $event->requests_per_second ?? null;
        $errorRate = $event->error_rate ?? null;
        if (! is_int($users) || ! is_int($requests) || ! is_int($failed)
            || ! (is_int($rps) || is_float($rps)) || ! (is_int($errorRate) || is_float($errorRate))) {
            return null;
        }

        $phase = null;
        if (property_exists($event, 'phase')) {
            if (! is_string($event->phase)) {
                return null;
            }
            $phase = $event->phase;
        }

        $percentiles = [];
        if (property_exists($event, 'percentiles')) {
            if (! $event->percentiles instanceof \stdClass) {
                return null;
            }
            foreach (get_object_vars($event->percentiles) as $name => $value) {
                if (! is_int($value) && ! is_float($value)) {
                    return null;
                }
                $percentiles[$name] = $value;
            }
        }

        // Whole microseconds first: a float of seconds since 1970 loses precision.
        $micros = max(0, ((int) $end->format('U') - (int) $this->origin->format('U')) * 1_000_000
            + (int) $end->format('u') - (int) $this->origin->format('u'));
        // Checked before the multiply, which would overflow to a float.
        if ($micros > intdiv(PHP_INT_MAX, 1000)) {
            return null;
        }
        $elapsed = Duration::fromNanoseconds($micros * 1000);
        if ($elapsed === null) {
            return null;
        }

        return new Progress(
            elapsed: $elapsed,
            activeVirtualUsers: $users,
            rps: (float) $rps,
            errorRate: (float) $errorRate,
            p50: self::percentile($percentiles, 'p50'),
            p95: self::percentile($percentiles, 'p95'),
            p99: self::percentile($percentiles, 'p99'),
            requests: $requests,
            failedRequests: $failed,
            phase: $phase,
        );
    }

    /**
     * @param array<array-key, int|float> $percentiles Milliseconds by name, e.g. "p95".
     */
    private static function percentile(array $percentiles, string $name): ?Duration
    {
        return isset($percentiles[$name]) ? Duration::fromResultMilliseconds($percentiles[$name]) : null;
    }

    /**
     * An RFC 3339 time as the engine writes it, or null for anything else, e.g. "now".
     *
     * @internal
     */
    public static function time(mixed $value): ?\DateTimeImmutable
    {
        if (! is_string($value) || preg_match(self::TIME, $value) !== 1) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    private function remember(string $text, bool $isLog): void
    {
        $text = trim(self::printable($text));
        if ($text === '') {
            return;
        }
        if ($this->debug && $isLog && $this->isFromDebugLog($text)) {
            $this->leftOut = true;

            return;
        }
        $isRequest = Address::engineRequest($text) !== null;
        // The last line of an address can look like one of the engine's own too, but it has the reason behind it.
        $isRest = $this->request !== null && preg_match(self::END_OF_ADDRESS, $text) === 1;
        if (! $isRequest && ($isRest || preg_match(self::OWN_LINE, $text) !== 1)) {
            if ($this->request !== null) {
                // Without its end the address is hidden, so a text that never ends can't show one.
                $this->request .= strlen($this->request) < self::REQUEST_LIMIT ? ' ' . $text : '';

                return;
            }
            // Its first line is not here, so nothing shows how much of this one is the address.
            $text = (string) preg_replace(self::END_OF_ADDRESS, '...$1', $text);
        }
        $this->endRequest();
        if ($isRequest) {
            $this->request = $text;
        } else {
            $this->keep($text, $isLog);
        }
    }

    /**
     * Whether $text belongs to a request or a response, or is not an error of the engine. A body can
     * hold a line that looks like one, so nothing between the lines of a block is kept, and nothing
     * from before one: after an error of the engine there are no more requests.
     */
    private function isFromDebugLog(string $text): bool
    {
        $isStart = preg_match(self::BLOCK_START, $text) === 1;
        if ($isStart || $text === self::BLOCK_END) {
            $this->blocks = max(0, $this->blocks + ($isStart ? 1 : -1));
            $this->request = null;
            $this->ring = array_values(array_filter($this->ring, static fn (array $line): bool => ! $line[1]));

            return true;
        }

        // The rest of an address with a line break in it is kept, and cleaned with its request.
        return $this->blocks > 0 || ($this->request === null && preg_match(self::OWN_ERROR, $text) !== 1);
    }

    private function endRequest(): void
    {
        if ($this->request !== null) {
            $this->keep($this->request, isLog: true);
            $this->request = null;
        }
    }

    private function keep(string $text, bool $isLog): void
    {
        // Before the cut: a part of an address no longer shows that there is a password in it.
        $text = Address::inEngineLine($text);
        if (strlen($text) > self::LINE_LIMIT) {
            $text = substr($text, 0, self::LINE_LIMIT) . '...';
        }
        $this->ring[] = [$text, $isLog];
        if (count($this->ring) > self::RING_SIZE) {
            array_shift($this->ring);
        }
    }
}
