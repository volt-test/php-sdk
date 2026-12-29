<?php

namespace VoltTest\Checks;

use VoltTest\Address;

/**
 * Mirrors the parts of Go's url.Parse that decide whether a URL can be a final URL.
 *
 * @internal
 */
final class FinalUrl
{
    // ASCII bytes Go takes as written in a host. A '[' is only valid as the first byte.
    private const HOST_BYTES = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789!"$&\'()*+,-.:;<=>[]_~';

    // Host bytes, bytes from 0x80 up, and %XX escapes of a byte from 0x80 up or of '%'.
    private const REG_NAME = '/\A(?:[A-Za-z0-9!"$&\'()*+,\-.:;<=>\]_~\x80-\xff]|%[89A-Fa-f][0-9A-Fa-f]|%25)*\z/';

    // A host and optional port Go writes as is.
    private const PLAIN_HOST = '/\A[A-Za-z0-9.\-]*(?::[0-9]*)?\z/';

    // An authority Go writes as is: plain user info, then a plain host or an IPv6 address without a zone.
    private const PLAIN_AUTHORITY = '/\A(?:[A-Za-z0-9\-._~]+(?::[A-Za-z0-9\-._~]*)?@)?(?:[A-Za-z0-9.\-]*|\[[0-9A-Fa-f:.]+\])(?::[0-9]*)?\z/';

    private const USERINFO = '/\A(?:[A-Za-z0-9\-._:~!$&\'()*+,;=@]|%[0-9A-Fa-f]{2})*\z/';

    /**
     * Whether $url can equal the final URL the engine compares: Go's url.Parse accepts it, the
     * scheme is a lower-case http or https, and there is a host. A port-only host such as
     * "http://:8000" counts, because Go dials localhost.
     */
    public static function isValid(string $url): bool
    {
        // Go refuses control bytes before the fragment and escapes them in it, so refuse them anywhere.
        if (preg_match('/[\x00-\x1f\x7f]/', $url) === 1
            || preg_match('/\Ahttps?:\/\/([^\/?#]*)([^?#]*)(?:\?[^#]*)?(?:#(.*))?\z/s', $url, $m) !== 1) {
            return false;
        }
        [$authority, $path, $fragment] = [$m[1], $m[2], $m[3] ?? ''];

        // Go splits the user info off at the last '@'.
        $at = strrpos($authority, '@');
        if ($at !== false && preg_match(self::USERINFO, substr($authority, 0, $at)) !== 1) {
            return false;
        }
        $host = $at === false ? $authority : substr($authority, $at + 1);

        // Go checks %XX escapes in the path and fragment, but not in the query.
        return $host !== ''
            && preg_match('/%(?![0-9A-Fa-f]{2})/', $path) !== 1
            && preg_match('/%(?![0-9A-Fa-f]{2})/', $fragment) !== 1
            && self::isHost($host);
    }

    /**
     * A URL isValid() refused, quoted without its secrets, and what is wrong with it.
     */
    public static function refused(string $url): string
    {
        $shown = Address::shown($url);
        $advice = Address::advice($url);
        if ($advice !== '') {
            return Check::quoteShort($shown) . $advice;
        }
        $hint = self::hint($url, quotes: $shown === $url);
        if (self::isValid($shown)) {
            $hint = 'in the part that is not shown: '
                . ($hint !== '' ? $hint : 'a user name or password needs %XX for a character such as ^ or ü');
        }

        return Check::quoteShort($shown) . ($hint === '' ? '' : '; ' . $hint);
    }

