<?php

namespace VoltTest\Checks;

/**
 * @internal
 */
final class Blank
{
    /**
     * Whether $text is blank as Go's strings.TrimSpace sees it, which is how the definition format
     * decides that a check has no name. Invalid UTF-8 counts as blank, so check UTF-8 first.
     */
    public static function is(string $text): bool
    {
        return preg_match('/[^\s\x{85}\p{Z}]/u', $text) !== 1;
    }
}
