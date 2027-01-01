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
     * The engine's exit code: 2 for an engine error, or another code when something else ended it. It
     * can be 0, so don't use it as the exit code of your own script.
     *
     * Example:
     * try {
     *     $result = $test->run();
     * } catch (EngineException $e) {
     *     echo $e->getMessage(), ' Exit code of the engine: ', $e->exitCode(), "\n";
     *     exit(2); // not exitCode(), which can be 0
     * }
     */
    public function exitCode(): int
    {
        return $this->exitCode;
    }

    /**
     * What was measured before the engine failed, e.g. the requests of a runOnce() scenario that failed;
     * null when there is none.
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
