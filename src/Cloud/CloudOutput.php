<?php

namespace VoltTest\Cloud;

use VoltTest\Address;
use VoltTest\Exceptions\AuthenticationException;
use VoltTest\Exceptions\CloudConnectionException;
use VoltTest\Exceptions\CloudException;
use VoltTest\Exceptions\CloudTimeoutException;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\PlanLimitException;
use VoltTest\Exceptions\RunFailedException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\ProgressStream;
use VoltTest\Result\Result;

/**
 * Reads what the engine wrote in a cloud mode: a receipt, a status or a result, and an error line
 * or no output at all as an exception. The ids come from the error line's own keys, never from its
 * message, whose wording can change.
 *
 * @internal
 */
final readonly class CloudOutput
{
    public const API_KEYS_URL = 'https://volt-test.com/settings?tab=api_keys';

    private const EXIT_NOT_PASSED = 1;

    private const EXIT_ERROR = 2;

    private const EXIT_STOPPED = 130;

    private const STOP_NOT_CONFIRMED = 'STOP_NOT_CONFIRMED';

    private const MAY_HAVE_STARTED = 'A run may have been started: check the dashboard before submitting again.';

    /**
     * @param CloudReceipt|null $run the run status() or wait() was called on; null for dispatch()
     */
    public function __construct(
        private CloudMode $mode,
        private EngineExit $exit,
        private ?CloudReceipt $run = null,
    ) {
    }

    /**
     * The run that dispatch() started.
     *
     * @throws VoltTestException as CloudClient::dispatch() describes
     */
    public function receipt(): CloudReceipt
    {
        $line = $this->line();
        $receipt = CloudReceipt::fromLine($line);
        if ($receipt === null) {
            throw $this->noOutput('receipt');
        }
        if ($this->exit->signalled) {
            throw new RunStoppedException(sprintf(
                'PHP got a stop signal while the test was submitted, but cloud run %s had started by then. It was not stopped and is still going; see %s',
                $receipt->runId,
                $receipt->dashboardUrl
            ), $this->exit->code, null, $receipt->runId, $receipt->dashboardUrl);
        }

        return $receipt;
    }

    /**
     * The run's status, as the engine wrote it.
     *
     * @throws VoltTestException as CloudRun::status() describes
     */
    public function status(): string
    {
        $status = self::text($this->line(), 'status');

        return $status ?? throw $this->noOutput('status');
    }

    /**
     * The ended run's result.
     *
     * @param array<string, list<string>> $classes the scenario names of each class, for Result::scenario()
     *
     * @throws VoltTestException as CloudRun::wait() describes
     */
    public function result(array $classes = []): Result
    {
        $this->line();
        $result = Result::fromEngineOutput($this->exit->stdout, $classes);
        if ($result === null) {
            throw $this->noOutput('result');
        }

        $code = $this->exit->code;
        $runId = $this->run?->runId;
        $url = $this->run?->dashboardUrl;
        if ($code === self::EXIT_STOPPED) {
            throw new RunStoppedException(sprintf(
                'Cloud run %s was stopped by a signal (engine exit code 130). result() holds the results up to the stop.',
                $runId
            ), $code, $result, $runId, $url);
        }
        if ($code === self::EXIT_ERROR && $result->status === 'failed') {
            throw new RunFailedException(
                sprintf('Cloud run %s failed before it had a verdict; see %s%s', $runId, $url, $this->exit->errorText !== '' ? "\n" . $this->exit->errorText : ''),
                runId: $runId,
                testId: $this->run?->testId,
                dashboardUrl: $url,
                result: $result
            );
        }
        if ($this->exit->signalled && $code !== self::EXIT_ERROR) {
            throw new RunStoppedException(sprintf(
                'PHP got a stop signal during wait(); cloud run %s ended with status "%s" (engine exit code %d). result() holds the results.',
                $runId,
                ProgressStream::printable($result->status),
                $code
            ), $code, $result, $runId, $url);
        }
        if ($code !== 0 && $code !== self::EXIT_NOT_PASSED) {
            throw new EngineException(
                sprintf('%s after it wrote the result of cloud run %s%s', $this->ending(), $runId, $this->because()),
                $code,
                $result
            );
        }

        return $result;
    }

    /**
     * The JSON object on stdout, or null when there is none. An error line throws.
     *
     * @throws VoltTestException
     */
    private function line(): ?\stdClass
    {
        $line = json_decode($this->exit->stdout);
        if (! $line instanceof \stdClass) {
            return null;
        }
        if (property_exists($line, 'error')) {
            throw $this->error($line->error instanceof \stdClass ? $line->error : new \stdClass());
        }

        return $line;
    }

    private function error(#[\SensitiveParameter] \stdClass $error): VoltTestException
    {
        $type = self::text($error, 'type') ?? '';
        $code = self::text($error, 'code') ?? '';
        $runId = self::text($error, 'run_id');
        $reason = Address::inEngineLine(rtrim(self::text($error, 'message') ?? 'the engine gave no reason', '. '));

        return match ($type) {
            'config' => new ConfigException('The engine refused the cloud test: ' . $reason),
            'stopped' => $this->stopped($code, $reason, $runId, self::text($error, 'dashboard_url')),
            'authentication' => $this->cloudError(AuthenticationException::class, $error, sprintf(
                'VoltTest Cloud refused the API key: %s. Check the key passed to cloud() or set in VOLTTEST_API_KEY; your keys are at %s',
                $reason,
                self::API_KEYS_URL
            )),
            'plan_limit' => $this->cloudError(PlanLimitException::class, $error, sprintf(
                'Your VoltTest plan does not allow this run now: %s. Wait for a run that is still going to end, lower the load, or change the plan.',
                $reason
            )),
            'connection' => $this->cloudError(CloudConnectionException::class, $error, sprintf(
                'Could not reach VoltTest Cloud: %s. Check the network connection and any proxy or firewall. %s',
                $reason,
                $this->nextStep($error)
            )),
            'timeout' => $this->cloudError(
                CloudTimeoutException::class,
                $error,
                $this->mode === CloudMode::Wait && $runId !== null
                    ? sprintf(
                        'Cloud run %s did not end before the timeout of wait() and keeps going. Call wait() again to keep waiting. The engine said: %s',
                        $runId,
                        $reason
                    )
                    : sprintf('A request to VoltTest Cloud took too long: %s. %s', $reason, $this->nextStep($error))
            ),
            'conflict', 'client_error' => $this->cloudError(CloudException::class, $error, sprintf(
                'VoltTest Cloud refused the request%s: %s',
                $code === '' ? '' : ' (' . $code . ')',
                $reason
            )),
            default => $this->cloudError(CloudException::class, $error, sprintf(
                'VoltTest Cloud could not complete the request%s: %s',
                $code === '' ? '' : ' (' . $code . ')',
                $reason
            )),
        };
    }

    /**
     * @param class-string<CloudException> $class
     */
    private function cloudError(string $class, #[\SensitiveParameter] \stdClass $error, string $message): CloudException
    {
        return new $class(
            $message,
            errorCode: self::text($error, 'code') ?? '',
            runId: self::text($error, 'run_id') ?? $this->run?->runId,
            testId: self::text($error, 'test_id') ?? $this->run?->testId,
            dashboardUrl: self::text($error, 'dashboard_url') ?? $this->run?->dashboardUrl
        );
    }

    /**
     * What to do after a lost connection or a slow request. status() and wait() are safe to
     * repeat; a submit is only while no test is stored yet, since a run start may have got through.
     */
    private function nextStep(\stdClass $error): string
    {
        if ($this->mode !== CloudMode::Dispatch) {
            return sprintf('Call %s again: the run was not stopped.', $this->mode->value);
        }

        return self::text($error, 'test_id') === null
            ? 'Submit again: no run was started.'
            : self::MAY_HAVE_STARTED;
    }

    /**
     * An error line of type "stopped", which does not always mean that the run was stopped.
     */
    private function stopped(string $code, string $reason, ?string $runId, ?string $url): RunStoppedException
    {
        $run = $this->run;
        $message = match (true) {
            $this->mode === CloudMode::Status => sprintf(
                'A signal ended status() before it had read the status of cloud run %s. The run keeps going if it had not ended; see %s',
                $run?->runId,
                $run?->dashboardUrl
            ),
            // The signal came before the engine had read the definition, so it sent no stop request.
            $this->mode === CloudMode::Wait && $runId === null => sprintf(
                'A signal ended wait() before it had reached cloud run %s, so the run keeps going; see %s',
                $run?->runId,
                $run?->dashboardUrl
            ),
            $code === self::STOP_NOT_CONFIRMED => sprintf(
                'Cloud run %s may still be going: its stop was not confirmed. Check it at %s The engine said: %s',
                $runId,
                $url,
                $reason
            ),
            $this->mode === CloudMode::Wait => 'The cloud run has no result to read: ' . $reason,
            default => 'The submit was stopped: ' . $reason,
        };

        return new RunStoppedException($message, $this->exit->code, null, $runId ?? $run?->runId, $url ?? $run?->dashboardUrl);
    }

    /**
     * The exception for an engine that wrote no complete $what.
     */
    private function noOutput(string $what): VoltTestException
    {
        $code = $this->exit->code;
        $runId = $this->run?->runId;
        $url = $this->run?->dashboardUrl;
        $after = match (true) {
            $this->mode === CloudMode::Dispatch => ' ' . self::MAY_HAVE_STARTED,
            $this->mode === CloudMode::Wait => sprintf(' Cloud run %s may still be going; see %s', $runId, $url),
            default => '',
        };

        if ($this->exit->killedAfter !== null) {
            return new RunStoppedException(sprintf(
                'The engine was still running %d s after the stop signal and was killed; it wrote no %s.%s',
                (int) round($this->exit->killedAfter),
                $what,
                $after
            ), $code, null, $runId, $url);
        }

        // A usage error, or a receipt it could not write: the engine's text says what became of the run.
        if ($code === self::EXIT_ERROR) {
            return new EngineException(
                sprintf(
                    'The engine could not complete %s: %s',
                    $this->mode->value,
                    $this->exit->errorText !== '' ? $this->exit->errorText : 'it exited with code 2 and wrote no error'
                ),
                $code
            );
        }

        $message = sprintf('%s and wrote no complete %s%s.%s', $this->ending(), $what, $this->because(), $after);

        return $this->mode !== CloudMode::Status && ($this->exit->signalled || $code === self::EXIT_STOPPED)
            ? new RunStoppedException($message, $code, null, $runId, $url)
            : new EngineException($message, $code);
    }

    private function ending(): string
    {
        return $this->exit->termSignal !== null
            ? sprintf('The engine was ended by signal %d (exit code %d)', $this->exit->termSignal, $this->exit->code)
            : sprintf('The engine exited with code %d', $this->exit->code);
    }

    private function because(): string
    {
        return $this->exit->errorText !== '' ? ' (' . $this->exit->errorText . ')' : '';
    }

    /**
     * A non-empty string value of the line, without control characters, or null.
     */
    private static function text(?\stdClass $line, string $key): ?string
    {
        $value = $line->{$key} ?? null;

        return is_string($value) && $value !== '' ? ProgressStream::printable($value) : null;
    }
}
