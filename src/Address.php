<?php

namespace VoltTest;

/**
 * Takes the secrets out of an address before a message shows it: exceptions and printed results end
 * up in CI logs. When it isn't clear where a password ends, more is hidden, never less.
 *
 * @internal
 */
final class Address
{
    // How the reason in an error text starts. The last one is any reason without ": " in it.
    private const REASONS = [
        'http_\d+: check failed: ',
        '(?:net/http: |dial tcp |expression_error |TLS certificate )',
        '',
    ];

    // What stands before the address in an error text, such as "[Pay] GET ".
    private const REQUEST = '(?:\[.*?\] )?(?:[a-z ]+: )*[A-Z]+ ';

    private const QUOTED = '"(?:[^"\\\\]++|\\\\.)*+"';

    // The same in the engine's own log, which can name the scenario and the step first. A line of
    // other text can look like this too, so there has to be an address behind it.
    private const ENGINE_REQUEST = '(?:(?:run_once|teardown) scenario ' . self::QUOTED . ' failed: step ' . self::QUOTED . ': (?:[a-z ]+: )*[^\s:]+ |'
        . self::REQUEST . ')(?=(?i:https?:)|/|\$\{)';

    /**
     * An error text in three parts: what is before the address, the address, and the reason behind it.
     * Null when it names no request.
     *
     * @param bool $engineLog Whether $text is a line of the engine's log, not an error of the result.
     *
     * @return array{string, string, string}|null
     */
    public static function split(string $text, bool $engineLog = false): ?array
    {
        $request = $engineLog ? self::ENGINE_REQUEST : self::REQUEST;
        // Nothing marks the end of the address, and it can have ": " in it too. So each pattern takes
        // the last place that fits: it is better to lose a part of the reason than to print a secret.
        foreach (self::REASONS as $start) {
            if (preg_match('~^(' . $request . ')(.*)(: ' . $start . '.*)$~s', $text, $parts) === 1) {
                return [$parts[1], $parts[2], $parts[3]];
            }
        }

        return null;
    }

    /**
     * $address without its user name, password, query and fragment, such as "https://shop.test/pay?...",
     * or only "https://..." when a password may hold "/", "?" or "#": nobody can tell where it ends.
     */
    public static function withoutSecrets(string $address): string
    {
        // Behind the first "://"; the rest of the address covers any later one. No part of a pattern
        // goes back over what it has read, so a long address stays fast.
        $start = '~^(?>.*?://)\K';

        return (string) preg_replace([
            // An "@" before the first "/", "?" or "#", and one more behind it.
            $start . '[^/?#@]*@[^/?#]*[/?#][^@]*@.*~s',
            $start . '(?:[^/?#@]*+@)++~s',
            // An "@" behind a ":", with a "?" or "#" between them only when no port follows the ":".
            // The port can be ${env.PORT}. Without an "@" there is no password.
            $start . '(?:[^?#:]*:[^?#@]*@|[^/?#:\[]*:(?!(?:\d++|\$\{[^}]*+})*+(?:/|$))[^@]*+@).*~s',
            '~([?#]).*~s',
        ], ['...', '', '...', '$1...'], $address);
    }

    /**
     * withoutSecrets() for an address the caller gave, where the "://" can be missing or written wrong,
     * as in "user:password@host". A path, also behind ${env.BASE}, only loses its query and fragment.
     * In "-u user:password http://host" only "...://host" is left.
     */
    public static function shown(string $address): string
    {
        if (preg_match('~^(?:\$\{[^}]*+})*+/(?!/)~', $address) === 1) {
            return self::withoutSecrets($address);
        }
        $front = self::front($address);
        $start = $front === null ? self::start($address) : $front . '://';
        $rest = substr($address, strlen($start));
        $beforeAt = substr($rest, 0, (int) strrpos($rest, '@'));
        $isUnclear = match (true) {
            // "https.//user:password@host" has a start nobody knows.
            $start === '' => str_contains($beforeAt, '//'),
            preg_match('~^(?:https?[:;]?)?//+$~i', $start) === 1 => false,
            // "https:x/y@host" can be the user "https" with the password "x/y".
            default => strpbrk($beforeAt, '/?#') !== false,
        };

        return ($front === null ? $start : '...://') . ($isUnclear ? '...' : self::behindStart($rest));
    }

