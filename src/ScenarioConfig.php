<?php

namespace VoltTest;

use VoltTest\Data\Data;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Load\Load;

/**
 * The settings of a scenario class, given to Scenario::configure(). It works only while configure()
 * runs: after that, every method throws a ConfigException.
 */
final class ScenarioConfig
{
    // Wrapped: exception traces print this object, and the scenario holds cookies and vars.
    private readonly \SensitiveParameterValue $scenario;

    private bool $closed = false;

    /**
     * @internal VoltTest::scenarios() creates it
     */
    public function __construct(#[\SensitiveParameter] ScenarioBuilder $scenario)
    {
        $this->scenario = new \SensitiveParameterValue($scenario);
    }

    /**
     * Names the scenario. Without it, the name is the class name without its ending 'Scenario'.
     *
     * Example: $c->name('Buyer from Germany')
     *
     * @throws ConfigException when the name is blank or not valid UTF-8
     */
    public function name(string $name): self
    {
        $this->scenario()->rename($name);

        return $this;
    }

    /**
     * Describes the scenario, as the description of VoltTest::scenario() does.
     *
     * Example: $c->description('Buys one product')
     */
    public function description(string $description): self
    {
        $this->scenario()->describe($description);

        return $this;
    }

    /**
     * Relative chance that an iteration runs this scenario, at least 1. A weight given to
     * VoltTest::scenarios() wins.
     *
     * Example: $c->weight(70)
     *
     * @throws ConfigException when the weight is below 1
     */
    public function weight(int $weight): self
    {
        $this->scenario()->weigh($weight);

        return $this;
    }

    /**
     * Sets the pause after each step, as `$scenario->thinkTime()` does.
     *
     * Example: $c->thinkTime('1s-3s')
     *
     * @throws ConfigException as `$scenario->thinkTime()` does
     */
    public function thinkTime(Duration|string $thinkTime, Duration|string|null $max = null): self
    {
        $this->scenario()->thinkTime($thinkTime, $max);

        return $this;
    }

    /**
     * Sets the cookies, as `$scenario->cookies()` does.
     *
     * Example: $c->cookies(['locale' => 'de-DE'])
     *
     * @param array<array-key, mixed>|bool $cookies
     *
     * @throws ConfigException as `$scenario->cookies()` does
     */
    public function cookies(#[\SensitiveParameter] array|bool $cookies): self
    {
        $this->scenario()->cookies($cookies);

        return $this;
    }

    /**
     * Sets variables, as `$scenario->vars()` does.
     *
     * Example: $c->vars(['currency' => 'CHF'])
     *
     * @param array<array-key, mixed> $vars
     *
     * @throws ConfigException as `$scenario->vars()` does
     */
    public function vars(#[\SensitiveParameter] array $vars): self
    {
        $this->scenario()->vars($vars);

        return $this;
    }

    /**
     * Gives the scenario its own load, as `$scenario->load()` does.
     *
     * Example: $c->load(Load::constant(virtualUsers: 5, duration: '4m'))
     *
     * @throws ConfigException as `$scenario->load()` does
     */
    public function load(Load $load): self
    {
        $this->scenario()->load($load);

        return $this;
    }

    /**
     * Starts the scenario's own load later, as `$scenario->startAt()` does.
     *
     * Example: $c->load(Load::constant(virtualUsers: 5, duration: '4m'))->startAt('1m')
     *
     * @throws ConfigException as `$scenario->startAt()` does
     */
    public function startAt(Duration|string $startAt): self
    {
        $this->scenario()->startAt($startAt);

        return $this;
    }

    /**
     * Makes this a setup scenario, as `$scenario->runOnce()` does.
     *
     * Example: $c->runOnce()
     */
    public function runOnce(): self
    {
        $this->scenario()->runOnce();

        return $this;
    }

    /**
     * Makes this a teardown scenario, as `$scenario->teardown()` does.
     *
     * Example: $c->teardown()
     */
    public function teardown(): self
    {
        $this->scenario()->teardown();

        return $this;
    }

    /**
     * Gives the scenario rows from a file, as `$scenario->data()` does. See the page Data and files.
     *
     * Example: $c->data(Csv::file('users.csv', mode: Csv::UNIQUE))
     */
    public function data(Data $data): self
    {
        $this->scenario()->data($data);

        return $this;
    }

    /**
     * Sets limits (thresholds) for the scenario, as `$scenario->thresholds()` does. See the page Limits.
     *
     * Example: $c->thresholds(['p95 < 800ms', 'iteration_duration < 10s'])
     *
     * @param array<array-key, mixed> $thresholds
     *
     * @throws ConfigException as `$scenario->thresholds()` does
     */
    public function thresholds(array $thresholds): self
    {
        $this->scenario()->thresholds($thresholds);

        return $this;
    }

    /**
     * Ends the use of this object, once configure() has returned.
     *
     * @internal
     */
    public function close(): void
    {
        $this->closed = true;
    }

    /**
     * @throws ConfigException when configure() has ended
     */
    private function scenario(): ScenarioBuilder
    {
        /** @var ScenarioBuilder $scenario */
        $scenario = $this->scenario->getValue();
        if ($this->closed) {
            throw new ConfigException(sprintf(
                "scenario '%s': configure() has ended; call the ScenarioConfig methods inside it",
                $scenario->getName()
            ));
        }

        return $scenario;
    }
}
