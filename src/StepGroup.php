<?php

namespace VoltTest;

/**
 * The step group Steps::repeat() adds to a scenario: steps that run in order, again until an
 * expression is true. Its rules are checked by ScenarioBuilder, which keeps the names.
 *
 * @internal
 */
final class StepGroup
{
    /** @var list<Step> */
    private array $steps = [];

    /**
     * @param array{until: string, max: int} $repeat as Repeat::check() returns it
     */
    public function __construct(
        private readonly string $name,
        private readonly array $repeat,
    ) {
    }

    public function __clone()
    {
        foreach ($this->steps as $i => $step) {
            $this->steps[$i] = clone $step;
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function add(Step $step): void
    {
        $this->steps[] = $step;
    }

    /**
     * @return list<Step>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    /**
     * @return array{name: string, repeat: array{until: string, max: int}, steps: list<array<string, mixed>>}
     *
     * @throws Exceptions\VoltTestException when a step can't be written
     */
    public function toArray(): array
    {
        $array = ['name' => $this->name, 'repeat' => $this->repeat, 'steps' => []];
        // A loop, not array_map: no frame takes a step, with its cookies and headers, as an argument.
        foreach ($this->steps as $step) {
            $array['steps'][] = $step->toArray();
        }

        return $array;
    }
}
