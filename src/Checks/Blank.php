<?php

namespace VoltTest\Checks;

/**
 * @internal
 */
final class Blank
{
    // The code points Go's unicode.IsSpace accepts, listed so they can't drift with PCRE's tables.
    private const SPACE = '\t\n\x{0B}\f\r \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}';

    /**
     * Whether $text is blank as Go's strings.TrimSpace sees it: empty, or only characters that
     * unicode.IsSpace accepts. That is how the definition format decides that a check has no
     * name. Invalid UTF-8 counts as blank, so check UTF-8 first.
     */
    public static function is(string $text): bool
    {
        return preg_match('/[^' . self::SPACE . ']/u', $text) !== 1;
    }

    /**
     * Whether $text has a character that unicode.IsSpace accepts. Invalid UTF-8 counts as having
     * none, so check UTF-8 first.
     */
    public static function has(string $text): bool
    {
        return preg_match('/[' . self::SPACE . ']/u', $text) === 1;
    }

    /**
     * Whether $text starts with $prefix after the leading characters unicode.IsSpace accepts, which
     * strings.TrimSpace removes. Check UTF-8 first.
     */
    public static function startsWith(string $text, string $prefix): bool
    {
        return preg_match('/\A[' . self::SPACE . ']*+' . preg_quote($prefix, '/') . '/u', $text) === 1;
    }
}
