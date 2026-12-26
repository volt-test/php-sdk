<?php

namespace VoltTest;

use VoltTest\Checks\Blank;
use VoltTest\Exceptions\ConfigException;

/**
 * Checks the expressions of skipIf(), onlyIf(), Step::repeat(), Steps::repeat() and assert(). No
 * message repeats an expression.
 *
 * @internal
 */
final class Expression
{
    /**
     * The definition format's rules for an expression. The rest, such as its syntax and that it has
     * no comment, is left to the engine.
     *
     * @param string $what how the message starts, e.g. "repeat() until"
     *
     * @throws ConfigException naming $what when $expr is blank, not valid UTF-8, has a NUL or starts
     *                         with ${
     */
    public static function check(string $what, string $expr): void
    {
        $problem = match (true) {
            preg_match('//u', $expr) !== 1 => 'must be valid UTF-8',
            Blank::is($expr) => 'must not be blank',
            str_contains($expr, "\0") => 'must not contain NUL',
            Blank::startsWith($expr, '${') => "must not start with '\${'; an expression reads a variable by its name alone, without \${...}",
            default => null,
        };
        if ($problem !== null) {
            throw new ConfigException($what . ' ' . $problem);
        }
    }
}
