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
     * Example: Threshold::make('error_rate < 1%')->abortOnFail(delay: '30s')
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
     * A limit on the average request time. An average can hide a few very slow requests; `p95()` and
     * `p99()` show them.
     *
     * Example: Threshold::avg('300ms')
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
     * A limit on the shortest request time. With a plain value, it fails when no request was faster.
     *
     * Example: Threshold::min('100ms')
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
     * A limit on the longest request time. One slow request is enough to break it.
     *
     * Example: Threshold::max(atMost: '5s')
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
     * A limit on p50, the request time that 50 of 100 requests don't go over. It is also called the
     * median.
     *
     * Example: Threshold::p50('200ms')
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
     * A limit on p75, the request time that 75 of 100 requests don't go over.
     *
     * Example: Threshold::p75(below: '300ms')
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
     * A limit on p90, the request time that 90 of 100 requests don't go over.
     *
     * Example: Threshold::p90(atMost: '400ms')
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
     * A limit on p95, the request time that 95 of 100 requests don't go over.
     *
     * Example: Threshold::p95('500ms')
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
     * A limit on p99, the request time that 99 of 100 requests don't go over.
     *
     * Example: Threshold::p99(below: '1s')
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
     * A limit on p99.9, the request time that 999 of 1,000 requests don't go over.
     *
     * Example: Threshold::p999(atMost: '2s')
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
     * A limit on the average time to first byte, the same as `ttfbAvg()`: how long a request waits,
     * once it is sent, for the first byte of the answer.
     *
     * Example: Threshold::ttfb('200ms')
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
     * A limit on the average time to first byte, see `ttfb()`.
     *
     * Example: Threshold::ttfbAvg(atMost: '200ms')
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
     * A limit on the shortest time to first byte, see `ttfb()`. With a plain value, it fails when no
     * request was faster.
     *
     * Example: Threshold::ttfbMin('50ms')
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
     * A limit on the longest time to first byte, see `ttfb()`.
     *
     * Example: Threshold::ttfbMax(atMost: '2s')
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
     * A limit on p50 of the time to first byte, see `ttfb()`: 50 of 100 requests don't go over it.
     *
     * Example: Threshold::ttfbP50('100ms')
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
     * A limit on p75 of the time to first byte, see `ttfb()`: 75 of 100 requests don't go over it.
     *
     * Example: Threshold::ttfbP75('150ms')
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
     * A limit on p90 of the time to first byte, see `ttfb()`: 90 of 100 requests don't go over it.
     *
     * Example: Threshold::ttfbP90(below: '250ms')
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
     * A limit on p95 of the time to first byte, see `ttfb()`: 95 of 100 requests don't go over it.
     *
     * Example: Threshold::ttfbP95('300ms')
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
     * A limit on p99 of the time to first byte, see `ttfb()`: 99 of 100 requests don't go over it.
     *
     * Example: Threshold::ttfbP99(below: '600ms')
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
     * A limit on p99.9 of the time to first byte, see `ttfb()`: 999 of 1,000 requests don't go over
     * it.
     *
     * Example: Threshold::ttfbP999(atMost: '1s')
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
     * A limit on the average time of an iteration, the same as `iterationDurationAvg()`. An iteration
     * is one pass of a virtual user through the steps of a scenario, with its pauses (think time).
     *
     * Use it on the test or a scenario. On a step, `thresholds()` throws a `ConfigException`.
     *
     * Example: Threshold::iterationDuration('10s')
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
     * A limit on the average time of an iteration, see `iterationDuration()`. Not on a step.
     *
     * Example: Threshold::iterationDurationAvg(atMost: '10s')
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
     * A limit on the shortest time of an iteration, see `iterationDuration()`. With a plain value, it
     * fails when no iteration was faster. Not on a step.
     *
     * Example: Threshold::iterationDurationMin('5s')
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
     * A limit on the longest time of an iteration, see `iterationDuration()`. Not on a step.
     *
     * Example: Threshold::iterationDurationMax(atMost: '30s')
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
     * A limit on p50 of the time of an iteration, see `iterationDuration()`: 50 of 100 iterations
     * don't go over it. Not on a step.
     *
     * Example: Threshold::iterationDurationP50('8s')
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
     * A limit on p75 of the time of an iteration, see `iterationDuration()`: 75 of 100 iterations
     * don't go over it. Not on a step.
     *
     * Example: Threshold::iterationDurationP75(below: '9s')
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
     * A limit on p90 of the time of an iteration, see `iterationDuration()`: 90 of 100 iterations
     * don't go over it. Not on a step.
     *
     * Example: Threshold::iterationDurationP90(atMost: '12s')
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
     * A limit on p95 of the time of an iteration, see `iterationDuration()`: 95 of 100 iterations
     * don't go over it. Not on a step.
     *
     * Example: Threshold::iterationDurationP95('15s')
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
     * A limit on p99 of the time of an iteration, see `iterationDuration()`: 99 of 100 iterations
     * don't go over it. Not on a step.
     *
     * Example: Threshold::iterationDurationP99(below: '20s')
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
     * A limit on p99.9 of the time of an iteration, see `iterationDuration()`: 999 of 1,000
     * iterations don't go over it. Not on a step.
     *
     * Example: Threshold::iterationDurationP999(atMost: '25s')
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
     * A limit on the share of requests that failed, as a percentage such as '1%'. On the test, it
     * replaces the limit `failed < 1` that the SDK adds, see `VoltTest::thresholds()`.
     *
     * Example: Threshold::errorRate('1%')
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a percentage
     *                         from 0% to 100% with its "%", is below: zero or is `above: 100%`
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
     * A limit on the share of checks that passed, as a percentage such as '99.5%'. A plain value
     * means at least: Threshold::checkRate('99%') is "check_rate >= 99%". It fails when no check ran.
     *
     * Example: Threshold::checkRate(above: '95%')
     *
     * @throws ConfigException when not exactly one word is given, or the value is not a percentage
     *                         from 0% to 100% with its "%", is below: zero or is `above: 100%`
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
     * A limit on the number of requests. A plain number means at least: Threshold::requests(1000) is
     * "requests >= 1000". Use it to catch a test, a scenario or a step that sent far fewer than
     * you expect.
     *
     * Example: Threshold::requests(1000)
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
     * A limit on the number of requests that failed. On the test, it replaces the limit `failed < 1`
     * that the SDK adds, see `VoltTest::thresholds()`.
     *
     * Example: Threshold::failed(atMost: 5)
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
     * A limit on the number of finished iterations. An iteration is one pass of a virtual user
     * through the steps of a scenario. A plain number means at least: Threshold::iterations(1000) is
     * "iterations >= 1000". Not on a step.
     *
     * Example: Threshold::iterations(atLeast: 500)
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
     * A limit on the number of iterations that should have started but were dropped, because no
     * virtual user was free. Only `Load::rate()` and `Load::rampingRate()` drop iterations. Not on a
     * step.
     *
     * Example: Threshold::droppedIterations(below: 1)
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
     * A limit on the number of iterations that were cut off, because the time of `stopGrace` or
     * `rampDownGrace` was over. A request that was still waiting then doesn't count as failed, but
     * this limit finds it. Not on a step.
     *
     * Example: Threshold::interruptedIterations(exactly: 0)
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
     * A limit on the requests per second, a number such as 50 or 0.5: the requests of the load that
     * finish within its duration, divided by that duration. For a load without a duration, the whole
     * time counts. Without a word it means at least: Threshold::rps(50) is "rps >= 50".
     *
     * Example: Threshold::rps(atLeast: 100)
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
     * Always throws: the 2.0 engine does not measure the bytes sent yet, so it can't check a limit on
     * them.
     *
     * Example:
     * try {
     *     Threshold::bytesSent('10mb');
     * } catch (ConfigException $e) {
     *     echo $e->getMessage();
     * }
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
     * Always throws: the 2.0 engine does not measure the bytes received yet, so it can't check a
     * limit on them. To limit the size of one response, use `checkBodySize()` with `onFail:
     * OnFail::Fail` on its step.
     *
     * Example:
     * try {
     *     Threshold::bytesReceived('500mb');
     * } catch (ConfigException $e) {
     *     echo $e->getMessage();
     * }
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
     * Returns the limit as a string, such as "p95 < 500ms".
     *
     * Example: echo Threshold::p95('500ms')->expression();
     */
    public function expression(): string
    {
        return $this->expression;
    }

    /**
     * Whether the test stops as soon as this limit fails: true after `abortOnFail()`, false
     * without it.
     *
     * Example: $limit = Threshold::p99('2s')->abortOnFail(); var_dump($limit->abortsOnFail());
     */
    public function abortsOnFail(): bool
    {
        return $this->abortOnFail;
    }

    /**
     * Returns the `delay` given to `abortOnFail()`, such as "30s", or null when there is none.
     *
     * Example: echo Threshold::p99('2s')->abortOnFail(delay: '30s')->delayAbort();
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
