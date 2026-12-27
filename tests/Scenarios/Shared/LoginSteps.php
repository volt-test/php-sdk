<?php

namespace Tests\Scenarios\Shared;

use VoltTest\SharedSteps;
use VoltTest\Steps;

/**
 * Uploads the proof.txt of this folder in a step, and adds a step group.
 */
final class LoginSteps implements SharedSteps
{
    public function steps(Steps $s): void
    {
        $s->step('Login')->post('/multipart')
            ->multipart(fields: ['from' => 'shared'], files: ['proof' => 'proof.txt'])
            ->checkStatus(200);
        $s->repeat('Wait', until: 'status == 200', max: 3, steps: static function (Steps $group): void {
            $group->step('Poll')->get('/ready')->checkStatus(200);
        });
    }
}
