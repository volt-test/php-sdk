<?php

namespace Tests\Scenarios\Shared;

use VoltTest\Steps;

/**
 * Adds an upload step from a folder that has no file to upload.
 */
trait UploadsAFile
{
    public function __construct(private readonly string $path)
    {
    }

    public function steps(Steps $s): void
    {
        $s->step('Send')->post('/multipart')->multipart(files: ['doc' => $this->path]);
    }
}
