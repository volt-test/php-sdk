<?php

namespace VoltTest;

use VoltTest\Checks\Blank;
use VoltTest\Checks\Check;
use VoltTest\Data\Data;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Constant;
use VoltTest\Load\Load;
use VoltTest\Load\Stages;

/**
 * What `$test->scenario()` returns: a scenario written in the test file.
 */
final class ScenarioBuilder
{
    // The keys of a scenario's load, in the definition's field order.
    private const LOAD_KEYS = [
        'type', 'rate', 'time_unit', 'duration', 'stages', 'virtual_users', 'preallocated_virtual_users',
        'max_virtual_users', 'initial_virtual_users', 'stop_grace', 'ramp_down_grace',
    ];

    private string $name;

    private string $description;

    // Null means no weight set; toArray() then emits none.
    private ?int $weight;

    private ?string $thinkTime = null;

    // auto_handle_cookies; null means cookies(bool) was never called, so the engine default applies.
    private ?bool $autoHandleCookies = null;

    /** @var array<string, string> Preset cookies by name, set by cookies(array); empty means none. */
    private array $cookies = [];

    /** @var array<string, string> Vars by name; empty means none. */
    private array $vars = [];

    private bool $runOnce = false;

    private bool $teardown = false;

    /** @var list<Step|StepGroup> */
    private array $steps = [];

    /**
     * Names already used in this scenario by steps, step groups and the steps inside them, each with
     * the folder a step reads its relative multipart file paths from; null for the current directory.
     *
     * @var array<string, string|null>
     */
    private array $stepNames = [];

    // The step group whose closure is running. One at a time, so a refused group can be dropped with
    // everything added since.
    private ?StepGroup $openGroup = null;

    private ?Data $data = null;

    /** @var list<string|array{expr: string, abort_on_fail: true, delay_abort?: string}> */
    private array $thresholds = [];

    /** @var array<string, mixed>|null The load object as written; null means load() was never called. */
    private ?array $load = null;

    private ?string $startAt = null;

    /**
     * @internal use VoltTest::scenario()
     *
     * @param string|null $folder where a relative data file path is read from; null for the current directory
     * @param string|null $class the UserClass::key() of the scenario class; null for an inline scenario
     */
    public function __construct(
        string $name,
        string $description = '',
        ?int $weight = null,
        private readonly ?string $folder = null,
        private readonly ?string $class = null,
    ) {
        $this->name = $name;
        $this->description = $description;
        $this->weight = $weight;
    }

    public function __clone()
    {
        foreach ($this->steps as $i => $step) {
            $this->steps[$i] = clone $step;
        }
        // A closure that is running adds its steps to the original only.
        $this->openGroup = null;
    }

    /**
     * @internal use ScenarioConfig::name()
     *
     * @throws ConfigException when the name is blank or not valid UTF-8
     */
    public function rename(string $name): void
    {
        if (preg_match('//u', $name) !== 1) {
            throw new ConfigException($this->prefix() . 'name() must be valid UTF-8');
        }
        if (trim($name) === '') {
            throw new ConfigException($this->prefix() . 'name() must not be blank');
        }
        $this->name = $name;
    }

    /**
     * @internal use ScenarioConfig::description()
     */
    public function describe(string $description): void
    {
        $this->description = $description;
    }

    /**
     * @internal use ScenarioConfig::weight()
     *
     * @param int|null $weight null for no weight
     *
     * @throws ConfigException when the weight is below 1
     */
    public function weigh(?int $weight): void
    {
        if ($weight !== null && $weight < 1) {
            throw new ConfigException($this->prefix() . sprintf('weight must be 1 or more, got %d; leave it out for no weight', $weight));
        }
        $this->weight = $weight;
    }

    /**
     * Adds a step after the earlier steps. An empty name throws an `InvalidStepException`.
     *
     * Example: $scenario->step('Home')->get('https://example.com/')
     *
     * @throws ConfigException when a step or step group of this scenario already has the name, steps
     *                         inside step groups included
     */
    public function step(string $name): Step
    {
        return $this->addStep($name);
    }