    /**
     * What is wrong with a URL isValid() refused, or '' when no single fact clearly applies. It
     * never writes a fixed URL, and suggests checkFinalUrlContains() only with a text that a
     * final URL can contain.
     *
     * @param bool $quotes Whether it may repeat a part of $url.
     */
    private static function hint(string $url, bool $quotes = true): string
    {
        $lowered = (string) preg_replace_callback('/\Ahttps?(?=:\/\/)/i', static fn (array $m): string => strtolower($m[0]), $url);
        if ($lowered !== $url && self::isValid($lowered)) {
            if (self::isFinalAsIs($lowered)) {
                return 'the scheme must be lower case';
            }

            // Go escapes part of it, so even in lower case it never equals a final URL.
            return str_contains($url, '${') ? 'a ${var} is compared as written, not replaced' : '';
        }
        if (preg_match('/[\x00-\x1f\x7f]/', $url) === 1) {
            return 'it has a control character, such as a newline or tab';
        }
        $path = self::pathPart($url);
        // isValid() accepts a ${var} in the path, query or fragment, so only one before them can be why.
        if (str_contains(self::headPart($url), '${')) {
            $hint = 'a ${var} is compared as written, not replaced, so it can\'t stand for the scheme, host or port';

            if (! self::canBeContained($path)) {
                return $hint;
            }

            return $hint . ($quotes && strlen($path) <= Check::MAX_LABEL_BYTES
                ? '; to check the path, use checkFinalUrlContains(text: ' . Check::quoteShort($path) . ')'
                : '; to check the path, use checkFinalUrlContains() with it');
        }
        if (preg_match('/\A([A-Za-z][A-Za-z0-9+.\-]*):\/\/([^\/?#]*)/', $url, $m) !== 1) {
            if (self::canBeContained($url)) {
                return $quotes && strlen($url) <= Check::MAX_LABEL_BYTES
                    ? 'to check part of the URL, use checkFinalUrlContains(text: ' . Check::quoteShort($url) . ')'
                    : 'to check part of the URL, use checkFinalUrlContains()';
            }
            if (str_contains($url, '${')) {
                return 'a ${var} is compared as written, not replaced';
            }
            // "https:/x" is a scheme with one slash, not a host "https" with an empty port.
            if (preg_match('/\A(https?):\//', $url, $scheme) === 1) {
                $fixed = $scheme[1] . '://' . substr($url, strlen($scheme[0]));

                // Name the slash only when it is the whole problem. A host that is only a port is
                // more likely a typo.
                return self::isFinalAsIs($fixed) && preg_match('/\Ahttps?:\/\/(?:[^\/?#@]*@)?+[^:\/?#]/', $fixed) === 1
                    ? 'it has only one slash after the scheme'
                    : '';
            }

            // Name the missing scheme only when the rest is a plain host and port, then a path and
            // query Go doesn't escape. Go reads "localhost:8000/x" as the scheme "localhost", so a
            // value that can start with a scheme may have one. A host that is http or https, that
            // ends in ':', or that has // after it is more likely a scheme written wrong.
            $host = substr($url, 0, strcspn($url, '/?#'));
            if (preg_match(self::PLAIN_HOST, $host) !== 1
                || preg_match('/\A[A-Za-z][A-Za-z0-9+.\-]*:/', $url) === 1
                || preg_match('/\Ahttps?(?::|\z)|:\z/i', $host) === 1
                || str_starts_with(substr($url, strlen($host)), '//')
                || ! self::isWrittenAsIs(substr($url, strlen($host)))) {
                return '';
            }

            return preg_match('/\A(?::[0-9]*)?\z/', $host) === 1 ? 'it has no scheme or host' : 'it has no scheme';
        }
        if (! in_array(strtolower($m[1]), ['http', 'https'], true)) {
            return 'only http and https URLs can be a final URL';
        }

        // Go checks %XX escapes in the user info, path and fragment, not in the query.
        $checked = (string) preg_replace('/\?[^#]*/', '', $url, 1);

        return self::authorityHint($m[2], $quotes)
            ?? (preg_match('/%(?![0-9A-Fa-f]{2})/', $checked) === 1 ? 'a % must start a %XX escape, such as %20' : '');
    }

    /**
     * Whether Go writes $url as is, so a final URL can equal it: isValid() accepts it, the
     * authority is plain ASCII, and Go doesn't escape the rest.
     */
    private static function isFinalAsIs(string $url): bool
    {
        return self::isValid($url)
            && preg_match('/\Ahttps?:\/\/([^\/?#]*)(.*)\z/s', $url, $m) === 1
            && preg_match(self::PLAIN_AUTHORITY, $m[1]) === 1
            && self::isWrittenAsIs($m[2]);
    }

