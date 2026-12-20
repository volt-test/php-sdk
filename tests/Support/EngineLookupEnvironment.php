<?php

namespace Tests\Support;

/**
 * Pins the variables Engine::locate() reads. Composer puts vendor/bin, which holds the real
 * engine, on PATH when it runs scripts, so a test that reaches locate() must set PATH itself.
 */
trait EngineLookupEnvironment
{
    /** @var array<string, string|false> */
    private array $savedLookupEnv = [];

    private ?string $emptyPathDir = null;

    /**
     * Unsets VOLTTEST_BINARY and points PATH at an empty temp dir, so locate() finds no engine
     * before Composer's bin directory.
     */
    protected function isolateEngineLookup(): void
    {
        foreach (['PATH', 'Path', 'VOLTTEST_BINARY'] as $name) {
            $this->savedLookupEnv[$name] ??= getenv($name);
        }

        $this->emptyPathDir = sys_get_temp_dir() . '/volt-test-empty-path-' . bin2hex(random_bytes(6));
        if (! mkdir($this->emptyPathDir)) {
            throw new \RuntimeException("Could not create {$this->emptyPathDir}");
        }
        putenv('VOLTTEST_BINARY');
        putenv('PATH=' . $this->emptyPathDir);
    }

    /**
     * The empty dir PATH points at after isolateEngineLookup().
     */
    protected function emptyPathDir(): string
    {
        if ($this->emptyPathDir === null) {
            throw new \LogicException('Call isolateEngineLookup() first');
        }

        return $this->emptyPathDir;
    }

    protected function restoreEngineLookup(): void
    {
        // PATH last: on Windows 'Path' and 'PATH' are the same variable.
        foreach (['VOLTTEST_BINARY', 'Path', 'PATH'] as $name) {
            if (array_key_exists($name, $this->savedLookupEnv)) {
                $value = $this->savedLookupEnv[$name];
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
        $this->savedLookupEnv = [];

        if ($this->emptyPathDir !== null) {
            @rmdir($this->emptyPathDir);
            $this->emptyPathDir = null;
        }
    }
}
