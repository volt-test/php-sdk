<?php

namespace VoltTest\Checks;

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
