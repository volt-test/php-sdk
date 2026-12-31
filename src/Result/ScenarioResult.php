<?php

namespace VoltTest\Result;

use VoltTest\Exceptions\VoltTestException;

/**
 * One scenario of the run: its steps, in definition order, and its iterations.
 *
 * Example: foreach ($result->scenario('Browse')->steps as $step) { echo $step->name, ': ', $step->p95, "\n"; }
 */
final readonly class ScenarioResult
{
    /**
     * @param string $name The scenario's name.
     * @param list<StepResult> $steps Every step of the scenario, including steps that never ran and
     *                                the steps inside step groups, but not the groups.
     * @param int $iterations The scenario's iterations that completed.
     * @param int $droppedIterations Iterations that should have started but were dropped, because no
     *                               virtual user was free. Only `Load::rate()` and
     *                               `Load::rampingRate()` drop iterations.
     * @param int $interruptedIterations Iterations cancelled when a stop or ramp-down grace ran
     *                                   out. They are not request errors and not in errorRate.
     */
    private function __construct(
        public string $name,
        public array $steps,
        public int $iterations,
        public int $droppedIterations,
        public int $interruptedIterations,
    ) {
    }

    /**
     * @param array<array-key, mixed> $scenario A scenario object of the result document, decoded.
     *
     * @internal
     */
    public static function fromArray(array $scenario): self
    {
        return new self(
            name: Fields::string($scenario, 'scenario_name') ?? '',
            steps: array_map(StepResult::fromArray(...), Fields::entries($scenario, 'steps')),
            iterations: Fields::int($scenario, 'iterations'),
            droppedIterations: Fields::int($scenario, 'dropped_iterations'),
            interruptedIterations: Fields::int($scenario, 'interrupted_iterations'),
        );
    }

    /**
     * The first step with this name.
     *
     * Example: $pay = $result->scenario('Checkout')->step('Pay'); printf("%d of %d failed\n", $pay->failedRequests, $pay->requests);
     *
     * @throws VoltTestException when the scenario has no step with this name
     */
    public function step(string $name): StepResult
    {
        foreach ($this->steps as $step) {
            if ($step->name === $name) {
                return $step;
            }
        }

        throw new VoltTestException(Fields::notFound(
            sprintf("Scenario '%s' has no step named '%s'.", $this->name, $name),
            'Its steps are',
            array_map(static fn (StepResult $step): string => $step->name, $this->steps),
        ));
    }
}
