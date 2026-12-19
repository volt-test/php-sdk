<?php

namespace VoltTest\Checks;

use VoltTest\Exceptions\ConfigException;

/**
 * The paths json checks and json extractors take: the grammar of contract
 * jsonSelectorOK(selector, extract).
 *
 * @internal
 */
final class JsonPath
{
    // The contract's messages for a path outside the grammar.
    private const GRAMMAR = ' is not a supported JSON path: use $.key, $.key[0] or $.a.b[1].c, where a key before [N] '
        . 'uses only letters, digits, _ and - (no white space, wildcards, filters, bracket keys, negative or chained indexes)';

    private const EXTRACT_GRAMMAR = ' is not a supported JSON path: use $.key, $.key[0], $.a.b[1].c, $.items[*].id, $[0] or $[*], '
        . 'where a key before [N] or [*] uses only letters, digits, _ and - (no white space, filters, bracket keys, negative or chained indexes)';

    // Go's strconv.Atoi limit on a 64-bit engine.
    private const MAX_INDEX = '9223372036854775807';

    /**
     * $path with "$." in front when it has none. With $extract, a path starting with "[" gets
     * "$" instead, so "[0].id" reads the first element of a top-level list.
     *
     * @throws ConfigException without the step name, when $path is not valid UTF-8, is "$" alone
     *                         or is outside the grammar, or in check mode starts with a list index
     */
    public static function normalize(string $method, string $path, bool $extract = false): string
    {
        if (preg_match('//u', $path) !== 1) {
            throw new ConfigException(sprintf('%s() path must be valid UTF-8', $method));
        }
        if ($extract) {
            return self::normalizeExtract($method, $path);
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
     * Whether $selector is in the check grammar, or with $extract the extractor grammar, as
     * contract jsonSelectorOK(selector, extract) decides: an optional "$." and dot-separated
     * keys, each any text without '.', '[', ']' or white space other than "*", or key[N] with a
     * key of letters, digits, _ and -. Extractors also take key[*], and $[N] or $[*] as the
     * first part. Invalid UTF-8 is refused here, where the contract would accept it.
     */
    public static function isValid(string $selector, bool $extract = false): bool
    {
        if (preg_match('//u', $selector) !== 1 || $selector === '$' || Blank::has($selector)) {
            return false;
        }
        // $[N] and $[*] index the document: the first part has no key.
        $root = $extract && str_starts_with($selector, '$[');
        if ($root) {
            $rest = substr($selector, 1);
        } else {
            $rest = str_starts_with($selector, '$.') ? substr($selector, 2) : $selector;
        }
        if ($rest === '') {
            return false;
        }
        foreach (explode('.', $rest) as $i => $part) {
            if (! self::partIsValid($part, $extract, $root && $i === 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @throws ConfigException without the step name, when the path is "$" alone or outside the
     *                         extractor grammar
     */
    private static function normalizeExtract(string $method, string $path): string
    {
        if (str_starts_with($path, '$.') || str_starts_with($path, '$[')) {
            $selector = $path;
        } elseif (str_starts_with($path, '[')) {
            $selector = '$' . $path;
        } else {
            $selector = '$.' . $path;
        }
        // "$" would become "$.$", the key "$"; the contract refuses "$" alone.
        if ($path === '$' || ! self::isValid($selector, true)) {
            throw new ConfigException(sprintf('%s() path %s%s', $method, Check::quoteShort($path), self::EXTRACT_GRAMMAR));
        }

        return $selector;
    }

    // One dot-separated part: key or key[N], or with $wild also key[*]. With $rootKey the part is [N] or [*] with no key.
    private static function partIsValid(string $part, bool $wild, bool $rootKey): bool
    {
        if ($part === '' || $part === '*') {
            return false;
        }
        $open = strpos($part, '[');
        if ($open === false && ! str_contains($part, ']')) {
            return ! $rootKey;
        }
        if ($open === false || ($open === 0) !== $rootKey || ! str_ends_with($part, ']')) {
            return false;
        }
        $key = substr($part, 0, $open);
        $num = substr($part, $open + 1, -1);
        if (strspn($key, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_-') !== strlen($key)) {
            return false;
        }
        if ($wild && $num === '*') {
            return true;
        }
        if ($num === '' || strspn($num, '0123456789') !== strlen($num)) {
            return false;
        }
        $digits = ltrim($num, '0');

        return strlen($digits) < strlen(self::MAX_INDEX)
            || (strlen($digits) === strlen(self::MAX_INDEX) && strcmp($digits, self::MAX_INDEX) <= 0);
    }
}
