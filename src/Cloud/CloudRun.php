<?php

namespace VoltTest\Cloud;

use VoltTest\Duration;
use VoltTest\DurationArgument;
use VoltTest\Exceptions\AuthenticationException;
use VoltTest\Exceptions\CloudConnectionException;
use VoltTest\Exceptions\CloudException;
use VoltTest\Exceptions\CloudTimeoutException;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\RunFailedException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\UnsupportedByEngineException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Result\Result;

/**
 * A run in VoltTest Cloud, started by CloudClient::dispatch(). It goes on without PHP.
 *
 * Example: $result = $test->cloud()->dispatch()->wait('15m')->result(); // wait() prints the result
 */
final class CloudRun
{
    /** The run's id. */
    public readonly string $id;

    /** The id of the stored test the run belongs to. */
    public readonly string $testId;

    // Wrapped, so var_dump(), print_r(), var_export() and serialize() can't show what they hold:
    // the definition can carry secrets written into headers or bodies.
    private readonly \SensitiveParameterValue $definition;

    private readonly \SensitiveParameterValue $env;

    private ?Result $result = null;

    /**
     * @internal use CloudClient::dispatch()
     *
     * @param string $definition the test definition the run was started with, as JSON
     * @param array<string, string> $env the API key and the ${env.NAME} values, by variable name
     */
    public function __construct(
        private readonly CloudEngine $engine,
        private readonly CloudReceipt $receipt,
        #[\SensitiveParameter]
        string $definition,
        #[\SensitiveParameter]
        array $env,
    ) {
        $this->id = $receipt->runId;
        $this->testId = $receipt->testId;
        $this->definition = new \SensitiveParameterValue($definition);
        $this->env = new \SensitiveParameterValue($env);
    }

    /**
     * The run's page on the dashboard.
     *
     * Example: echo $run->dashboardUrl();
     */
    public function dashboardUrl(): string
    {
        return $this->receipt->dashboardUrl;
    }

    /**
     * Asks the cloud for the run's status now. An ended run is "completed" (a failed threshold
     * included), "failed", "aborted" or "stopped"; any other value, such as "starting" or
     * "running", means it is still going.
     *
     * Example: if ($run->status() === 'running') { echo "Still running\n"; }
     *
     * @throws AuthenticationException when the cloud refuses the API key
     * @throws CloudConnectionException when the cloud can't be reached
     * @throws CloudTimeoutException when the request took too long
     * @throws CloudException when the cloud refuses the request or fails
     * @throws ConfigException when the engine is missing, can't be started or doesn't report its
     *                         version in time
     * @throws UnsupportedByEngineException when the engine is too old for this SDK, gives no version
     *                                      report or can't run cloud tests; the run is not stopped
     * @throws RunStoppedException when a signal ended the engine first; the run is not stopped
     * @throws EngineException when the engine wrote no status
     */
    public function status(): string
    {
        return $this->engine->status($this->receipt, $this->env());
    }

    /**
     * Waits until the run has ended and reads its result, which result() then returns. After a
     * CloudTimeoutException the run is still going: call wait() again to keep waiting.
     *
     * A run that ends without passing does not throw, nor does one that is stopped from the
     * dashboard: check $run->result()->passed() and ->status.
     *
     * It prints the same short text as VoltTest::run(), with the link to the run on the dashboard.
     * While it waits, a line on stderr says whether servers are starting or the run is going, where
     * VoltTest::run() shows its line. When stderr is not a terminal, the first line has the link too.
     * After a stop signal the text comes before RunStoppedException or the call of your own signal
     * handler, when there is a result. Any other exception prints no result. Each call that gets a
     * result prints it, so wait() on a run that has ended asks the cloud again and prints again.
     *
     * Stopping (Linux and macOS, with ext-pcntl): SIGINT or SIGTERM to PHP during wait() stops the
     * cloud run. PHP goes on until the engine has read the results so far, up to about 37 s, and
     * wait() throws RunStoppedException with them. An engine that doesn't end is killed 45 s after
     * its signal; the run may then still be going. Signal handlers are restored, and called, as
     * VoltTest::run() describes. When PHP exits or hits a fatal error during wait(), its shutdown
     * sends the SIGTERM at once and waits up to the same 45 s.
     *
     * Example: $run->wait(Duration::minutes(15));
     * Example: echo $run->wait(printResult: false)->result()->toJson();
     *
     * @param Duration|string|int $timeout Greater than zero: a Duration, a string such as '30m', or seconds.
     * @param bool $printResult False prints nothing, while it waits and when the run has ended.
     *
     * @throws CloudTimeoutException when the run did not end in time; it keeps going
     * @throws RunFailedException when the run failed before it had a verdict
     * @throws RunStoppedException when a signal stopped the wait, or the run was stopped or aborted
     *                             before it had a result
     * @throws AuthenticationException when the cloud refuses the API key
     * @throws CloudConnectionException when the cloud can't be reached; the run is not stopped
     * @throws CloudException when the cloud refuses a request or fails; the run is not stopped
     * @throws ConfigException when the timeout is not valid, or the engine is missing, can't be
     *                         started or doesn't report its version in time
     * @throws UnsupportedByEngineException when the engine is too old for this SDK, gives no version
     *                                      report or can't run cloud tests; the run is not stopped
     * @throws EngineException when the engine ended without a complete result
     */
    public function wait(Duration|string|int $timeout = '30m', bool $printResult = true): self
    {
        try {
            $timeout = DurationArgument::positive('wait() timeout', is_int($timeout) ? $timeout . 's' : $timeout);
        } catch (VoltTestException $e) {
            throw new ConfigException($e->getMessage(), 0, $e);
        }

        /** @var string $definition */
        $definition = $this->definition->getValue();
        $this->result = $this->engine->wait($this->receipt, $timeout, $definition, $this->env(), $printResult);

        return $this;
    }

    /**
     * The run's result, of the same type as a local run's. Its verdict is the cloud's, on the data
     * of all load nodes together.
     *
     * Example: echo $run->wait()->result()->summary->p95;
     *
     * @throws VoltTestException when wait() has not returned yet
     */
    public function result(): Result
    {
        return $this->result ?? throw new VoltTestException(sprintf(
            'Cloud run %s has no result yet: call wait() first, and result() once it has returned.',
            $this->id
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'id' => $this->id,
            'testId' => $this->testId,
            'dashboardUrl' => $this->receipt->dashboardUrl,
            'result' => $this->result,
            'apiKey' => '(hidden)',
            'env' => '(hidden)',
            'definition' => '(hidden)',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function env(): array
    {
        /** @var array<string, string> $env */
        $env = $this->env->getValue();

        return $env;
    }
}
