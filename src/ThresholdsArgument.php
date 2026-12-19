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
    // Iteration metrics describe whole scenario runs, so a step can't use them.
    private const NOT_ON_A_STEP = [
        'iteration_duration',
        'iteration_duration_avg',
        'iteration_duration_min',
        'iteration_duration_max',
        'iteration_duration_p50',
        'iteration_duration_p75',
        'iteration_duration_p90',
        'iteration_duration_p95',
        'iteration_duration_p99',
        'iteration_duration_p99.9',
        'iterations',
        'dropped_iterations',
        'interrupted_iterations',
    ];

    // The white space the engine skips around a metric name.
    private const SPACE = " \t\n\r";

    /**
     * @param array<array-key, mixed> $thresholds
     * @param bool $step true for a step's thresholds, which can't use the iteration metrics
     *
     * @return list<string>
     *
     * @throws ConfigException when the value is not a list of non-blank strings, or, on a step,
     *                         an entry uses an iteration metric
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
            if ($step) {
                $metric = self::metric($threshold);
                if (in_array($metric, self::NOT_ON_A_STEP, true)) {
                    throw new ConfigException(sprintf(
                        'thresholds[%d]: %s is not available on a step; use it on the test or a scenario',
                        $i,
                        $metric
                    ));
                }
            }
            $checked[] = $threshold;
        }

        return $checked;
    }

    // The metric name as the engine reads it: after leading white space, up to white space or an operator.
    private static function metric(string $threshold): string
    {
        $rest = ltrim($threshold, self::SPACE);

        return substr($rest, 0, strcspn($rest, self::SPACE . '<>=!'));
    }

    private static function describe(mixed $value): string
    {
        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }
}
