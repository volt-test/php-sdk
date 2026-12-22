<?php

namespace VoltTest\Exceptions;

/**
 * Thrown by dispatch(), status() and wait() when VoltTest Cloud refused a request, failed or
 * could not be reached. The more common reasons have their own subclass.
 */
class CloudException extends VoltTestException
{
    public function __construct(
        string $message,
        int $code = 0,
        ?\Exception $previous = null,
        private readonly string $errorCode = '',
        private readonly ?string $runId = null,
        private readonly ?string $testId = null,
        private readonly ?string $dashboardUrl = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * The cloud's own code for the error, e.g. "START_IN_PROGRESS" or "NOT_FOUND"; '' when it has none.
     */
    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * The run the error is about; null when no run is known, e.g. none was started.
     */
    public function runId(): ?string
    {
        return $this->runId;
    }

    /**
     * The stored test the error is about; null when it is not known. After dispatch(), a test id
     * without a runId() means the test was stored, and a run started only if the message says it
     * may have.
     */
    public function testId(): ?string
    {
        return $this->testId;
    }

    /**
     * The run's page on the dashboard; null when no run is known.
     */
    public function dashboardUrl(): ?string
    {
        return $this->dashboardUrl;
    }
}
