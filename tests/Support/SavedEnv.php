<?php

namespace Tests\Support;

/**
 * Sets environment variables with putenv() and puts back the values they had before the first
 * set(), unset ones included.
 */
final class SavedEnv
{
    /** @var array<string, string|false> */
    private array $saved = [];

    public function set(string $name, string $value): void
    {
        if (! array_key_exists($name, $this->saved)) {
            $this->saved[$name] = getenv($name);
        }
        putenv($name . '=' . $value);
    }

    public function restore(): void
    {
        foreach ($this->saved as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->saved = [];
    }
}
