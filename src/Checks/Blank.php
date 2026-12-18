<?php

namespace VoltTest\Checks;

/**
 * @internal
 */
final class Blank
{
    // The code points Go's unicode.IsSpace accepts, listed so they can't drift with PCRE's tables.
    private const NOT_SPACE = '/[^\t\n\x{0B}\f\r \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u';

    /**
     * Whether $text is blank as Go's strings.TrimSpace sees it: empty, or only characters that
     * unicode.IsSpace accepts. That is how the definition format decides that a check has no
     * name. Invalid UTF-8 counts as blank, so check UTF-8 first.
     */
    public static function is(string $text): bool
    {
        return preg_match(self::NOT_SPACE, $text) !== 1;
    }
}
