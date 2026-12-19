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
     * @param array<array-key, mixed> $thresholds threshold strings and Threshold rules
     * @param bool $step true for a step's thresholds, which can't use the iteration metrics
     *
     * @return list<string|array{expr: string, abort_on_fail: true, delay_abort?: string}>
     *
     * @throws ConfigException when the value is not a list of non-blank strings and Threshold
     *                         rules, or an entry has a problem ThresholdExpression::problem() reports
     */
    public static function check(array $thresholds, bool $step = false): array
    {
        if (! array_is_list($thresholds)) {
            throw new ConfigException("thresholds must be a list of strings, such as ['p95 < 500ms']");
        }
        $checked = [];
        foreach ($thresholds as $i => $threshold) {
            if ($threshold instanceof Threshold) {
                $expression = $threshold->expression();
            } elseif (is_string($threshold) && trim($threshold) !== '') {
                $expression = $threshold;
            } else {
                throw new ConfigException(sprintf(
                    "thresholds[%d] must be a non-blank string such as 'p95 < 500ms' or a Threshold, got %s",
                    $i,
                    self::describe($threshold)
                ));
            }
            // A Threshold was checked when built, but not for a step.
            $problem = ThresholdExpression::problem($expression, $step);
            if ($problem !== null) {
                throw new ConfigException(sprintf('thresholds[%d]: %s', $i, $problem));
            }
            $checked[] = $threshold instanceof Threshold ? $threshold->toDefinition() : $threshold;
        }

        return $checked;
    }

    private static function describe(mixed $value): string
    {
        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }
}
