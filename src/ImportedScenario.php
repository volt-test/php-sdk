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
     * Checks that the data file exists, and each multipart file given by path, in every step, steps
     * inside step groups included. A multipart value that is not a non-blank path without a line
     * break or NUL is left to the engine, which reports it with its path in the definition.
     *
     * @throws ConfigException naming the scenario, and the step and form field of a multipart file, of
     *                         the first missing file
     */
    public function checkFiles(): void
    {
        $this->checkDataFile($this->definition->data_config ?? null);
        $this->checkStepFiles($this->definition->steps ?? null);
    }

    /**
     * Leaves a data_config with data_content to the engine, which then never opens data_source, and a
     * data_source that is missing, blank or not a string.
     *
     * @throws ConfigException when the data file does not exist
     */
    private function checkDataFile(#[\SensitiveParameter] mixed $config): void
    {
        if (! $config instanceof \stdClass || ($config->data_content ?? '') !== '') {
            return;
        }
        $path = $config->data_source ?? null;
        if (! is_string($path) || Blank::is($path)) {
            return;
        }
        // The engine removes '..' and a last '.' from the path as text, so it can open a file that PHP doesn't find.
        if (preg_match('~(?:\A|[/\\\\])\.\.(?:[/\\\\]|\z)|[/\\\\]\.\z~', $path) === 1) {
            return;
        }
        // From PHP 8.6, file_exists() throws a ValueError for a path with a NUL byte.
        if (! str_contains($path, "\0") && file_exists($path)) {
            return;
        }

        throw new ConfigException(sprintf(
            "scenario '%s': data_config.data_source file not found: '%s'%s",
            $this->name,
            Address::inText(str_replace("\0", '\0', $path)),
            Paths::isAbsolute($path) ? '' : '; a relative path is read from the current directory'
        ));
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
