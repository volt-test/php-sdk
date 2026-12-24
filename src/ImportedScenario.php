<?php

namespace VoltTest;

use VoltTest\Checks\Blank;
use VoltTest\Exceptions\ConfigException;

/**
 * A scenario read by VoltTest::fromJson(), kept as the decoded JSON tree so it is written back unchanged;
 * each body_json object or array, and each check's equals or contains number other than a plain integer, is a RawJson holding its text.
 *
 * @internal
 */
final readonly class ImportedScenario
{
    public function __construct(
        private string $name,
        private \stdClass $definition,
    ) {
    }

    public function getName(): string
    {
        return $this->name;
    }

    /**
     * The scenario as decoded in object mode: JSON objects are stdClass, so {} stays an object.
     */
    public function definition(): \stdClass
    {
        return $this->definition;
    }

    /**
     * Checks that each multipart file given by path exists, in every step, steps inside step
     * groups included. A value that is not a non-blank path without a line break or NUL is left
     * to the engine, which reports it with its path in the definition.
     *
     * @throws ConfigException naming the scenario, step and form field of the first missing file
     */
    public function checkFiles(): void
    {
        $this->checkStepFiles($this->definition->steps ?? null);
    }

    /**
     * @throws ConfigException naming the first missing file
     */
    private function checkStepFiles(#[\SensitiveParameter] mixed $steps): void
    {
        if (! is_array($steps)) {
            return;
        }
        foreach ($steps as $i => $step) {
            if (! $step instanceof \stdClass) {
                continue;
            }
            // A step group: its steps send the requests.
            if (is_array($step->steps ?? null) && $step->steps !== []) {
                $this->checkStepFiles($step->steps);

                continue;
            }
            $files = ($step->request ?? null) instanceof \stdClass ? $step->request->files ?? null : null;
            if (! $files instanceof \stdClass) {
                continue;
            }
            $name = is_string($step->name ?? null) ? $step->name : sprintf('steps[%d]', $i);
            foreach (get_object_vars($files) as $field => $file) {
                $path = $file instanceof \stdClass ? $file->path ?? null : null;
                if (is_string($path) && ! Blank::is($path) && strpbrk($path, "\r\n\0") === false) {
                    FileCheck::check($this->name, $name, (string) $field, $path);
                }
            }
        }
    }
}
