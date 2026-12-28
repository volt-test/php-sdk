<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * Checks the http and tls arguments of Scenario::run(): the arguments of VoltTest::http() and
 * VoltTest::tls(), by name. No message repeats a value.
 *
 * @internal
 */
final class OptionsArgument
{
    /**
     * @param 'http'|'tls' $method
     * @param array<array-key, mixed> $options
     *
     * @throws ConfigException when an entry has no name, a name the method doesn't take, or a value
     *                         of another type than its parameter
     */
    public static function check(string $method, #[\SensitiveParameter] array $options): void
    {
        $types = [];
        foreach ((new \ReflectionMethod(VoltTest::class, $method))->getParameters() as $parameter) {
            $types[$parameter->getName()] = explode('|', str_replace('?', 'null|', (string) $parameter->getType()));
        }
        foreach ($options as $name => $value) {
            if (! is_string($name)) {
                throw new ConfigException(sprintf('run() %s must map option names to values; entry %d has no name', $method, $name));
            }
            if (! isset($types[$name])) {
                throw new ConfigException(sprintf("run() %s has no option '%s'; it takes %s", $method, $name, implode(', ', array_keys($types))));
            }
            // PHP would convert the value: 'false' to true.
            if (! in_array(get_debug_type($value), $types[$name], true)) {
                throw new ConfigException(sprintf(
                    "run() %s option '%s' must be of type %s, got %s",
                    $method,
                    $name,
                    implode('|', array_diff($types[$name], ['null'])),
                    get_debug_type($value)
                ));
            }
        }
    }
}
