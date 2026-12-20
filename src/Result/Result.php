<?php

namespace VoltTest\Result;

use VoltTest\Duration;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\ProgressStream;

/**
 * The engine's result document of a local run. The verdict is the engine's: the SDK does not
 * evaluate thresholds or checks again.
 *
 * Example: if (! $result->passed()) { echo $result->status; }
 */
final class Result
{
    /**
     * How the run ended: "completed", "stopped", "failed" or "aborted". Other values may come from
     * newer engines.
     */
    public readonly string $status;

    /**
     * Why the engine aborted the run, e.g. "threshold" when a threshold with abortOnFail() failed.
     * Null unless the status is "aborted".
     */
    public readonly ?string $abortReason;

    /**
     * Every request of the run together. Never null: a document without a summary gives zeros
     * and null durations.
     */
    public readonly Summary $summary;

    /**
     * Every scenario of the definition, in definition order.
     *
     * @var list<ScenarioResult>
     */
    public readonly array $scenarios;

    /**
     * When the run started, or null when the engine's time is missing or not RFC 3339.
     */
    public readonly ?\DateTimeImmutable $startedAt;

    /**
     * When the load ended, including any stop grace, or null when the engine's time is missing
     * or not RFC 3339.
     */
    public readonly ?\DateTimeImmutable $endedAt;

    /**
     * endedAt minus startedAt to the microsecond, or null when either is null, the end is
     * before the start, or it is longer than about 292 years.
     */
    public readonly ?Duration $duration;

    /**
     * @param array<array-key, mixed> $document
     */
    private function __construct(
        private readonly bool $passed,
        string $status,
        private readonly array $document,
        private readonly string $json,
    ) {
        $this->status = $status;
        $abort = $document['abort_reason'] ?? null;
        $this->abortReason = is_array($abort) && is_string($abort['reason'] ?? null) ? $abort['reason'] : null;
        $this->summary = Summary::fromArray(Fields::object($document, 'summary') ?? []);
        $this->scenarios = array_map(ScenarioResult::fromArray(...), Fields::entries($document, 'scenario_stats'));
        $this->startedAt = ProgressStream::time($document['started_at'] ?? null);
        $this->endedAt = ProgressStream::time($document['ended_at'] ?? null);
        $this->duration = $this->startedAt === null || $this->endedAt === null
            ? null
            : self::between($this->startedAt, $this->endedAt);
    }

    /**
     * The result read from the engine's stdout, or null when stdout is not one complete result
     * document followed by a newline.
     *
     * @internal
     */
    public static function fromEngineOutput(string $stdout): ?self
    {
        if (! str_ends_with($stdout, "\n")) {
            return null;
        }
        $json = substr($stdout, 0, -1);
        // A duplicate key keeps its last value, as json_decode() does.
        $document = json_decode($json, true);
        if (! is_array($document) || ! is_bool($document['passed'] ?? null) || ! is_string($document['status'] ?? null)) {
            return null;
        }

        return new self($document['passed'], $document['status'], $document, $json);
    }

    /**
     * True when the run passed: it completed, no check failed and every threshold passed.
     */
    public function passed(): bool
    {
        return $this->passed;
    }

    /**
     * The first scenario with this name.
     *
     * Example: echo $result->scenario('Checkout')->step('Pay')->p95;
     *
     * @throws VoltTestException when the result has no scenario with this name
     */
    public function scenario(string $name): ScenarioResult
    {
        foreach ($this->scenarios as $scenario) {
            if ($scenario->name === $name) {
                return $scenario;
            }
        }

        throw new VoltTestException(Fields::notFound(
            sprintf("The result has no scenario named '%s'.", $name),
            'Its scenarios are',
            array_map(static fn (ScenarioResult $scenario): string => $scenario->name, $this->scenarios),
        ));
    }

    /**
     * The whole result document, decoded with JSON objects as associative arrays.
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->document;
    }

    /**
     * The result document exactly as the engine wrote it, without the trailing newline.
     */
    public function toJson(): string
    {
        return $this->json;
    }

    // Whole microseconds, as the progress stream counts elapsed time: a float of seconds since
    // 1970 loses precision.
    private static function between(\DateTimeImmutable $start, \DateTimeImmutable $end): ?Duration
    {
        $micros = ((int) $end->format('U') - (int) $start->format('U')) * 1_000_000
            + (int) $end->format('u') - (int) $start->format('u');
        // Checked before the multiply, which would overflow to a float.
        if ($micros < 0 || $micros > intdiv(PHP_INT_MAX, 1000)) {
            return null;
        }

        return Duration::fromNanoseconds($micros * 1000);
    }
}