    // The start of $url up to the path, query or fragment.
    private static function headPart(string $url): string
    {
        $rest = (string) preg_replace('/\A[A-Za-z][A-Za-z0-9+.\-]*:\/\/[^\/?#]*/', '', $url);

        return substr($url, 0, strlen($url) - strlen($rest) + strcspn($rest, '/?#'));
    }

    // The end of $url from the start of the path, or '' when there is no path. A '/' in the query
    // or fragment does not start one.
    private static function pathPart(string $url): string
    {
        $rest = substr($url, strlen(self::headPart($url)));

        return str_starts_with($rest, '/') ? $rest : '';
    }

    /**
     * Whether a final URL can contain $path as written: a path Go writes without escaping, more
     * than "/".
     */
    private static function canBeContained(string $path): bool
    {
        return $path !== '/' && str_starts_with($path, '/') && ! str_starts_with($path, '//') && self::isWrittenAsIs($path);
    }

    /**
     * Whether Go writes $text as is: path characters it doesn't escape, then an optional query of
     * printable ASCII without '#' (Go escapes much of a fragment) or braces (so no ${var}).
     */
    private static function isWrittenAsIs(string $text): bool
    {
        return preg_match('/\A(?:[A-Za-z0-9\-._~!$&\'()*+,;=:@\/]|%[0-9A-Fa-f]{2})*(?:\?[!"$-z|~]*)?\z/', $text) === 1;
    }

    private static function authorityHint(string $authority, bool $quotes): ?string
    {
        $at = strrpos($authority, '@');
        $host = $at === false ? $authority : substr($authority, $at + 1);
        if ($host === '') {
            return 'it has no host';
        }
        // Go refuses an ASCII space anywhere here, and any white space in the user info, but
        // accepts non-ASCII white space in the host.
        if (str_contains($authority, ' ') || ($at !== false && Blank::has(substr($authority, 0, $at)))) {
            return 'a URL can\'t have white space before its path';
        }
        $close = strrpos($host, ']');
        $colon = strrpos($host, ':');
        if ($colon !== false && strpbrk($host, '[]') === false) {
            $port = substr($host, $colon + 1);
        } elseif (str_starts_with($host, '[') && $close !== false && ($host[$close + 1] ?? '') === ':') {
            $port = substr($host, $close + 2);
        }
        if (isset($port) && preg_match('/\A[0-9]*\z/', $port) !== 1) {
            return 'the port must be digits' . ($quotes ? ', got ' . Check::quoteShort($port) : '');
        }

        return null;
    }

    private static function isHost(string $host): bool
    {
        $open = strrpos($host, '[');
        if ($open === false) {
            // The port follows the last colon, as in the engine (urlstrictcolons=0).
            $colon = strrpos($host, ':');

            return ($colon === false || preg_match('/\A[0-9]*\z/', substr($host, $colon + 1)) === 1)
                && preg_match(self::REG_NAME, $host) === 1;
        }

        $close = strrpos($host, ']');
        if ($open > 0 || $close === false || preg_match('/\A(?::[0-9]*)?\z/', substr($host, $close + 1)) !== 1) {
            return false;
        }

        // An IPv6 address, then an optional zone after "%25".
        $literal = substr($host, 1, $close - 1);
        $zone = strpos($literal, '%25');
        $address = $zone === false ? $literal : substr($literal, 0, $zone);

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
            && ($zone === false || self::isZone(substr($literal, $zone + 3)));
    }

    // A zone may escape only a space, '%' or a byte it could write as is.
    private static function isZone(string $zone): bool
    {
        if (preg_match('/\A(?:[A-Za-z0-9!"$&\'()*+,\-.:;<=>\]_~\x80-\xff]|%[0-9A-Fa-f]{2})+\z/', $zone) !== 1) {
            return false;
        }
        preg_match_all('/%([0-9A-Fa-f]{2})/', $zone, $escapes);
        foreach ($escapes[1] as $hex) {
            $byte = chr((int) hexdec($hex));
            if ($hex !== '25' && $byte !== ' ' && strpos(self::HOST_BYTES, $byte) === false) {
                return false;
            }
        }

        return true;
    }
}
