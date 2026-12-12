<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * Checks a thresholds argument, shared by the test and scenario levels.
 *
 * @internal
 */
final class ThresholdsArgument
{
    /**
     * @param array<array-key, mixed> $thresholds
     *
     * @return list<string>
     *
     * @throws ConfigException when the value is not a list of non-blank strings
     */
    public static function check(array $thresholds): array
    {
        if (! array_is_list($thresholds)) {
            throw new ConfigException("thresholds must be a list of strings, such as ['p95 < 500ms']");
        }
        $checked = [];
        foreach ($thresholds as $i => $threshold) {
            if (! is_string($threshold) || trim($threshold) === '') {
                throw new ConfigException(sprintf(
                    "thresholds[%d] must be a non-blank string such as 'p95 < 500ms', got %s",
                    $i,
                    self::describe($threshold)
                ));
            }
            $checked[] = $threshold;
        }

        return $checked;
    }

    private static function describe(mixed $value): string
    {
        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }
}
