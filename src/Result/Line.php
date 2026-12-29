<?php

namespace VoltTest\Result;

/**
 * Builds the one-line texts of describe(). Numbers are formatted with number_format() and
 * integer math, so the locale never changes them.
 *
 * @internal
 */
final class Line
{
    // Control characters and Unicode line breaks. A name may contain any of them, and a line
    // break in a CI log can start a command such as GitHub Actions' "::error::".
    private const CONTROL = '/[\x00-\x1F\x7F-\x{9F}\x{2028}\x{2029}]/u';

    /**
     * $text with every control character and line break replaced by a space.
     */
    public static function clean(string $text): string
    {
        $clean = preg_replace(self::CONTROL, ' ', $text);
        if ($clean === null) {
            // Invalid UTF-8, which json_decode() never gives: substitute U+FFFD, then clean.
            $valid = json_decode((string) json_encode($text, JSON_INVALID_UTF8_SUBSTITUTE));
            $clean = is_string($valid) ? preg_replace(self::CONTROL, ' ', $valid) : null;
        }

        return $clean ?? '';
    }

    /**
     * "Scenario/Step: " from the names that are set, or "" when none is.
     *
     * @param list<string|null> $names
     */
    public static function prefix(array $names): string
    {
        $names = array_filter($names, static fn (?string $name): bool => $name !== null && $name !== '');

        return $names === [] ? '' : implode('/', $names) . ': ';
    }

    /**
     * The comparison operator of a threshold expression: the first of <=, >=, <, >, == and !=
     * with a space on each side, or null when there is none.
     */
    public static function operator(string $expr): ?string
    {
        $found = null;
        $at = PHP_INT_MAX;
        foreach (['<=', '>=', '<', '>', '==', '!='] as $operator) {
            $position = strpos($expr, ' ' . $operator . ' ');
            if ($position !== false && $position < $at) {
                $found = $operator;
                $at = $position;
            }
        }

        return $found;
    }

    /**
     * $value with at most $decimals decimals, trailing zeros trimmed, rounded up when $up is
     * true and down when it is false. A value that already has at most $decimals decimals
     * prints as it is. Null prints exact().
     */
    public static function rounded(float $value, int $decimals, ?bool $up): string
    {
        if ($up === null) {
            return self::exact($value);
        }
        $text = number_format($value, $decimals, '.', '');
        $printed = (float) $text;
        if ($printed === $value || ($up ? $printed > $value : $printed < $value)) {
            return self::trim($text);
        }

        // One unit in the last decimal toward $up, in integer math. Callers pass finite values,
        // and a finite float from 2^53 up is whole and returned above, so the units fit an int.
        $scale = 10 ** $decimals;
        $units = (int) str_replace('.', '', $text) + ($up ? 1 : -1);
        $magnitude = abs($units);
        $whole = (string) intdiv($magnitude, $scale);
        if ($decimals > 0) {
            $whole .= '.' . str_pad((string) ($magnitude % $scale), $decimals, '0', STR_PAD_LEFT);
        }

        return self::trim(($units < 0 ? '-' : '') . $whole);
    }

    /**
     * The fewest decimals, from 2 to 17, that read back as exactly $value, trailing zeros
     * trimmed. A value under 1e-17 prints as 0.
     */
    public static function exact(float $value): string
    {
        for ($decimals = 2; $decimals < 17; $decimals++) {
            $text = number_format($value, $decimals, '.', '');
            if ((float) $text === $value) {
                return self::trim($text);
            }
        }

        return self::trim(number_format($value, 17, '.', ''));
    }

    private static function trim(string $number): string
    {
        return str_contains($number, '.') ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}
