<?php

namespace VoltTest;

use VoltTest\Data\Csv;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\VoltTestException;

final class Scenario
{
    private string $name;

    private string $description;

    // Null means no weight set; toArray() then emits none.
    private ?int $weight;

    private ?string $thinkTime = null;

    // Null means cookies() was never called, so the engine default applies.
    private ?bool $cookies = null;

    private bool $runOnce = false;

    private bool $teardown = false;

    /** @var list<Step> */
    private array $steps = [];

    /** @var array<string, true> Step names already used in this scenario. */
    private array $stepNames = [];

    private ?Csv $data = null;

    /** @var list<string|array{expr: string, abort_on_fail: true, delay_abort?: string}> */
    private array $thresholds = [];

    /**
     * @internal use VoltTest::scenario()
     */
    public function __construct(string $name, string $description = '', ?int $weight = null)
    {
        $this->name = $name;
        $this->description = $description;
        $this->weight = $weight;
    }

    /**
     * Adds a step after the earlier steps.
     *
     * Example: $scenario->step('Home')->get('https://example.com/')
     *
     * @throws ConfigException when a step with the same name already exists in this scenario
     */
    public function step(string $name): Step
    {
        if (isset($this->stepNames[$name])) {
            throw new ConfigException($this->prefix() . sprintf(
                "step name '%s' is already used; step names must be unique within a scenario",
                $name
            ));
        }
        $step = new Step($name);
        $this->stepNames[$name] = true;
        $this->steps[] = $step;

        return $step;
    }

    /**
     * Adds the steps the closure creates, after any earlier steps. The closure's return value is ignored.
     *
     * Example: $scenario->steps(function (Steps $s) { $s->step('Home')->get('https://example.com/'); })
     *
     * @param \Closure(Steps): mixed $build
     */
    public function steps(\Closure $build): self
    {
        $build(new Steps($this));

        return $this;
    }

