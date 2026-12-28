<?php

namespace VoltTest;

use VoltTest\Checks\Check;

/**
 * Checks a threshold expression such as "p95 < 500ms" the way the contract's thresholds.Parse
 * (v0.10.0) reads it, with the same messages. It never refuses what Parse accepts. Some checks
 * are left to the engine: unknown metric names, values too large or too small for a float, and
 * the whole-byte check of kib, mib and gib.
 *
 * @internal
 */
final class ThresholdExpression
{
    /** Every metric in the contract, with its kind. */
    public const METRICS = [
        'avg' => 'duration',
        'min' => 'duration',
        'max' => 'duration',
        'p50' => 'duration',
        'p75' => 'duration',
        'p90' => 'duration',
        'p95' => 'duration',
        'p99' => 'duration',
        'p99.9' => 'duration',
        'ttfb' => 'duration',
        'ttfb_avg' => 'duration',
        'ttfb_min' => 'duration',
        'ttfb_max' => 'duration',
        'ttfb_p50' => 'duration',
        'ttfb_p75' => 'duration',
        'ttfb_p90' => 'duration',
        'ttfb_p95' => 'duration',
        'ttfb_p99' => 'duration',
        'ttfb_p99.9' => 'duration',
        'iteration_duration' => 'duration',
        'iteration_duration_avg' => 'duration',
        'iteration_duration_min' => 'duration',
        'iteration_duration_max' => 'duration',
        'iteration_duration_p50' => 'duration',
        'iteration_duration_p75' => 'duration',
        'iteration_duration_p90' => 'duration',
        'iteration_duration_p95' => 'duration',
        'iteration_duration_p99' => 'duration',
        'iteration_duration_p99.9' => 'duration',
        'error_rate' => 'rate',
        'check_rate' => 'rate',
        'requests' => 'count',
        'failed' => 'count',
        'iterations' => 'count',
        'dropped_iterations' => 'count',
        'interrupted_iterations' => 'count',
        'rps' => 'throughput',
        'bytes_sent' => 'size',
        'bytes_received' => 'size',
    ];

