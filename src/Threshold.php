<?php

namespace VoltTest;

use VoltTest\Checks\Comparison;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\VoltTestException;

/**
 * A pass/fail rule for thresholds(), on the test, a scenario or a step. It writes the same
 * definition as its string: Threshold::p95(below: '500ms') is "p95 < 500ms".
 *
 * Each metric factory takes exactly one of five named words: below: (<), atMost: (<=),
 * above: (>), atLeast: (>=) or exactly: (==). A value without a word means below:, but atLeast: for
 * checkRate(), requests(), iterations() and rps(). Durations are a Duration or a string such as
 * '500ms' or '1.5s' (us, ms, s or m); rates a percentage string such as '1%'; counts a whole
 * number; rps any number of zero or more. bytesSent() and bytesReceived() always throw for now.
 *
 * Example:
 * $test->thresholds([
 *     Threshold::p95(below: '500ms'),
 *     Threshold::errorRate(below: '1%'),
 *     Threshold::p99(below: '2s')->abortOnFail(delay: '30s'),
 *     'rps >= 50',
 * ]);
 */
final readonly class Threshold
{
    private function __construct(
        private string $expression,
        private bool $abortOnFail = false,
        private ?string $delayAbort = null,
    ) {
    }

    /**
     * A rule from a threshold string such as 'p95 < 500ms', kept exactly as written. A metric name
     * the SDK doesn't know is passed to the engine, which decides on it.
     *
     * Example: Threshold::make('rps >= 50')->abortOnFail()
     *
     * @throws ConfigException when the string is not a valid threshold, or uses bytes_sent or
     *                         bytes_received, which the 2.0 engine doesn't measure yet
     */
    public static function make(string $expression): self
    {
        $problem = ThresholdExpression::problem($expression);
        if ($problem !== null) {
            throw new ConfigException('Threshold::make(): ' . $problem);
        }

        return new self($expression);
    }

    /**
     * The average request duration.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function avg(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'avg', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The shortest request duration.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function min(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'min', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The longest request duration.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function max(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'max', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 50th percentile request duration.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function p50(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'p50', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 75th percentile request duration.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function p75(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'p75', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 90th percentile request duration.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function p90(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'p90', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 95th percentile request duration.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function p95(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'p95', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 99th percentile request duration.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function p99(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'p99', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 99.9th percentile request duration.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function p999(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'p99.9', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The average time to first byte, the same as ttfbAvg().
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfb(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The average time to first byte.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfbAvg(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb_avg', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The shortest time to first byte.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfbMin(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb_min', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The longest time to first byte.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfbMax(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb_max', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 50th percentile time to first byte.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfbP50(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb_p50', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 75th percentile time to first byte.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfbP75(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb_p75', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 90th percentile time to first byte.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfbP90(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb_p90', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 95th percentile time to first byte.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfbP95(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb_p95', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 99th percentile time to first byte.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfbP99(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb_p99', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 99.9th percentile time to first byte.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function ttfbP999(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'ttfb_p99.9', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The average time of one scenario iteration, the same as iterationDurationAvg(). Not on a
     * step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDuration(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The average time of one scenario iteration. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDurationAvg(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration_avg', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The shortest time of one scenario iteration. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDurationMin(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration_min', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The longest time of one scenario iteration. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDurationMax(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration_max', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 50th percentile time of one scenario iteration. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDurationP50(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration_p50', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 75th percentile time of one scenario iteration. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDurationP75(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration_p75', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 90th percentile time of one scenario iteration. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDurationP90(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration_p90', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 95th percentile time of one scenario iteration. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDurationP95(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration_p95', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 99th percentile time of one scenario iteration. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDurationP99(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration_p99', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The 99.9th percentile time of one scenario iteration. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a duration
     *                         such as '500ms' or is below: zero
     */
    public static function iterationDurationP999(
        Duration|string|null $below = null,
        Duration|string|null $atMost = null,
        Duration|string|null $above = null,
        Duration|string|null $atLeast = null,
        Duration|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iteration_duration_p99.9', Comparison::duration('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The share of requests that failed, as a percentage such as '1%'.
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a percentage
     *                         from 0% to 100% with its "%", is below: zero or is above: 100%
     */
    public static function errorRate(
        ?string $below = null,
        ?string $atMost = null,
        ?string $above = null,
        ?string $atLeast = null,
        ?string $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'error_rate', Comparison::rate('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The share of checks that passed, as a percentage such as '99.5%'. A plain value means at
     * least: Threshold::checkRate('99%') is "check_rate >= 99%".
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a percentage
     *                         from 0% to 100% with its "%", is below: zero or is above: 100%
     */
    public static function checkRate(
        ?string $atLeast = null,
        ?string $below = null,
        ?string $atMost = null,
        ?string $above = null,
        ?string $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'check_rate', Comparison::rate('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The number of requests sent. A plain number means at least: Threshold::requests(1000) is
     * "requests >= 1000".
     *
     * @throws ConfigException when not exactly one word is given, or the value is negative or is
     *                         below: 0
     */
    public static function requests(
        ?int $atLeast = null,
        ?int $below = null,
        ?int $atMost = null,
        ?int $above = null,
        ?int $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'requests', Comparison::count('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The number of requests that failed.
     *
     * @throws ConfigException when not exactly one word is given, or the value is negative or is
     *                         below: 0
     */
    public static function failed(
        ?int $below = null,
        ?int $atMost = null,
        ?int $above = null,
        ?int $atLeast = null,
        ?int $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'failed', Comparison::count('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The number of scenario iterations. A plain number means at least: Threshold::iterations(1000)
     * is "iterations >= 1000". Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is negative or is
     *                         below: 0
     */
    public static function iterations(
        ?int $atLeast = null,
        ?int $below = null,
        ?int $atMost = null,
        ?int $above = null,
        ?int $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'iterations', Comparison::count('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The number of iterations that were due but could not start. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is negative or is
     *                         below: 0
     */
    public static function droppedIterations(
        ?int $below = null,
        ?int $atMost = null,
        ?int $above = null,
        ?int $atLeast = null,
        ?int $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'dropped_iterations', Comparison::count('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * The number of iterations cut off when a stop grace ran out. Not on a step.
     *
     * @throws ConfigException when not exactly one word is given, or the value is negative or is
     *                         below: 0
     */
    public static function interruptedIterations(
        ?int $below = null,
        ?int $atMost = null,
        ?int $above = null,
        ?int $atLeast = null,
        ?int $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'interrupted_iterations', Comparison::count('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * Requests per second, a number such as 50 or 0.5: the requests of the load that finish within
     * its duration, divided by that duration. For a load without a duration, the whole time counts.
     * Without a word it means at least: Threshold::rps(50) is "rps >= 50".
     *
     * @throws ConfigException when not exactly one word is given, or the value is negative, not
     *                         finite or below: 0
     */
    public static function rps(
        int|float|null $atLeast = null,
        int|float|null $below = null,
        int|float|null $atMost = null,
        int|float|null $above = null,
        int|float|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'rps', Comparison::throughput('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * Bytes sent.
     *
     * The 2.0 engine does not measure this metric yet, so this always throws.
     *
     * @throws ConfigException always: for a missing or bad value first, else because the metric is
     *                         not measured
     */
    public static function bytesSent(
        int|string|null $below = null,
        int|string|null $atMost = null,
        int|string|null $above = null,
        int|string|null $atLeast = null,
        int|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'bytes_sent', Comparison::size('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * Bytes received.
     *
     * The 2.0 engine does not measure this metric yet, so this always throws.
     *
     * @throws ConfigException always: for a missing or bad value first, else because the metric is
     *                         not measured
     */
    public static function bytesReceived(
        int|string|null $below = null,
        int|string|null $atMost = null,
        int|string|null $above = null,
        int|string|null $atLeast = null,
        int|string|null $exactly = null,
    ): self {
        $words = compact('below', 'atMost', 'above', 'atLeast', 'exactly');

        return self::rule(__FUNCTION__, 'bytes_received', Comparison::size('Threshold::' . __FUNCTION__, $words));
    }

    /**
     * Returns a copy of this limit that stops the test as soon as the limit fails. The result is
     * then Failed.
     *
     * Example: Threshold::p99(below: '2s')->abortOnFail(delay: '30s')
     *
     * The limit is checked on everything since the start, also on what happened during `delay`. So when
     * an app answers many errors while it warms up, a limit on errors can still stop the test at the
     * end of `delay`.
     *
     * Don't use it on a limit that only holds near the end, such as `requests >= 1000`. It stops a
     * healthy test in its first seconds.
     *
     * A later call replaces an earlier one, so `abortOnFail()` clears a delay.
     *
     * @param Duration|string|null $delay How long after the start the limit can first stop the test, zero
     *                                    or more, such as `'30s'`. When left out, it can stop the test in
     *                                    its first seconds.
     *
     * @throws VoltTestException when `delay` is not a time such as `'30s'`
     */
    public function abortOnFail(Duration|string|null $delay = null): self
    {
        $delay = $delay === null ? null : DurationArgument::nonNegative('Threshold::abortOnFail() delay', $delay);

        return new self($this->expression, true, $delay);
    }

    /**
     * The threshold string, such as "p95 < 500ms".
     */
    public function expression(): string
    {
        return $this->expression;
    }

    /**
     * Whether a failure stops the run.
     */
    public function abortsOnFail(): bool
    {
        return $this->abortOnFail;
    }

    /**
     * The abort delay, such as "30s", or null for none.
     */
    public function delayAbort(): ?string
    {
        return $this->delayAbort;
    }

    /**
     * The definition entry: the string alone, or an object when the rule aborts.
     *
     * @internal
     *
     * @return string|array{expr: string, abort_on_fail: true, delay_abort?: string}
     */
    public function toDefinition(): string|array
    {
        if (! $this->abortOnFail) {
            return $this->expression;
        }
        $entry = ['expr' => $this->expression, 'abort_on_fail' => true];
        if ($this->delayAbort !== null) {
            $entry['delay_abort'] = $this->delayAbort;
        }

        return $entry;
    }

    /**
     * @throws ConfigException when the expression has a problem, e.g. a metric the engine
     *                         doesn't measure
     */
    private static function rule(string $method, string $metric, string $comparison): self
    {
        $expression = $metric . ' ' . $comparison;
        $problem = ThresholdExpression::problem($expression);
        if ($problem !== null) {
            throw new ConfigException(sprintf('Threshold::%s(): %s', $method, $problem));
        }

        return new self($expression);
    }
}
