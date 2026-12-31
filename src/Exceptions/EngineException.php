<?php

namespace VoltTest\Exceptions;

use VoltTest\Result\Result;

/**
 * Thrown by run() when the engine could not run the test: it refused the definition, failed,
 * exited with a code it never uses, or wrote no complete result. The message holds the engine's
 * own error text.
 */
class EngineException extends VoltTestException
{
    public function __construct(string $message, private readonly int $exitCode, private readonly ?Result $result = null)
    {
        parent::__construct($message, $exitCode);
    }

    /**
     * The engine's exit code: 2 for an engine error, or another code when something else ended it.
     *
     * Example:
     * try {
     *     $result = $test->run();
     * } catch (EngineException $e) {
     *     echo $e->getMessage(), "\n";
     *     exit($e->exitCode());
     * }
     */
    public function exitCode(): int
    {
        return $this->exitCode;
    }

    /**
     * The result the engine wrote before failing, e.g. a run with status "failed"; null when there is none.
     *
     * Example:
     * try {
     *     $result = $test->run();
     * } catch (EngineException $e) {
     *     echo $e->result()?->status ?? 'no result';
     * }
     */
    public function result(): ?Result
    {
        return $this->result;
    }
}
