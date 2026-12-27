<?php

namespace Tests\Scenarios;

use VoltTest\OnFail;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Uploads avatar.txt to a target that answers with the content of each file it gets.
 */
final class EchoUploadScenario extends Scenario
{
    public function configure(ScenarioConfig $c): void
    {
        $c->thinkTime('500ms');
    }

    public function steps(Steps $s): void
    {
        $s->step('Post the file')->post('/post')
            ->multipart(files: ['upload' => 'avatar.txt'])
            ->checkStatus(200)
            ->checkJsonMatches('files.upload', '(?s)^VTHEAD.*VTTAIL', onFail: OnFail::Fail);
    }
}
