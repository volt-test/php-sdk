<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * The engine binary a test runs on. Pass one to VoltTest::engine().
 *
 * Example: $test->engine(Engine::at('/usr/local/bin/volt-test'))
 */
final class Engine
{
    private function __construct(private readonly ?string $path)
    {
    }

    /**
     * The engine binary at the given path. The path is not checked until the test runs.
     *
     * @throws ConfigException when the path is blank
     */
    public static function at(string $path): self
    {
        if (trim($path) === '') {
            throw new ConfigException('Engine::at() needs the path of the engine binary, got an empty string');
        }

        return new self($path);
    }

    /**
     * The engine binary the SDK installs in Composer's bin directory, looked up when the test runs.
     * When it is missing or another version, the run downloads it first, checks its SHA-256 and
     * prints nothing.
     */
    public static function locate(): self
    {
        return new self(null);
    }

    /**
     * The binary path. For locate(), this installs the engine when it is missing or another version.
     *
     * @internal
     *
     * @throws \RuntimeException when locate() can't install the engine
     */
    public function binaryPath(): string
    {
        return $this->path ?? Platform::ensureInstalled();
    }
}