    /**
     * What to do when shown() hides the whole address, to put behind it in the message, or ''.
     */
    public static function advice(string $address): string
    {
        $shown = self::shown($address);

        return $shown !== $address && $shown === self::start($address) . '...'
            ? '; in a password, write "/", "?" and "#" as %2F, %3F and %23'
            : '';
    }

    /**
     * Whether $value, given where an address is wrong, holds one anyway: a "://", or a "//" or a
     * password in front of an "@", as in "user:password@host".
     */
    public static function isIn(string $value): bool
    {
        return preg_match('~://|^\s*(?:https?(?:[:;]/*|/+)|[^\s:/?#@]*(?://|:(?=\S))).*@\S~is', $value) === 1;
    }

    /**
     * A line of the engine's log without the secrets of its addresses.
     */
    public static function inEngineLine(string $line): string
    {
        $parts = self::split($line, engineLog: true);
        if ($parts !== null) {
            return self::inText($parts[0]) . self::shown($parts[1]) . self::inText($parts[2]);
        }
        $request = self::engineRequest($line);
        if ($request === null) {
            return self::inText($line);
        }
        // Every request has a reason behind it. Without one the line was cut, and so may the password be.
        $address = substr($line, strlen($request));

        return self::inText($request) . (str_starts_with($address, '/') ? self::shown($address) : self::start($address) . '...');
    }

    /**
     * What stands before the address when a line of the engine's log starts with a request, else null.
     */
    public static function engineRequest(string $line): ?string
    {
        return preg_match('~^' . self::ENGINE_REQUEST . '~s', $line, $request) === 1 ? $request[0] : null;
    }

    /**
     * $text without the secrets of the addresses in it. One in double quotes is cleaned up to its end
     * quote. Behind any other the rest of $text counts as the address. One in the query of another
     * address is hidden with it: "/login?token=x&next=http://host" gives "/login?...".
     */
    public static function inText(string $text): string
    {
        if (! str_contains($text, '://')) {
            return $text;
        }
        // The quoted parts have odd keys. Behind a quote without an end there is none: a long text stays fast.
        $parts = preg_split('~(' . self::QUOTED . '|"(*COMMIT)(*FAIL))~s', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: ['...'];
        $clean = '';
        foreach ($parts as $i => $part) {
            $quoted = $i % 2 === 1;
            if (! str_contains($part, '://')) {
                $clean .= $part;

                continue;
            }
            $rest = $quoted ? substr($part, 0, -1) : implode('', array_slice($parts, $i));
            $start = preg_match('~^.*?://+~s', $rest, $match) === 1 ? $match[0] : '';
            $address = substr($rest, strlen($start));
            // A quote without an end is the label of a check, cut at 128 bytes: maybe inside a password.
            $isCut = $quoted ? str_contains($start, '\\"') && ! str_contains($address, '\\"') : str_contains($start, '"');
            $word = preg_match('~^(?:.*[\s"])?\K.*$~s', $start, $match) === 1 ? $match[0] : $start;
            $clean .= match (true) {
                self::front($word) !== null => substr($start, 0, -strlen($word)) . self::shown($word . '...'),
                $isCut => $start . '...',
                default => $start . self::behindStart($address),
            };
            if (! $quoted) {
                return $clean;
            }
            $clean .= '"';
        }

        return $clean;
    }

    /**
     * withoutSecrets() for the part of an address behind its "://".
     */
    private static function behindStart(string $rest): string
    {
        return substr(self::withoutSecrets('://' . $rest), 3);
    }

    /**
     * What stands in front of the first "://" when it is more than a scheme and can hold a secret, else null.
     */
    private static function front(string $address): ?string
    {
        $front = (string) strstr($address, '://', before_needle: true);

        // "https:/" is only a scheme with a mistake in it.
        return strpbrk($front, ':?#@') === false || preg_match('~^https?:/*$~i', $front) === 1 ? null : $front;
    }

    /**
     * The part of $address in front of the user name: the scheme with its "://", or what somebody
     * wrote instead of it, or ''.
     */
    private static function start(string $address): string
    {
        preg_match('~^(?:\s*https?(?:[:;]/*|/+)|[^:/?#@]*+:/+|//+)?~i', $address, $start);

        return $start[0] ?? '';
    }
}
