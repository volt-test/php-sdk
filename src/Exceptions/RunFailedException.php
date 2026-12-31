<?php

namespace VoltTest\Exceptions;

use VoltTest\Result\Result;

/**
 * Thrown by wait() when the cloud run failed before it had a verdict. A run that ended with a
 * failed threshold or check is not one: wait() returns and its result has passed() false.
 */
class RunFailedException extends CloudException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?\Exception $previous = null,
        string $errorCode = '',
        ?string $runId = null,
        ?string $testId = null,
        ?string $dashboardUrl = null,
        private readonly ?Result $result = null,
    ) {
        parent::__construct($message, $code, $previous, $errorCode, $runId, $testId, $dashboardUrl);
    }

    /**
     * What the run measured before it failed, with status "failed"; null when there is none.
     *
     * Example:
     * try {
     *     $result = $test->cloud()->dispatch()->wait()->result();
     * } catch (RunFailedException $e) {
     *     echo $e->result()?->toJson() ?? 'no result';
     * }
     */
    public function result(): ?Result
    {
        return $this->result;
    }
}
