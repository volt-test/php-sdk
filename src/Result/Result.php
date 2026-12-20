<?php

namespace VoltTest\Result;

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
}