    /** Iteration metrics describe whole scenario runs, so a step can't use them. */
    public const NOT_ON_A_STEP = [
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

    /** Metrics the 2.0 engine refuses before a run because it doesn't measure them yet. */
    public const NOT_MEASURED = ['bytes_sent', 'bytes_received'];

    // Longest first, the order Parse tries them in.
    private const OPERATORS = ['<=', '>=', '==', '<', '>'];

    private const OP_LIST = '<, <=, >, >= or ==';

    // The only white space Parse skips.
    private const SPACE = " \t\n\r";

    private const DIGITS = '0123456789';

    // Size units by power of ten; null for the x1024 units.
    private const SIZE_UNITS = ['' => 0, 'b' => 0, 'kb' => 3, 'mb' => 6, 'gb' => 9, 'kib' => null, 'mib' => null, 'gib' => null];

    /**
     * The problem with $expression, or null. Syntax comes first, then the step scope, then the
     * metrics the engine doesn't measure. The text has no caller prefix.
     *
     * @param bool $step true for a step's threshold, which can't use the iteration metrics
     */
    public static function problem(string $expression, bool $step = false): ?string
    {
        $syntax = self::syntaxProblem($expression);
        if ($syntax !== null) {
            return $syntax;
        }
        $metric = self::metric($expression);
        if ($step && in_array($metric, self::NOT_ON_A_STEP, true)) {
            return sprintf('%s is not available on a step; use it on the test or a scenario', $metric);
        }
        if (in_array($metric, self::NOT_MEASURED, true)) {
            return sprintf("%s is not measured by the 2.0 engine yet, so a threshold on it can't pass; remove it", $metric);
        }

        return null;
    }

    /**
     * The syntax problem with $expression as Parse reports it, or null: Parse's message without
     * its "thresholds: " prefix and " (at offset N)" suffix.
     */
    public static function syntaxProblem(string $expression): ?string
    {
        $problem = self::parse($expression);

        return $problem === null ? null : sprintf('invalid threshold %s: %s', Check::quoteShort($expression), $problem);
    }

    /**
     * Moves the decimal point of a plain non-negative decimal $n places right (left when $n is
     * negative) and trims redundant zeros: shiftDecimal('1.5', 2) is '150'.
     */
    public static function shiftDecimal(string $number, int $n): string
    {
        [$int, $frac] = array_pad(explode('.', $number, 2), 2, '');
        $digits = $int . $frac;
        $point = strlen($int) + $n;
        if ($point <= 0) {
            $out = '0.' . str_repeat('0', -$point) . $digits;
        } elseif ($point >= strlen($digits)) {
            $out = $digits . str_repeat('0', $point - strlen($digits));
        } else {
            $out = substr($digits, 0, $point) . '.' . substr($digits, $point);
        }
        [$int, $frac] = array_pad(explode('.', $out, 2), 2, '');
        $int = ltrim($int, '0');
        $frac = rtrim($frac, '0');

        return ($int === '' ? '0' : $int) . ($frac === '' ? '' : '.' . $frac);
    }

    /**
     * The metric name: after leading white space, up to white space or an operator character.
     */
    public static function metric(string $expression): string
    {
        $start = strspn($expression, self::SPACE);

        return substr($expression, $start, strcspn($expression, self::SPACE . '<>=!', $start));
    }

    private static function parse(string $s): ?string
    {
        if (preg_match('//u', $s) !== 1) {
            return 'the expression is not valid UTF-8';
        }
        $len = strlen($s);
        $i = strspn($s, self::SPACE);
        if ($i === $len) {
            return 'the expression is empty; write <metric> <operator> <value>, e.g. "p95 < 500ms"';
        }
        $metric = self::metric($s);
        if ($metric === '') {
            return 'missing metric before the operator';
        }
        // The engine decides on names it doesn't know.
        if (! isset(self::METRICS[$metric])) {
            return null;
        }
        $i += strlen($metric);

        $i += strspn($s, self::SPACE, $i);
        $rest = substr($s, $i);
        $op = null;
        foreach (self::OPERATORS as $candidate) {
            if (str_starts_with($rest, $candidate)) {
                $op = $candidate;

                break;
            }
        }
        if ($op === null) {
            return match (true) {
                $rest === '' => sprintf('missing operator after %s; use %s', $metric, self::OP_LIST),
                str_starts_with($rest, '!=') => sprintf('"!=" is not supported; use %s', self::OP_LIST),
                str_starts_with($rest, '=<') => 'unknown operator "=<"; did you mean "<="?',
                str_starts_with($rest, '=>') => 'unknown operator "=>"; did you mean ">="?',
                str_starts_with($rest, '=') => 'use "==" to compare for equality, not "="',
                default => sprintf('expected an operator (%s) after %s, got %s', self::OP_LIST, $metric, Check::quoteShort(self::char($s, $i))),
            };
        }
        $i += strlen($op);

        // The value: digits, an optional fraction, then a unit, to the end.
        $i += strspn($s, self::SPACE, $i);
        $start = $i;
        if ($i === $len) {
            return sprintf('missing value after %s', Check::quoteShort($op));
        }
        $c = $s[$i];
        if ($c === '-') {
            return 'the value must not be negative';
        }
        if ($c === '+') {
            return 'remove the "+" sign; values are never negative';
        }
        if ($c === '.') {
            return 'write a digit before the decimal point, e.g. "0.5"';
        }
        if (! self::isDigit($c)) {
            return sprintf('expected a number after %s, got %s', Check::quoteShort($op), Check::quoteShort(self::char($s, $i)));
        }
        $i += strspn($s, self::DIGITS, $i);
        $whole = true;
        if ($i < $len && $s[$i] === '.') {
            $i++;
            if ($i === $len || ! self::isDigit($s[$i])) {
                return 'a decimal point must be followed by digits';
            }
            $fraction = substr($s, $i, strspn($s, self::DIGITS, $i));
            $whole = trim($fraction, '0') === '';
            $i += strlen($fraction);
        }
        $number = substr($s, $start, $i - $start);
        if ($i < $len) {
            $c = $s[$i];
            if ($c === '.') {
                return 'a number has at most one decimal point';
            }
            if (($c === 'e' || $c === 'E') && $i + 1 < $len && (self::isDigit($s[$i + 1]) || $s[$i + 1] === '+' || $s[$i + 1] === '-')) {
                return 'exponents are not supported; write the number out in full';
            }
        }
        $unitStart = $i;
        $unit = preg_match('/[%\p{L}]+/Au', $s, $m, 0, $i) === 1 ? $m[0] : '';
        $i += strlen($unit);
        $i += strspn($s, self::SPACE, $i);
        if ($i < $len) {
            $next = self::char($s, $i);
            if ($unit === '' && $unitStart < $i && preg_match('/^[%\p{L}]/u', $next) === 1) {
                return 'remove the space between the number and its unit';
            }

            return sprintf('unexpected %s after the value', Check::quoteShort($next));
        }

        return self::value(self::METRICS[$metric], $metric, $number, $unit, $whole);
    }

    // Whether the number and unit fit the metric's kind; Parse's value().
    private static function value(string $kind, string $metric, string $number, string $unit, bool $whole): ?string
    {
        if (str_starts_with($unit, "\u{039c}")) {
            $mu = Check::quoteShort($unit) . ' starts with the Greek capital letter Mu, not an ASCII M; ';
            if ($kind === 'duration') {
                return $mu . "write \"us\" (or \"\u{00b5}s\") for microseconds, or \"ms\" for milliseconds";
            }
            if ($kind === 'size') {
                return $mu . 'write "mb" for megabytes (or "mib" for mebibytes)';
            }
        }
        $u = self::normalizeUnit($unit);
        $quotedUnit = Check::quoteShort($unit);

        switch ($kind) {
            case 'duration':
                if (in_array($u, ['us', 'ms', 's', 'm'], true)) {
                    return null;
                }
                if ($u === '') {
                    return sprintf(
                        '%s is a duration and needs a unit (us, ms, s or m); did you mean %s?',
                        $metric,
                        Check::quoteShort($number . 'ms')
                    );
                }
                if ($u === 'ns') {
                    return '"ns" is not supported; the smallest unit is us (microseconds)';
                }

                return sprintf('%s is a duration; use us, ms, s or m, not %s', $metric, $quotedUnit);
            case 'rate':
                if ($u === '%') {
                    // An overflow is left to the engine.
                    $fraction = (float) ($number . 'e-2');

                    return is_finite($fraction) && $fraction > 1.0 ? 'a rate cannot exceed 100%' : null;
                }
                if ($u === '') {
                    $hint = Check::quoteShort($number . '%');
                    if ((float) $number <= 1.0) {
                        $hint = sprintf(
                            '%s (or %s if %s is a fraction)',
                            $hint,
                            Check::quoteShort(self::shiftDecimal($number, 2) . '%'),
                            self::cut($number)
                        );
                    }

                    return sprintf('%s is a rate and needs "%%"; did you mean %s?', $metric, $hint);
                }

                return sprintf('%s is a rate; write a percentage such as 5%%, not %s', $metric, $quotedUnit);
            case 'count':
                if ($unit !== '') {
                    return sprintf('%s is a count; write a plain number such as 100, without %s', $metric, $quotedUnit);
                }

                return $whole ? null : sprintf('%s is a count; use a whole number', $metric);
            case 'throughput':
                return $unit === '' ? null : sprintf('%s is requests per second; write a plain number such as 100, without %s', $metric, $quotedUnit);
        }

        // A size.
        if (! array_key_exists($u, self::SIZE_UNITS)) {
            return sprintf('%s is a size; use b, kb, mb, gb, kib, mib or gib (or a plain number of bytes), not %s', $metric, $quotedUnit);
        }
        $exp = self::SIZE_UNITS[$u];
        if ($exp === null) {
            return null;
        }
        if ($exp === 0) {
            return $whole ? null : sprintf('%s is a size; use a whole number of bytes', $metric);
        }
        $bytes = self::shiftDecimal($number, $exp);
        if (str_contains($bytes, '.')) {
            return sprintf(
                '%s is a size; use a whole number of bytes (%s is %s bytes)',
                $metric,
                Check::quoteShort($number . $unit),
                Check::quoteShort($bytes)
            );
        }

        return null;
    }

    // Lowercase ASCII, with a leading micro sign or Greek small mu read as "u". Any other
    // non-ASCII character matches no unit, so look-alikes such as the Kelvin sign don't fold.
    private static function normalizeUnit(string $unit): string
    {
        foreach (["\u{00b5}", "\u{03bc}"] as $micro) {
            if (str_starts_with($unit, $micro)) {
                $unit = 'u' . substr($unit, strlen($micro));

                break;
            }
        }
        if (preg_match('/[\x80-\xff]/', $unit) === 1) {
            return "\0";
        }

        return strtolower($unit);
    }

    // The UTF-8 character at byte $i of a valid UTF-8 string.
    private static function char(string $s, int $i): string
    {
        return preg_match('/./Asu', $s, $m, 0, $i) === 1 ? $m[0] : '';
    }

    // A number cut for a message like quoteShort, without the quotes. Digits need no escaping.
    private static function cut(string $number): string
    {
        return substr(Check::quoteShort($number), 1, -1);
    }

    private static function isDigit(string $c): bool
    {
        return strspn($c, self::DIGITS) === 1;
    }
}
