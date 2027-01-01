<?php

namespace VoltTest\Exceptions;

use VoltTest\Result\Result;

/**
 * Thrown by run() when a signal, such as Ctrl-C, stopped the test before its end, or when PHP got SIGINT
 * or SIGTERM while the test ran, whatever its status. dispatch() and wait() throw it for the same
 * reasons, and wait() also when a run was stopped or aborted before it had any result; the message says
 * whether the cloud run was stopped or is still going.
 *
 * On Ctrl-C this needs the PHP extension `pcntl`, which Windows doesn't have: without it, Ctrl-C ends PHP.
 */
class RunStoppedException extends VoltTestException
{
    public function __construct(
        string $message,
        private readonly int $exitCode,
        private readonly ?Result $result = null,
        private readonly ?string $runId = null,
        private readonly ?string $dashboardUrl = null,
    ) {
        parent::__construct($message, $exitCode);
    }

    /**
     * The engine's exit code: 130 when the signal stopped the test, 0 or 1 when it had already ended or a
     * limit had stopped it, or the code of a killed engine. For a cloud run also 0 when it was started
     * and not stopped, and 2 when its stop was not confirmed. It can be 0, so don't use it as the exit
     * code of your own script.
     *
     * Example:
     * try {
     *     $result = $test->run();
     * } catch (RunStoppedException $e) {
     *     echo $e->getMessage(), ' Exit code of the engine: ', $e->exitCode(), "\n";
     *     exit(2); // not exitCode(), which can be 0
     * }
     */
    public function exitCode(): int
    {
        return $this->exitCode;
    }

    /**
     * What was measured until the stop: usually with status "stopped", or the status the test already
     * had, e.g. "aborted". Null when there is none, e.g. when the engine had to be killed.
     *
     * Example:
     * try {
     *     $result = $test->run();
     * } catch (RunStoppedException $e) {
     *     echo $e->result()?->toJson() ?? 'no result';
     * }
     */
    public function result(): ?Result
    {
        return $this->result;
    }

    /**
     * The cloud run; null for a local run, and when no cloud run is known.
     *
     * Example:
     * try {
     *     $result = $test->cloud()->dispatch()->wait()->result();
     * } catch (RunStoppedException $e) {
     *     echo $e->runId() ?? 'no run known';
     * }
     */
    public function runId(): ?string
    {
        return $this->runId;
    }

    /**
     * The cloud run's page on the dashboard; null when runId() is.
     *
     * Example:
     * try {
     *     $result = $test->cloud()->dispatch()->wait()->result();
     * } catch (RunStoppedException $e) {
     *     echo $e->dashboardUrl() ?? $e->getMessage();
     * }
     */
    public function dashboardUrl(): ?string
    {
        return $this->dashboardUrl;
    }
}
