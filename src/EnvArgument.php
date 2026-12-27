<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * Reads the env argument of VoltTest::run() and VoltTest::cloud(). No message repeats a value.
 *
 * @internal
 */
final class EnvArgument
{
    private const PREFIX = 'VOLT_TEST_ENV_';

    /**
     * The ${env.NAME} values, by the name of the variable the engine reads each from.
     *
     * @param array<array-key, mixed> $env
     * @param string $where the call a message names, e.g. 'run()'
     *
     * @return array<string, string>
     *
     * @throws ConfigException when an entry of $env is not a name and a string
     */
    public static function variables(#[\SensitiveParameter] array $env, string $where): array
    {
        $variables = [];
        foreach ($env as $name => $value) {
            if (! is_string($name)) {
                throw new ConfigException(sprintf('%s env must map names to values; entry %d has no name', $where, $name));
            }
            // The engine's rule for ${env.NAME}; it skips any other variable without a word.
            if (preg_match('/\A[A-Za-z0-9_]+\z/', $name) !== 1) {
                throw new ConfigException(sprintf("%s env names may only hold letters, digits and '_', got '%s'", $where, $name));
            }
            if (! is_string($value)) {
                throw new ConfigException(sprintf("%s env '%s' must be a string, got %s", $where, $name, get_debug_type($value)));
            }
            if (str_contains($value, "\0")) {
                throw new ConfigException(sprintf("%s env '%s' must not hold a NUL byte", $where, $name));
            }
            $variables[self::PREFIX . $name] = $value;
        }

        return $variables;
    }
}
