<?php

namespace Tests\Scenarios;

use VoltTest\File;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Uploads avatar.txt, unless it is given another path, in a step and in a step inside a step group.
 */
class UploadScenario extends Scenario
{
    public function __construct(private readonly string $path = 'avatar.txt')
    {
    }

    public function configure(ScenarioConfig $c): void
    {
        $c->thinkTime('10ms');
    }

    public function steps(Steps $s): void
    {
        $s->step('Send')->post('/multipart')
            ->multipart(fields: ['from' => 'step'], files: ['doc' => $this->path])
            ->checkStatus(200);
        $s->repeat('Until sent', until: 'status == 200', max: 3, steps: function (Steps $group): void {
            $group->step('Send in group')->post('/multipart')
                // PHP turns this field name into an int as an array key.
                ->multipart(fields: ['from' => 'group'], files: ['1' => File::path($this->path, filename: 'copy.txt', contentType: 'text/plain')])
                ->checkStatus(200);
        });
    }
}