    /**
     * step() for a step that takes the name prefix and the folder of its relative multipart file
     * paths from $origin.
     *
     * @internal use step() or Steps::step()
     *
     * @throws ConfigException as step() does
     */
    public function addStep(string $name, StepsOrigin $origin = new StepsOrigin()): Step
    {
        $step = $this->newStep($name, $origin);
        $this->steps[] = $step;

        return $step;
    }

    /**
     * A new step under a name of this scenario, which the caller puts among its steps.
     *
     * @internal use step() or Steps::step()
     *
     * @throws ConfigException when the name is already used in this scenario
     */
    public function newStep(string $name, StepsOrigin $origin = new StepsOrigin()): Step
    {
        // Step refuses '0' as it refuses ''. A name that is not valid UTF-8 counts as blank.
        $name = $this->unusedName('step', $name, $name !== '0' && ! Blank::is($name), $origin);
        $step = new Step($name);
        $this->stepNames[$name] = $origin->folder;

        return $step;
    }

    /**
     * Adds a step group with the steps the closure creates.
     *
     * @internal use Steps::repeat()
     *
     * @param \Closure(Steps): mixed $build
     * @param StepsOrigin $origin as addStep() takes it, for the group and the steps of the closure
     *
     * @throws ConfigException as Steps::repeat() describes; the steps are as before then, and also
     *                         when the closure throws
     */
    public function addGroup(
        string $name,
        string $until,
        int $max,
        #[\SensitiveParameter]
        \Closure $build,
        StepsOrigin $origin = new StepsOrigin(),
    ): void {
        if ($this->openGroup !== null) {
            throw new ConfigException(
                $this->groupPrefix($this->openGroup->getName()) . 'repeat() cannot be used inside a step group, which only holds steps'
            );
        }
        if (preg_match('//u', $name) !== 1) {
            throw new ConfigException($this->prefix() . 'repeat() name must be valid UTF-8');
        }
        if (Blank::is($name)) {
            throw new ConfigException($this->prefix() . 'repeat() name is blank; pass a name for the step group');
        }
        $name = $this->unusedName('step group', $name, true, $origin);

        try {
            $group = new StepGroup($name, Repeat::check($until, $max));
        } catch (ConfigException $e) {
            throw new ConfigException($this->groupPrefix($name) . $e->getMessage(), 0, $e);
        }
        $steps = count($this->steps);
        $stepNames = count($this->stepNames);
        $this->steps[] = $group;
        $this->stepNames[$name] = null;
        $this->openGroup = $group;

        try {
            $build(new Steps($this, $group, $origin));
            if ($group->steps() === []) {
                throw new ConfigException($this->groupPrefix($name) . 'repeat() needs at least one step; add it to the Steps its closure gets');
            }
        } catch (\Throwable $e) {
            // Both only grow, so this drops what was added since.
            $this->steps = array_slice($this->steps, 0, $steps);
            $this->stepNames = array_slice($this->stepNames, 0, $stepNames, preserve_keys: true);

            throw $e;
        } finally {
            $this->openGroup = null;
        }
    }

    /**
     * How many names the steps, the step groups and the steps inside them use.
     *
     * @internal
     */
    public function countNames(): int
    {
        return count($this->stepNames);
    }

    /**
     * Whether the closure that adds the group's steps is still running.
     *
     * @internal
     */
    public function isOpen(StepGroup $group): bool
    {
        return $this->openGroup === $group;
    }

