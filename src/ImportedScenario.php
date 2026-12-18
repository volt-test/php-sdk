<?php

namespace VoltTest;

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
}
