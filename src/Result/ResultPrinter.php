<?php

namespace VoltTest\Result;

/**
 * Prints the short text of a result to stdout, in a command line script only.
 *
 * @internal
 */
final class ResultPrinter
{
    /** For the SDK's own test suite, which starts hundreds of runs. */
    public static bool $muted = false;

    /**
     * Prints nothing when it can't, and never throws or warns: the test has run, and the script must
     * get its result.
     *
     * @param string|null $link the page of a cloud run; null for a local run
     */
    public static function print(string $name, Result $result, ?string $link = null): void
    {
        // A script can close STDOUT, and a file it opens then gets the same descriptor.
        if (self::$muted || PHP_SAPI !== 'cli' || ! defined('STDOUT') || ! is_resource(STDOUT)) {
            return;
        }

        // A closed pipe gives a warning, and the app's own error handler can throw on one, also with "@".
        set_error_handler(static fn (): bool => true);

        try {
            $colors = self::hasColors(stream_isatty(STDOUT), (string) getenv('NO_COLOR'), (string) getenv('TERM'), PHP_OS_FAMILY);
            // Not echo: PHPUnit calls a test that echoes risky, and an echo into a closed pipe, as in
            // "php test.php | head -1", ends the script.
            fwrite(STDOUT, "\n" . ResultText::of($name, $result, $colors, $link) . "\n");
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Whether the word Passed or Failed gets a color.
     */
    public static function hasColors(bool $terminal, string $noColor, string $term, string $os): bool
    {
        // https://no-color.org: any value that isn't empty turns colors off.
        return $terminal && $noColor === '' && $term !== 'dumb' && $os !== 'Windows';
    }
}
