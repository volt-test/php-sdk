<?php

namespace VoltTest;

/**
 * A scenario as a class: extend it, add the steps in steps(), and pass the class to
 * VoltTest::scenarios(). It writes the same definition as the inline form, VoltTest::scenario().
 *
 * Example: final class BuyerScenario extends Scenario { public function steps(Steps $s): void { $s->step('Home')->get('/'); } }
 */
abstract class Scenario
{
    /**
     * Sets the scenario's name, weight, think time, data file and the other settings of the inline
     * form. Runs before steps(). The default sets nothing.
     *
     * Example: $c->thinkTime('1s-3s')->weight(70);
     * Example: $c->data(Csv::file('users.csv')) reads the users.csv next to this class file.
     */
    public function configure(ScenarioConfig $c): void
    {
    }

    /**
     * Adds the steps, as the closure given to ScenarioBuilder::steps() does.
     *
     * Example: $s->step('Upload')->post('/profile')->multipart(files: ['avatar' => 'avatar.png']) sends
     * the avatar.png next to this class file.
     * Example: $s->include(LoginSteps::class, prefix: 'Auth') adds the steps of a SharedSteps class.
     */
    abstract public function steps(Steps $s): void;
}
