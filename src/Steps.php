<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * Adds steps and step groups to a scenario from inside ScenarioBuilder::steps() or Scenario::steps(),
 * or steps to a step group from inside repeat().
 */
final class Steps
{
    // Wrapped: exception traces print this object, and the scenario holds cookies, headers and vars.
    private readonly \SensitiveParameterValue $scenario;

    private readonly ?\SensitiveParameterValue $group;

    /**
     * @internal
     *
     * @param string|null $folder where a relative multipart file path is read from; null for the current directory
     */
    public function __construct(
        #[\SensitiveParameter]
        ScenarioBuilder $scenario,
        #[\SensitiveParameter]
        ?StepGroup $group = null,
        private readonly ?string $folder = null,
    ) {
        $this->scenario = new \SensitiveParameterValue($scenario);
        $this->group = $group === null ? null : new \SensitiveParameterValue($group);
    }

    /**
     * Adds a step after the earlier steps of the scenario, or of the step group.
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
            return $this->scenario()->addStep($name, $this->folder);
        }
        $step = $this->scenario()->newStep($name, $this->folder);
        $group->add($step);

        return $step;
    }

    /**
     * Adds a step group after the scenario's earlier steps: the steps the closure adds run in order,
     * and then again until the expression $until is true, at most $max times. To repeat one step, use
     * Step::repeat().
     *
     * $until is evaluated after each pass. It is written as in Step::skipIf() and reads the same
     * names: status is that of the last request sent, whichever step sent it, and values extracted by
     * any step in the group can be read.
     *
     * Reaching $max with $until still false fails the run. An $until that can't be evaluated, or is
     * not true or false, ends the loop at once and fails the same way. Both fail the check repeat_max,
     * as Step::repeat() describes, but its CheckResult::$step is the group's name and it counts no
     * request as failed. The scenario goes on with the step after the group. The result lists the
     * steps in the group by their own names, not the group.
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
     *                     and the steps inside them.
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
        $this->scenario()->addGroup($name, $until, $max, $steps, $this->folder);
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
