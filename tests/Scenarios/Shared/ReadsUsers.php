<?php

namespace Tests\Scenarios\Shared;

use VoltTest\Data\Csv;
use VoltTest\ScenarioConfig;

/**
 * Sets the data file from a folder that has no users.csv.
 */
trait ReadsUsers
{
    public function configure(ScenarioConfig $c): void
    {
        $c->data(Csv::file('users.csv'));
    }
}
