<?php

namespace VoltTest;

use VoltTest\Checks\Check;
use VoltTest\Exceptions\ConfigException;

/**
 * Checks vars for VoltTest::vars(), ScenarioBuilder::vars() and fromJson(). No message repeats a
 * var's value.
 *
 * @internal
 */
final class Vars
{
    // Case-sensitive, as in the definition format: "Env" is a name like any other.
    private const RESERVED = ['env', 'fake'];

    /**
     * Whether $name is env or fake, which start the built-ins ${env.NAME} and ${fake.NAME}.
     */
    public static function isReserved(string $name): bool
    {
        return in_array($name, self::RESERVED, true);
    }

    /**
     * The vars by name, checked: each name ASCII letters, digits, '_' and '-' and not reserved,
     * each value a string. The engine checks the ${...} references in a value.
     *
     * @param array<array-key, mixed> $vars
     * @param string $where how the message starts: "vars()" or "fromJson(): vars"
     *
     * @return array<string, string>
     *
     * @throws ConfigException naming the var when a name or value is not accepted
     */
    public static function check(#[\SensitiveParameter] array $vars, string $where): array
    {
        $checked = [];
        foreach ($vars as $name => $value) {
            // PHP turns a numeric string key such as "1" into an int.
            $name = (string) $name;
            if (preg_match('/\A[a-zA-Z0-9_-]+\z/', $name) !== 1) {
                throw new ConfigException(sprintf(
                    "%s name %s is not a variable name; use ASCII letters, digits, '_' and '-' only",
                    $where,
                    Check::quoteShort($name)
                ));
            }
            if (self::isReserved($name)) {
                throw new ConfigException(sprintf(
                    "%s name '%s' is reserved for the \${env.NAME} and \${fake.NAME} built-ins; use another name",
                    $where,
                    $name
                ));
            }
            if (! is_string($value)) {
                throw new ConfigException(sprintf("%s value of '%s' must be a string, got %s", $where, $name, get_debug_type($value)));
            }
            $checked[$name] = $value;
        }

        return $checked;
    }
}
