<?php

namespace Tests\Support;

/**
 * The base URL of the VoltTest API the cloud-e2e group starts real runs on. Only an API on this
 * machine is accepted, so no test can reach a hosted one.
 */
final class LocalApiUrl
{
    /** Hosted VoltTest domains, refused by name before any other check. */
    private const REFUSED = ['fly.dev', 'volt-test.com'];

    private const HOSTS = ['localhost', '127.0.0.1'];

    /**
     * The URL without a trailing slash.
     *
     * @throws \InvalidArgumentException saying what is wrong with the URL
     */
    public static function check(string|false|null $url): string
    {
        if (! is_string($url) || $url === '') {
            throw new \InvalidArgumentException('The base URL is not set');
        }
        foreach (self::REFUSED as $domain) {
            if (str_contains(strtolower($url), $domain)) {
                throw new \InvalidArgumentException(sprintf('The base URL names a hosted VoltTest domain (%s)', $domain));
            }
        }

        $parts = parse_url($url);
        if ($parts === false) {
            throw new \InvalidArgumentException('The base URL is not a URL');
        }
        if (($parts['scheme'] ?? null) !== 'http') {
            throw new \InvalidArgumentException('The base URL\'s scheme must be http');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new \InvalidArgumentException('The base URL must hold no user name or password');
        }
        if (! in_array($parts['host'] ?? null, self::HOSTS, true)) {
            throw new \InvalidArgumentException('The base URL\'s host must be localhost or 127.0.0.1');
        }
        if (! in_array($parts['path'] ?? '', ['', '/'], true) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('The base URL must have no path, query or fragment');
        }
        // parse_url() takes some malformed URLs apart without complaint, so the whole text must
        // match too: nothing may hide before the host or after the port.
        if (preg_match('~\Ahttp://(localhost|127\.0\.0\.1)(:[0-9]{1,5})?/?\z~', $url) !== 1
            || (isset($parts['port']) && $parts['port'] < 1)) {
            throw new \InvalidArgumentException('The base URL must be http://localhost or http://127.0.0.1 with an optional port');
        }

        return rtrim($url, '/');
    }
}
