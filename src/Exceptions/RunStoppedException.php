<?php

namespace VoltTest\Exceptions;

use VoltTest\Result\Result;

/**
 * Thrown by run() when a signal stopped the run before its end (the engine exited with code 130),
 * or when PHP got SIGINT or SIGTERM during the run, whatever its status.
 */
class RunStoppedException extends VoltTestException
{
    public function __construct(string $message, private readonly int $exitCode, private readonly ?Result $result = null)
    {
        parent::__construct($message, $exitCode);
    }

    /**
     * The engine's exit code: 130 when the signal stopped the run, 0 or 1 when it had ended or a
     * threshold had aborted it, or the code of a killed engine.
     */
    public function exitCode(): int
    {
        return $this->exitCode;
    }

    /**
     * The engine's results: usually status "stopped", or the status the run already had, e.g.
     * "aborted". Null when the engine wrote none, e.g. it was killed.
     */
    public function result(): ?Result
    {
        return $this->result;
    }
}