    /**
     * Adds the steps the closure creates, after any earlier steps. The closure's return value is ignored.
     * Steps::repeat() adds a step group: several steps that run again until an expression is true.
     * Steps::include() adds the steps of a class that several scenarios share.
     *
     * Example: $scenario->steps(function (Steps $s) {
     *     $s->step('Home')->get('/');
     *     $s->step('Cart')->get('/cart');
     * })
     *
     * @param \Closure(Steps): mixed $build
     */
    public function steps(#[\SensitiveParameter] \Closure $build): self
    {
        $build(new Steps($this));

        return $this;
    }

    /**
     * Sets the pause after each step: a fixed duration, or a range 'MIN-MAX' for a random pause
     * between the two. A later call replaces it. With $max, the pause is random between $thinkTime
     * and $max, and each of the two is one duration, not a range.
     *
     * Example: $scenario->thinkTime('1s-3s')
     * Example: $scenario->thinkTime(Duration::seconds(2))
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
     * With false, the scenario doesn't keep the cookies that responses set. With true, the default, it
     * keeps them and sends them back. Every iteration starts without them, as a new visitor, unless the
     * scenario has a oncePerVu() step: then each virtual user keeps them. Scenarios never share them.
     *
     * With an array, sets cookies every request of this scenario sends, by name, as
     * VoltTest::cookies() does: one of the same name replaces the test's, and a step's cookies()
     * replaces one. Each kind of call replaces only its own earlier setting, and an empty array
     * removes the scenario's cookies.
     *
     * Example: $scenario->cookies(false)
     * Example: $scenario->cookies(['locale' => 'de-DE', 'cart' => '${cart_id}'])
     *
     * @param array<array-key, mixed>|bool $cookies false or true, or values by cookie name as
     *                                              VoltTest::cookies() takes them.
     *
     * @throws ConfigException naming the scenario and the cookie, never its value, when a name is
     *                         not a cookie name, or a value is not a string, is not valid UTF-8 or
     *                         holds a CR, LF or NUL; nothing is changed then
     */
    public function cookies(#[\SensitiveParameter] array|bool $cookies): self
    {
        if (is_bool($cookies)) {
            $this->autoHandleCookies = $cookies;

            return $this;
        }

        try {
            $this->cookies = Cookies::check($cookies, 'cookies()');
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * Sets variables for the virtual users running this scenario, read as ${name} in its steps, as
     * VoltTest::vars() does for the test: one of the same name replaces the test's. They have the
     * lowest precedence: a CSV column or JSON key, an extracted value or a built-in of the same name
     * wins. A later call replaces them all, and an empty array removes the scenario's vars.
     *
     * Example: $scenario->vars(['currency' => 'CHF'])
     *
     * @param array<array-key, mixed> $vars Values by name, as VoltTest::vars() takes them.
     *
     * @throws ConfigException naming the scenario and the var, never its value, when a name is not
     *                         a variable name or is reserved, or a value is not a string; nothing is
     *                         changed then
     */
    public function vars(#[\SensitiveParameter] array $vars): self
    {
        try {
            $this->vars = Vars::check($vars, 'vars()');
        } catch (ConfigException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * Gives this scenario a load of its own, which sets a number of virtual users (Load::constant(),
     * Load::stages()) or of iterations started per second (Load::rate(), Load::rampingRate()). It runs
     * only this scenario, alongside the test's load and independent of it. The scenario is then never
     * picked by weight, so it takes no weight, and stopGrace applies to this load only. A later call
     * replaces it. A runOnce() or teardown() scenario takes no load. When every load scenario has its
     * own load, the test takes no load() of its own.
     *
     * Example: $test->scenario('Admin dashboard')->load(Load::constant(virtualUsers: 5, duration: '4m', stopGrace: '10s'))->startAt('1m')
     * Example: $test->scenario('API')->load(Load::rate(rps: 50, duration: '5m', preallocatedVirtualUsers: 30, maxVirtualUsers: 100))
     *
     * @throws ConfigException naming the scenario when a Load::constant() has no duration or has a
     *                         rampUp, which a scenario's load does not take, or a Load::stages() or
     *                         Load::rampingRate() has no rampTo() or hold() step, or a
     *                         Load::rampingRate() never goes above a rate of 0, or a Load::stages()
     *                         never goes above 0 virtual users; nothing is changed then
     */
    public function load(Load $load): self
    {
        try {
            $array = ['type' => $load->type()] + $load->toArray();
        } catch (VoltTestException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }
        // The definition format refuses this on a scenario's load only.
        if ($load instanceof Stages && ($array['initial_virtual_users'] ?? 0) <= 0 && ! self::anyTargetAboveZero($array['stages'] ?? [])) {
            throw new ConfigException($this->prefix() . 'Load::stages() never goes above 0 virtual users, so the scenario would do nothing; '
                . 'rampTo() a target above 0, or set initialVirtualUsers above 0');
        }
        if ($load instanceof Constant) {
            if (! array_key_exists('duration', $array)) {
                throw new ConfigException($this->prefix() . "Load::constant() needs duration on a scenario, how long its virtual users run, such as '5m'");
            }
            if (array_key_exists('ramp_up', $array)) {
                throw new ConfigException($this->prefix() . 'Load::constant() rampUp does not apply to a scenario\'s load; '
                    . 'leave rampUp out, or ramp up with Load::stages()');
            }
        }
        $this->load = self::inLoadKeyOrder($load->type(), $array);

        return $this;
    }

    private static function anyTargetAboveZero(mixed $stages): bool
    {
        foreach (is_array($stages) ? $stages : [] as $stage) {
            if (is_array($stage) && ($stage['target'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $load
     *
     * @return array<string, mixed>
     *
     * @throws \LogicException when the load has a key LOAD_KEYS does not list
     */
    private static function inLoadKeyOrder(string $type, array $load): array
    {
        foreach (array_keys($load) as $key) {
            if (! in_array($key, self::LOAD_KEYS, true)) {
                throw new \LogicException(sprintf("Scenario::load(): a '%s' load wrote the key '%s', which a scenario's load does not list", $type, $key));
            }
        }
        $ordered = [];
        foreach (self::LOAD_KEYS as $key) {
            if (array_key_exists($key, $load)) {
                $ordered[$key] = $load[$key];
            }
        }

        return $ordered;
    }

    /**
     * Starts this scenario's own load() this long after the test starts, instead of with it. A later call
     * replaces it. The test lasts until the last load ends.
     *
     * Example: $scenario->load(Load::constant(virtualUsers: 5, duration: '4m'))->startAt('1m')
     *
     * @param Duration|string $startAt How long after the start of the test, greater than zero, such as `'30s'`.
     *
     * @throws ConfigException naming the scenario when the value is not a duration greater than zero;
     *                         toArray(), run() and cloud() also throw when the scenario has no load()
     */
    public function startAt(Duration|string $startAt): self
    {
        try {
            $this->startAt = DurationArgument::positive('start_at', $startAt);
        } catch (VoltTestException $e) {
            throw new ConfigException($this->prefix() . $e->getMessage(), 0, $e);
        }

        return $this;
    }

    /**
     * Makes this a setup scenario: one virtual user runs it once before the load starts, and every
     * iteration starts with the values it extracts, readable as ${name}. No other scenario may extract a
     * name this one extracts, or use it as a forEach() variable: the engine refuses the test. A data
     * column of the same name is not refused, and its value is used instead. Its cookies are not shared:
     * extract one with extractCookie() and send it with cookies() on the other scenarios. It takes no
     * weight, no oncePerVu(), repeat() or forEach() step, and no step group. VoltTest Cloud refuses
     * run_once scenarios for now; run() runs them.
     *
     * When one of its requests fails, the load doesn't start, and run() throws an `EngineException`
     * instead of returning a result. To run a step once for each virtual user, such as a login, use
     * oncePerVu().
     *
     * Example: $test->scenario('Seed')->runOnce()->step('Create')->post('/products')->json(['name' => 'Load test'])->extractJson('product_id', 'id', required: true)
     */
    public function runOnce(): static
    {
        $this->runOnce = true;

        return $this;
    }

    /**
     * Makes this a teardown scenario: it runs once after every virtual user has stopped, with the setup
     * variables readable, e.g. to delete seeded data. It takes no weight, no oncePerVu(), repeat() or
     * forEach() step, and no step group. VoltTest Cloud refuses teardown scenarios for now; run() runs
     * them.
     *
     * A failed request here counts as a failed request of the test. So the result is Failed, unless the
     * test has an error limit of its own that allows it.
     *
     * Example: $test->scenario('Cleanup')->teardown()->step('Delete')->delete('/products/${product_id}')
     */
    public function teardown(): static
    {
        $this->teardown = true;

        return $this;
    }

    /**
     * Sets the data file whose rows the steps read: a CSV column or a JSON key is ${name}, and wins
     * over a var of the same name. A later call replaces it.
     *
     * Example: $scenario->data(Csv::file('users.csv', mode: Csv::UNIQUE))
     * Example: $scenario->data(Data::json('users.json', mode: Data::UNIQUE))
     */
    public function data(Data $data): self
    {
        $this->data = $data;

        return $this;
    }

    /**
     * Sets pass/fail limits (thresholds) for this scenario. An empty list clears them; a later call
     * replaces them.
     *
     * Example: $scenario->thresholds(['p95 < 800ms', 'iteration_duration < 10s'])
     * Example: $scenario->thresholds([Threshold::p95(below: '500ms'), Threshold::errorRate(below: '1%')->abortOnFail()])
     *
     * @param array<array-key, mixed> $thresholds A list of limits, each a string or a `Threshold`.
     *
     * @throws ConfigException when an entry is not a string or a `Threshold`, is written wrong, such as
     *                         `'p95 500ms'`, or uses `bytes_sent` or `bytes_received`. The message names
     *                         the entry, such as `thresholds[0]`.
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
     * The scenario name, as passed to VoltTest::scenario() or set by the scenario class.
     *
     * Example: echo $scenario->getName();
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * The UserClass::key() of the scenario class, or null for an inline scenario.
     *
     * @internal
     */
    public function getClass(): ?string
    {
        return $this->class;
    }

    /**
     * The weight, as passed to `VoltTest::scenario()` or set by the scenario class; null when none is set.
     *
     * Example: echo $scenario->getWeight() ?? 'no weight';
     */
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
     * Whether load() was called, so the scenario runs its own load and is never picked by weight.
     *
     * @internal
     */
    public function hasOwnLoad(): bool
    {
        return $this->load !== null;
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
        foreach ($this->leafSteps() as $step) {
            $relative = $step->relativeUrl();
            if ($relative !== null) {
                return $relative;
            }
        }

        return null;
    }

    /**
     * Each step with forEach(), as its name and the variable it sets.
     *
     * @internal
     *
     * @return \Generator<string, string>
     */
    public function forEachVars(): \Generator
    {
        foreach ($this->leafSteps() as $name => $step) {
            $var = $step->forEachVar();
            if ($var !== null) {
                yield $name => $var;
            }
        }
    }

    /**
     * The scenario definition. Keys that are not set are left out; description is always written.
     *
     * Example: print_r($scenario->toArray());
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when runOnce() and teardown() are both called, a runOnce() or teardown()
     *                         scenario has a weight, a load(), a step group or a oncePerVu(), repeat() or
     *                         forEach() step, a step inside a step group has oncePerVu(), repeat() or
     *                         forEach(), a scenario with load() has a weight, startAt() is set without
     *                         load(), every step is oncePerVu(), a step has clearCookies() although the
     *                         scenario has `cookies(false)`, or a forEach() sets a variable that a step
     *                         extracts or the scenario's vars() has
     * @throws VoltTestException when a step can't be written
     */
    public function toArray(): array
    {
        return $this->build($this->data?->toArray());
    }

    /**
     * toArray() with the data file resolved to an absolute path, and each multipart file at the
     * path FileCheck::runPath() gives, for the engine run.
     *
     * @internal
     *
     * @param bool $forCloud whether the cloud stores the multipart file paths
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when the data file or a multipart file does not exist, FileCheck::runPath()
     *                         refuses a multipart file, or a runOnce(), teardown(), load(), startAt(),
     *                         oncePerVu(), repeat(), forEach() or step group rule is broken as toArray()
     *                         describes
     * @throws VoltTestException when a step can't be written
     */
    public function toRunArray(bool $forCloud = false): array
    {
        $array = $this->build($this->data?->toRunArray($this->name, $this->folder));
        $paths = [];
        foreach ($this->leafSteps() as $name => $step) {
            foreach ($step->filePaths() as $field => $path) {
                $paths[$name][$field] = FileCheck::runPath($this->name, $name, $field, $path, $this->stepNames[$name], $forCloud);
            }
        }
        /** @var list<array{name: string, request: array{files: \stdClass}, steps?: list<array{name: string, request: array{files: \stdClass}}>}> $entries */
        $entries = $array['steps'];
        foreach ($entries as $entry) {
            foreach ($entry['steps'] ?? [$entry] as $step) {
                foreach ($paths[$step['name']] ?? [] as $field => $path) {
                    // build() made this object, so $array gets the path and the step keeps the one it was given.
                    $files = $step['request']['files'];
                    $files->{$field} = ['path' => $path] + (array) $files->{$field};
                }
            }
        }

        return $array;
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
        $this->checkClearCookies();
        $this->checkLoops();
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
        if ($this->autoHandleCookies !== null) {
            $array['auto_handle_cookies'] = $this->autoHandleCookies;
        }
        // A loop, not array_map: no frame takes a step, with its cookies and headers, as an argument.
        $array['steps'] = [];
        foreach ($this->steps as $step) {
            $array['steps'][] = $step->toArray();
        }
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
        if ($this->load !== null) {
            $array['load'] = $this->load;
        }
        if ($this->startAt !== null) {
            $array['start_at'] = $this->startAt;
        }
        if ($this->cookies !== []) {
            // An object even when every name is numeric, e.g. "1".
            $array['cookies'] = (object) $this->cookies;
        }
        if ($this->vars !== []) {
            $array['vars'] = (object) $this->vars;
        }

        return $array;
    }

    /**
     * The contract's run_once, teardown, load, start_at, once_per_vu and step group rules for one scenario.
     *
     * @throws ConfigException when the scenario breaks one
     */
    private function checkLifecycle(): void
    {
        if ($this->runOnce && $this->teardown) {
            throw new ConfigException($this->prefix() . 'teardown cannot be combined with run_once; call runOnce() or teardown(), not both');
        }
        $kind = $this->kind();
        if ($kind !== null && $this->weight !== null) {
            throw new ConfigException($this->prefix() . sprintf(
                'weight does not apply to a %s scenario, which is never picked for the load; leave the weight out',
                $kind
            ));
        }
        if ($this->load !== null) {
            if ($kind !== null) {
                throw new ConfigException($this->prefix() . sprintf(
                    'load does not apply to a %s scenario, which runs once; leave load() out',
                    $kind
                ));
            }
            if ($this->weight !== null) {
                throw new ConfigException($this->prefix() . 'weight does not apply to a scenario with its own load, '
                    . 'which is never picked by weight; leave the weight out');
            }
        } elseif ($this->startAt !== null) {
            throw new ConfigException($this->prefix() . 'start_at needs a load on this scenario; call load() too, or leave startAt() out');
        }
        if ($this->steps === []) {
            return;
        }
        $this->checkGroups($kind);
        $steps = 0;
        $repeated = 0;
        foreach ($this->leafSteps() as $name => $step) {
            $steps++;
            if (! $step->isOncePerVu()) {
                continue;
            }
            if ($kind !== null) {
                throw new ConfigException(sprintf(
                    "scenario '%s', step '%s': once_per_vu does not apply to a %s scenario, which runs once",
                    $this->name,
                    $name,
                    $kind
                ));
            }
            $repeated++;
        }
        if ($repeated === $steps) {
            throw new ConfigException($this->prefix() . 'steps must have at least one step without once_per_vu, '
                . 'or later iterations have nothing to run');
        }
    }

    /**
     * What a step group can't have or be in. Checked when the test is built, because runOnce(),
     * teardown() and the methods of its steps can be called after it is added.
     *
     * @param string|null $kind as kind() returns it
     *
     * @throws ConfigException naming the first step group of a runOnce() or teardown() scenario, or
     *                         the first step inside one with oncePerVu(), repeat() or forEach()
     */
    private function checkGroups(?string $kind): void
    {
        foreach ($this->steps as $group) {
            if (! $group instanceof StepGroup) {
                continue;
            }
            if ($kind !== null) {
                throw new ConfigException($this->groupPrefix($group->getName()) . sprintf(
                    'a step group does not apply to a %s scenario, which does not take loops yet',
                    $kind
                ));
            }
            foreach ($group->steps() as $step) {
                $refused = match (true) {
                    $step->isOncePerVu() => 'once_per_vu',
                    $step->isRepeated() => 'repeat',
                    $step->forEachVar() !== null => 'foreach',
                    default => null,
                };
                if ($refused !== null) {
                    throw new ConfigException(sprintf(
                        "scenario '%s', step '%s': %s does not apply to a step inside step group '%s'; leave it out, or move the step out of the group",
                        $this->name,
                        $step->getName(),
                        $refused,
                        $group->getName()
                    ));
                }
            }
        }
    }

    /**
     * The contract's clear_cookies rule: it has no effect when the scenario keeps no cookies.
     *
     * @throws ConfigException naming the first step with clearCookies() when cookies(false) is set
     */
    private function checkClearCookies(): void
    {
        if ($this->autoHandleCookies !== false) {
            return;
        }
        foreach ($this->leafSteps() as $name => $step) {
            if ($step->clearsCookies()) {
                throw new ConfigException(sprintf(
                    "scenario '%s', step '%s': clearCookies() has no effect when the scenario has cookies(false), "
                        . 'which keeps no cookies from responses; remove one of them',
                    $this->name,
                    $name
                ));
            }
        }
    }

    /**
     * The contract's repeat and foreach rules that depend on the rest of the scenario.
     *
     * @throws ConfigException naming the first step with repeat() or forEach() in a runOnce() or
     *                         teardown() scenario, or whose forEach() sets a variable that a step
     *                         extracts or the scenario's vars() has
     */
    private function checkLoops(): void
    {
        $kind = $this->kind();
        $extracted = [];
        foreach ($this->leafSteps() as $name => $step) {
            $loop = $step->isRepeated() ? 'repeat' : ($step->forEachVar() !== null ? 'foreach' : null);
            if ($kind !== null && $loop !== null) {
                throw new ConfigException(sprintf(
                    "scenario '%s', step '%s': %s does not apply to a %s scenario, which does not take loops yet",
                    $this->name,
                    $name,
                    $loop,
                    $kind
                ));
            }
            foreach ($step->variableNames() as $variable) {
                $extracted[$variable] = true;
            }
        }
        // After the walk, so a later step's extractor counts too.
        foreach ($this->forEachVars() as $name => $var) {
            $owner = match (true) {
                isset($extracted[$var]) => 'is extracted by a step of this scenario',
                array_key_exists($var, $this->vars) => "is in this scenario's vars()",
                default => null,
            };
            if ($owner !== null) {
                throw new ConfigException(sprintf(
                    "scenario '%s', step '%s': forEach() var %s %s; use another name",
                    $this->name,
                    $name,
                    Check::quoteShort($var),
                    $owner
                ));
            }
        }
    }

    /**
     * run_once or teardown, or null for a load scenario.
     */
    private function kind(): ?string
    {
        return $this->runOnce ? 'run_once' : ($this->teardown ? 'teardown' : null);
    }

    /**
     * Every step that sends a request, by name, in order, with each step group replaced by its steps:
     * the one place that walks the steps.
     *
     * @return \Generator<string, Step>
     */
    private function leafSteps(): \Generator
    {
        foreach ($this->steps as $entry) {
            foreach ($entry instanceof StepGroup ? $entry->steps() : [$entry] as $step) {
                yield $step->getName() => $step;
            }
        }
    }

    /**
     * The name as it is written: $name, with the prefix of $origin in front when it takes one.
     *
     * @param string $what what the name is for: "step" or "step group"
     *
     * @throws ConfigException when a step, a step group or a step inside one has the name
     */
    private function unusedName(string $what, string $name, bool $takesPrefix, StepsOrigin $origin): string
    {
        $name = $takesPrefix ? $origin->prefix . $name : $name;
        if (! array_key_exists($name, $this->stepNames)) {
            return $name;
        }
        $message = sprintf("%s name '%s' is already used; step names must be unique within a scenario", $what, $name);
        // Another prefix can't help against a name the included class itself added.
        $before = array_slice($this->stepNames, 0, $origin->namesBefore, preserve_keys: true);
        if ($takesPrefix && array_key_exists($name, $before)) {
            $message .= sprintf('. %s adds it; pass a different prefix: to include()', UserClass::label($origin->including[count($origin->including) - 1] ?? ''));
        }

        throw new ConfigException($this->prefix() . $message);
    }

    private function prefix(): string
    {
        return sprintf("scenario '%s': ", $this->name);
    }

    private function groupPrefix(string $group): string
    {
        return sprintf("scenario '%s', step group '%s': ", $this->name, $group);
    }
}
