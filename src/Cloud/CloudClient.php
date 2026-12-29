<?php

namespace VoltTest\Cloud;

use VoltTest\Exceptions\AuthenticationException;
use VoltTest\Exceptions\CloudConnectionException;
use VoltTest\Exceptions\CloudException;
use VoltTest\Exceptions\CloudTimeoutException;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\EngineInstallException;
use VoltTest\Exceptions\PlanLimitException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\UnsupportedByEngineException;

/**
 * Starts cloud runs of one test; VoltTest::cloud() creates it. It holds the test as it was at that
 * call, so later changes to the test don't reach it.
 *
 * Example: $run = $test->cloud(regions: ['us-east-1', 'eu-west-1'])->dispatch();
 */
final class CloudClient
{
    // Wrapped, so var_dump(), print_r(), var_export() and serialize() can't show what they hold.
    private readonly \SensitiveParameterValue $definition;

    private readonly \SensitiveParameterValue $env;

    // Null only in a client made without its constructor, as some test tools do.
    private ?DispatchMark $mark = null;

    /**
     * @internal use VoltTest::cloud()
     *
     * @param string $definition the test definition as JSON
     * @param array<string, string> $env the API key and the ${env.NAME} values, by variable name
     * @param DispatchMark $mark shared with the test
     */
    public function __construct(
        private readonly CloudEngine $engine,
        #[\SensitiveParameter]
        string $definition,
        #[\SensitiveParameter]
        array $env,
        DispatchMark $mark = new DispatchMark(),
    ) {
        $this->definition = new \SensitiveParameterValue($definition);
        $this->env = new \SensitiveParameterValue($env);
        $this->mark = $mark;
        $mark->clients++;
    }

    public function __clone()
    {
        if ($this->mark !== null) {
            $this->mark->clients++;
        }
    }

    public function __destruct()
    {
        if ($this->mark !== null) {
            $this->mark->clients--;
        }
    }

    /**
     * Stores the test in VoltTest Cloud, uploads its files, starts a run and returns once the cloud
     * has accepted it; it does not wait for the run and prints nothing. A test of the same name is
     * updated. Every call starts another run.
     *
     * Nothing is retried when the cloud refuses the start. Error code START_IN_PROGRESS means that
     * another run of your organization was starting at that moment; no run was started, so it is
     * safe to call dispatch() again.
     *
     * Stopping (Linux and macOS, with ext-pcntl): SIGINT or SIGTERM to PHP during dispatch() does
     * not end PHP. The engine gets one SIGTERM about 2 s later and stops the run if it had
     * started, and dispatch() throws RunStoppedException. The engine can only stop between two
     * requests, so this can take up to 2 minutes; it is killed after 130 s, and then a run may be
     * going. Signal handlers are restored, and called, as VoltTest::run() describes. When PHP
     * exits or hits a fatal error during dispatch(), its shutdown sends the SIGTERM at once and
     * waits up to the same 130 s.
     *
     * Example: $run = $test->cloud()->dispatch(); echo $run->dashboardUrl();
     *
     * @throws ConfigException when the engine is missing, can't be started or doesn't report its
     *                         version in time, or it refuses the test, e.g. a ${env.NAME} has no
     *                         value or a file is missing
     * @throws UnsupportedByEngineException when the engine can't run 2.0 definitions or cloud tests,
     *                                      or is a 2.0 preview too old for this SDK
     * @throws AuthenticationException when the cloud refuses the API key
     * @throws PlanLimitException when the plan does not allow the run now
     * @throws CloudConnectionException when the cloud can't be reached
     * @throws CloudTimeoutException when a request took too long
     * @throws CloudException when the cloud refuses the run for another reason, e.g. a run of the
     *                        test is still going, or fails; errorCode() has its code
     * @throws RunStoppedException when a signal stopped the submit; when a run had started, runId()
     *                             names it and the message says whether it is still going
     * @throws EngineException when the engine ended without saying whether a run started
     * @throws EngineInstallException when the engine has to be installed and can't
     */
    public function dispatch(): CloudRun
    {
        // First, so a dispatch() that fails counts too.
        if ($this->mark !== null) {
            $this->mark->dispatched = true;
        }
        /** @var string $definition */
        $definition = $this->definition->getValue();
        /** @var array<string, string> $env */
        $env = $this->env->getValue();

        return new CloudRun($this->engine, $this->engine->dispatch($definition, $env), $definition, $env);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['apiKey' => '(hidden)', 'env' => '(hidden)', 'definition' => '(hidden)'];
    }
}