    /**
     * Sets the pause after each step: a fixed duration, or a range 'MIN-MAX' for a random pause
     * between the two. A later call replaces it. With $max, the pause is random between $thinkTime
     * and $max, and each of the two is one duration, not a range.
     *
     * Example: $scenario->thinkTime('1s-3s') or $scenario->thinkTime(Duration::seconds(2))
     * Example: $scenario->thinkTime(Duration::seconds(1), Duration::seconds(3))
     *
     * @throws ConfigException naming think_time when the value is not a duration or a range, or
     *                         with $max when either argument is not one duration or $max is
     *                         shorter than $thinkTime
     */
    public function thinkTime(Duration|string $thinkTime, Duration|string|null $max = null): self
    {
        try {
            $this->thinkTime = DurationArgument::thinkTime('think_time', $thinkTime, $max);
        } catch (VoltTestException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * Turns automatic cookie handling on or off for each virtual user. A later call replaces it.
     *
     * Example: $scenario->cookies(false)
     */
    public function cookies(bool $enabled): self
    {
        $this->cookies = $enabled;

        return $this;
    }

    /**
     * Makes this a setup scenario: one virtual user runs it once before the load starts, and the
     * variables it extracts are readable as ${name} by every virtual user. It takes no weight and
     * no oncePerVu() step. VoltTest Cloud refuses run_once scenarios for now; run() runs them.
     *
     * Example: $test->scenario('Seed')->runOnce()->step('Create')->post('/products')->json(['name' => 'Load test'])
     */
    public function runOnce(): static
    {
        $this->runOnce = true;

        return $this;
    }

    /**
     * Makes this a teardown scenario: it runs once after every virtual user has stopped, with the
     * setup variables readable, e.g. to delete seeded data. It takes no weight and no oncePerVu()
     * step. VoltTest Cloud refuses teardown scenarios for now; run() runs them.
     *
     * Example: $test->scenario('Cleanup')->teardown()->step('Delete')->delete('/products/${product_id}')
     */
    public function teardown(): static
    {
        $this->teardown = true;

        return $this;
    }

    /**
     * Sets the data source whose columns the steps read as ${column}. A later call replaces it.
     *
     * Example: $scenario->data(Csv::file('users.csv', mode: Csv::UNIQUE))
     */
    public function data(Csv $data): self
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Sets pass/fail rules for this scenario. An empty list clears them; a later call replaces them.
     *
     * Example: $scenario->thresholds(['p95 < 800ms', 'iteration_duration < 10s'])
     * Example: $scenario->thresholds([Threshold::p95(below: '500ms'), Threshold::errorRate(below: '1%')->abortOnFail()])
     *
     * @param array<array-key, mixed> $thresholds A list of threshold strings and Threshold rules.
     *
     * @throws ConfigException naming thresholds[i] when an entry is not a non-blank string or a
     *                         Threshold, is not a valid expression for a known metric (with the engine's
     *                         message), or uses bytes_sent or bytes_received, which the 2.0 engine doesn't
     *                         measure yet
     */
    public function thresholds(array $thresholds): self
    {
        try {
            $this->thresholds = ThresholdsArgument::check($thresholds);
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * The scenario name, as passed to VoltTest::scenario().
     */
    public function getName(): string
    {
        return $this->name;
    }

    public function getWeight(): ?int
    {
        return $this->weight;
    }

    /**
     * Whether virtual users run this scenario during the load: true unless runOnce() or teardown() was called.
     *
     * @internal
     */
    public function isLoad(): bool
    {
        return ! $this->runOnce && ! $this->teardown;
    }

    /**
     * The first step whose URL is a path that needs VoltTest::target(), as its name and URL.
     *
     * @internal
     *
     * @return array{string, string}|null
     */
    public function firstRelativeUrl(): ?array
    {
        foreach ($this->steps as $step) {
            $relative = $step->relativeUrl();
            if ($relative !== null) {
                return $relative;
            }
        }

        return null;
    }

    /**
     * The scenario definition. Keys that are not set are left out; description is always written.
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when runOnce() and teardown() are both called, a runOnce() or teardown()
     *                         scenario has a weight or a oncePerVu() step, or every step is oncePerVu()
     * @throws VoltTestException when a step can't be written
     */
    public function toArray(): array
    {
        return $this->build($this->data?->toArray());
    }

    /**
     * toArray() with the data file resolved to an absolute path, for the engine run.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when the data file does not exist, or a runOnce(), teardown() or
     *                         oncePerVu() rule is broken as toArray() describes
     * @throws VoltTestException when a step can't be written
     */
    public function toRunArray(): array
    {
        return $this->build($this->data?->toRunArray($this->name));
    }

    /**
     * @param array<string, mixed>|null $dataConfig
     *
     * @return array<string, mixed>
     *
     * @throws VoltTestException when a step can't be written
     */
    private function build(?array $dataConfig): array
    {
        $this->checkLifecycle();
        $array = [
            'name' => $this->name,
            'description' => $this->description,
        ];
        if ($this->weight !== null) {
            $array['weight'] = $this->weight;
        }
        if ($this->thinkTime !== null) {
            $array['think_time'] = $this->thinkTime;
        }
        if ($this->cookies !== null) {
            $array['auto_handle_cookies'] = $this->cookies;
        }
        $array['steps'] = array_map(static fn (Step $step): array => $step->toArray(), $this->steps);
        if ($dataConfig !== null) {
            $array['data_config'] = $dataConfig;
        }
        if ($this->thresholds !== []) {
            $array['thresholds'] = $this->thresholds;
        }
        if ($this->runOnce) {
            $array['run_once'] = true;
        }
        if ($this->teardown) {
            $array['teardown'] = true;
        }

        return $array;
    }

    /**
     * The contract's run_once, teardown and once_per_vu rules for one scenario.
     *
     * @throws ConfigException when the scenario breaks one
     */
    private function checkLifecycle(): void
    {
        if ($this->runOnce && $this->teardown) {
            throw new ConfigException($this->prefix() . 'teardown cannot be combined with run_once; call runOnce() or teardown(), not both');
        }
        $kind = $this->runOnce ? 'run_once' : ($this->teardown ? 'teardown' : null);
        if ($kind !== null && $this->weight !== null) {
            throw new ConfigException($this->prefix() . sprintf(
                'weight does not apply to a %s scenario, which is never picked for the load; leave the weight out of scenario()',
                $kind
            ));
        }
        if ($this->steps === []) {
            return;
        }
        // step() adds to both in the same order.
        $names = array_keys($this->stepNames);
        $repeated = 0;
        foreach ($this->steps as $i => $step) {
            if (! $step->isOncePerVu()) {
                continue;
            }
            if ($kind !== null) {
                throw new ConfigException(sprintf(
                    "scenario '%s', step '%s': once_per_vu does not apply to a %s scenario, which runs once",
                    $this->name,
                    $names[$i],
                    $kind
                ));
            }
            $repeated++;
        }
        if ($repeated === count($this->steps)) {
            throw new ConfigException($this->prefix() . 'steps must have at least one step without once_per_vu, '
                . 'or later iterations have nothing to run');
        }
    }

    private function prefix(): string
    {
        return sprintf("scenario '%s': ", $this->name);
    }
}
