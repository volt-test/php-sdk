<?php

namespace VoltTest;

use VoltTest\Checks\Check;
use VoltTest\Exceptions\ConfigException;

/**
 * Checks preset cookies for VoltTest::cookies(), ScenarioBuilder::cookies(), Step::cookies() and
 * fromJson(). No message repeats a cookie value.
 *
 * @internal
 */
final class Cookies
{
    /**
     * The cookies by name, checked: each name an HTTP token, each value a valid UTF-8 string
     * with no CR, LF or NUL. The rest of the value rule needs the ${...} references resolved, so
     * the engine checks it.
     *
     * @param array<array-key, mixed> $cookies
     * @param string $where how the message starts: "cookies()" or "fromJson(): cookies"
     *
     * @return array<string, string>
     *
     * @throws ConfigException naming the cookie when a name or value is not accepted
     */
    public static function check(#[\SensitiveParameter] array $cookies, string $where): array
    {
        $checked = [];
        foreach ($cookies as $name => $value) {
            // PHP turns a numeric string key such as "1" into an int.
            $name = (string) $name;
            if (preg_match('/\A[a-zA-Z0-9\'`#$%&*+.^_|~!-]+\z/', $name) !== 1) {
                throw new ConfigException(sprintf(
                    "%s name %s is not a cookie name; use letters, digits and !#\$%%&'*+-.^_`|~ only, without spaces, '=' or ';'",
                    $where,
                    Check::quoteShort($name)
                ));
            }
            if (! is_string($value)) {
                throw new ConfigException(sprintf("%s value of '%s' must be a string, got %s", $where, $name, get_debug_type($value)));
            }
            if (strpbrk($value, "\r\n\0") !== false) {
                throw new ConfigException(sprintf("%s value of '%s' must not contain a line break (CR or LF) or NUL", $where, $name));
            }
            if (preg_match('//u', $value) !== 1) {
                throw new ConfigException(sprintf("%s value of '%s' must be valid UTF-8", $where, $name));
            }
            $checked[$name] = $value;
        }

        return $checked;
    }
}
