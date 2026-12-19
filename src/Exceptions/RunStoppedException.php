<?php

namespace VoltTest\Exceptions;

use VoltTest\Result;

/**
 * Thrown by run() when a signal stopped the run before its end (the engine exited with code 130).
 */
class RunStoppedException extends VoltTestException
{
    public function __construct(string $message, private readonly int $exitCode, private readonly ?Result $result = null)
    {
        parent::__construct($message, $exitCode);
    }

    /**
     * The engine's exit code, 130.
     */
    public function exitCode(): int
    {
        return $this->exitCode;
    }

    /**
     * The results up to the stop, with status "stopped"; null when the engine wrote none, e.g.
     * after a second signal.
     */
    public function result(): ?Result
    {
        return $this->result;
    }
}
