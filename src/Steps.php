<?php

namespace VoltTest;

use VoltTest\Checks\Blank;
use VoltTest\Exceptions\ConfigException;

/**
 * Adds steps and step groups to a scenario from inside ScenarioBuilder::steps(), Scenario::steps() or
 * SharedSteps::steps(), or steps to a step group from inside repeat().
 */
final class Steps
{
    // Wrapped: exception traces print this object, and the scenario holds cookies, headers and vars.
    private readonly \SensitiveParameterValue $scenario;

    private readonly ?\SensitiveParameterValue $group;

    /**
     * @internal
     */
    public function __construct(
        #[\SensitiveParameter]
        ScenarioBuilder $scenario,
        #[\SensitiveParameter]
        ?StepGroup $group = null,
        private readonly StepsOrigin $origin = new StepsOrigin(),
    ) {
        $this->scenario = new \SensitiveParameterValue($scenario);
        $this->group = $group === null ? null : new \SensitiveParameterValue($group);
    }

    /**
     * Adds a step after the earlier steps of the scenario, or of the step group. In a class added with a
     * prefix, see include(), the prefix is part of its name. An empty name throws an
     * `InvalidStepException`.
     *
     * Example: $s->step('Home')->get('https://example.com/')
     *
     * @throws ConfigException when a step or step group of the scenario already has the name, steps
     *                         inside step groups included, or the closure of the step group has ended
     */
    public function step(string $name): Step
    {
        $this->checkOpen();
        $group = $this->group();
        if ($group === null) {
            return $this->scenario()->addStep($name, $this->origin);
        }
        $step = $this->scenario()->newStep($name, $this->origin);
        $group->add($step);

        return $step;
    }

    /**
     * Adds a step group after the earlier steps of the scenario. The steps that the closure adds run in
     * order, and then again until the expression $until is true, at most $max times. To repeat one step,
     * use Step::repeat().
     *
     * $until is evaluated after each pass. It is written as in Step::skipIf() and reads the same
     * names: status is that of the last request sent, whichever step sent it, and values extracted by
     * any step in the group can be read.
     *
     * Reaching $max with $until still false makes the result Failed. An $until that can't be
     * evaluated, or is not true or false, ends the loop at once and does the same. Both fail the check
     * repeat_max, as Step::repeat() describes, but its CheckResult::$step is the group's name and it
     * counts no request as failed. The scenario goes on with the step after the group. The result
     * lists the steps in the group by their own names, not the group.
     *
     * A loop that polls needs a think time, on a step in the group or on the scenario: without one its
     * requests follow each other at once.
     *
     * A step in the group can't have repeat(), forEach() or oncePerVu(), and a runOnce() or teardown()
     * scenario can't have a step group: toArray(), run() and cloud() throw.
     *
     * Example: $s->repeat('Wait for order', until: 'state == "ready"', max: 20, steps: function (Steps $group) {
     *     $group->step('Order')->get('/order')->extractJson('state', 'status');
     *     $group->step('Order events')->get('/order/events')->thinkTime('1s');
     * });
     *
     * @param string $name The group's name, unique in the scenario among its steps, its step groups
     *                     and the steps inside them. The prefix of include() is part of it.
     * @param int $max Most passes, from 1 to 1000.
     * @param \Closure(Steps): mixed $steps Adds the steps, at least one, to the Steps it gets. Its
     *                                      return value is ignored.
     *
     * @throws ConfigException naming the scenario when $name is blank, not valid UTF-8 or already
     *                         used, $until or $max is one Step::repeat() refuses, the closure adds no
     *                         step, or this is called inside a step group. The scenario's steps are
     *                         as before then, and also when the closure throws.
     */
    public function repeat(string $name, string $until, int $max, #[\SensitiveParameter] \Closure $steps): void
    {
        $this->checkOpen();
        $this->scenario()->addGroup($name, $until, $max, $steps, $this->origin);
    }

    /**
     * Adds the steps of a SharedSteps class here. With a prefix, each step and step group it adds is
     * named 'PREFIX: NAME', so the same class can be included twice and its steps are easy to find in
     * the result. Prefixes of nested includes add up. Names of extracted variables don't change.
     *
     * A relative file path in the class is read from the folder of its own file.
     *
     * Example: $s->include(LoginSteps::class, prefix: 'Auth')
     * Example: $s->include(new LoginSteps('admin'), prefix: 'Admin')
     *
     * @param class-string<SharedSteps>|SharedSteps $steps Pass an object when the constructor needs arguments.
     *
     * @throws ConfigException when the class can't be created from its name, is not a SharedSteps or
     *                         is a scenario class, the prefix is blank or not valid UTF-8, the class
     *                         includes itself, a name is already used, or the closure of the step
     *                         group has ended. The steps added before stay in the scenario then, and
     *                         also when the class throws, unless a repeat() around it throws too.
     */
    public function include(#[\SensitiveParameter] string|SharedSteps $steps, ?string $prefix = null): void
    {
        $this->checkOpen();
        $scenario = $this->scenario();
        if ($prefix !== null && preg_match('//u', $prefix) !== 1) {
            throw new ConfigException(sprintf("scenario '%s': include() prefix must be valid UTF-8", $scenario->getName()));
        }
        if ($prefix !== null && Blank::is($prefix)) {
            throw new ConfigException(sprintf("scenario '%s': include() prefix is blank; leave it out for no prefix", $scenario->getName()));
        }
        $shared = is_string($steps) ? UserClass::create($steps, SharedSteps::class, 'include()', example: 'LoginSteps') : $steps;
        if ($shared instanceof Scenario) {
            throw new ConfigException(sprintf(
                'include(): %s is a scenario class, and include() would not run its configure(); '
                    . 'move the shared steps to a class of their own that implements %s',
                UserClass::label($shared::class),
                SharedSteps::class
            ));
        }
        $including = [...$this->origin->including, $shared::class];
        // Full names: two anonymous classes can have the same label.
        $first = array_search($shared::class, $this->origin->including, true);
        if ($first !== false) {
            throw new ConfigException(sprintf(
                "scenario '%s': include() of %s inside itself: %s",
                $scenario->getName(),
                UserClass::label($shared::class),
                implode(' > ', array_map(UserClass::label(...), array_slice($including, $first)))
            ));
        }

        // Called from here, not from a helper: no frame takes the object as an argument.
        $shared->steps(new self($scenario, $this->group(), new StepsOrigin(
            UserClass::folder($shared),
            $prefix === null ? $this->origin->prefix : $this->origin->prefix . $prefix . ': ',
            $including,
            $scenario->countNames(),
        )));
    }

    /**
     * @throws ConfigException when these are the steps of a group whose closure has ended
     */
    private function checkOpen(): void
    {
        $group = $this->group();
        if ($group !== null && ! $this->scenario()->isOpen($group)) {
            throw new ConfigException(sprintf(
                "scenario '%s', step group '%s': the closure given to repeat() has ended; add every step inside it",
                $this->scenario()->getName(),
                $group->getName()
            ));
        }
    }

    private function scenario(): ScenarioBuilder
    {
        /** @var ScenarioBuilder $scenario */
        $scenario = $this->scenario->getValue();

        return $scenario;
    }

    private function group(): ?StepGroup
    {
        /** @var StepGroup|null $group */
        $group = $this->group?->getValue();

        return $group;
    }
}
