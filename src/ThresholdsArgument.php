<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * Checks a thresholds argument, shared by the test, scenario and step levels.
 *
 * @internal
 */
final class ThresholdsArgument
{
    /**
     * @param array<array-key, mixed> $thresholds
     * @param bool $step true for a step's thresholds, which can't use the iteration metrics
     *
     * @return list<string>
     *
     * @throws ConfigException when the value is not a list of non-blank strings, or an entry has a
     *                         problem ThresholdExpression::problem() reports
     */
    public static function check(array $thresholds, bool $step = false): array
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
            $problem = ThresholdExpression::problem($threshold, $step);
            if ($problem !== null) {
                throw new ConfigException(sprintf('thresholds[%d]: %s', $i, $problem));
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
