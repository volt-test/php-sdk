<?php

namespace VoltTest\Checks;

use VoltTest\Exceptions\ConfigException;

/**
 * The paths a json check takes: the grammar of contract jsonSelectorOK(selector, false).
 *
 * @internal
 */
final class JsonPath
{
    // The contract's message for a path outside the grammar.
    private const GRAMMAR = ' is not a supported JSON path: use $.key, $.key[0] or $.a.b[1].c, where a key before [N] '
        . 'uses only letters, digits, _ and - (no white space, wildcards, filters, bracket keys, negative or chained indexes)';

    // Go's strconv.Atoi limit on a 64-bit engine.
    private const MAX_INDEX = '9223372036854775807';

    /**
     * $path with "$." in front when it has none.
     *
     * @throws ConfigException without the step name, when $path is not valid UTF-8, starts with
     *                         a list index, is "$" alone or is outside the grammar
     */
    public static function normalize(string $method, string $path): string
    {
        if (preg_match('//u', $path) !== 1) {
            throw new ConfigException(sprintf('%s() path must be valid UTF-8', $method));
        }
        if (str_starts_with($path, '[') || str_starts_with($path, '$[')) {
            throw new ConfigException(sprintf(
                '%s() path %s: a check path can\'t start with a list index, like [0].id; start with the key that holds the list, such as "$.items[0].id"',
                $method,
                Check::quoteShort($path)
            ));
        }
        if ($path === '$') {
            throw new ConfigException(sprintf('%s() path "$" is the whole document; a check needs a key, such as "$.data"', $method));
        }
        $selector = str_starts_with($path, '$.') ? $path : '$.' . $path;
        if (! self::isValid($selector)) {
            throw new ConfigException(sprintf('%s() path %s%s', $method, Check::quoteShort($path), self::GRAMMAR));
        }

        return $selector;
    }

    /**
     * Whether $selector is in the check grammar, as contract jsonSelectorOK(selector, false)
     * decides: an optional "$." and dot-separated keys, each any text without '.', '[', ']' or
     * white space other than "*", or key[N] with a key of letters, digits, _ and -. Invalid
     * UTF-8 is refused here, where the contract would accept it.
     */
    public static function isValid(string $selector): bool
    {
        if (preg_match('//u', $selector) !== 1 || $selector === '$' || Blank::has($selector)) {
            return false;
        }
        $rest = str_starts_with($selector, '$.') ? substr($selector, 2) : $selector;
        if ($rest === '') {
            return false;
        }
        foreach (explode('.', $rest) as $part) {
            if (! self::partIsValid($part)) {
                return false;
            }
        }

        return true;
    }

    // One dot-separated part: key or key[N].
    private static function partIsValid(string $part): bool
    {
        if ($part === '' || $part === '*') {
            return false;
        }
        $open = strpos($part, '[');
        if ($open === false && ! str_contains($part, ']')) {
            return true;
        }
        if ($open === false || $open === 0 || ! str_ends_with($part, ']')) {
            return false;
        }
        $key = substr($part, 0, $open);
        $num = substr($part, $open + 1, -1);
        if (strspn($key, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-') !== strlen($key)) {
            return false;
        }
        if ($num === '' || strspn($num, '0123456789') !== strlen($num)) {
            return false;
        }
        $digits = ltrim($num, '0');

        return strlen($digits) < strlen(self::MAX_INDEX)
            || (strlen($digits) === strlen(self::MAX_INDEX) && strcmp($digits, self::MAX_INDEX) <= 0);
    }
}
