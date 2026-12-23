<?php

namespace VoltTest;

/**
 * Encodes a test definition the same way everywhere it is written: toJson(), and the run payload.
 *
 * @internal
 */
final class DefinitionJson
{
    private const FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;

    /** @var list<string>|null The RawJson texts met by the encode() in progress, by placeholder index; null when none is. */
    private static ?array $raw = null;

    private static string $nonce = '';

    /**
     * Floats are written with the shortest text that reads back the same (19.9, not
     * 19.899999999999999), whatever serialize_precision is set to. A RawJson is written as its
     * text.
     *
     * @throws \JsonException when the value can't be encoded, e.g. invalid UTF-8, NAN or INF
     */
    public static function encode(#[\SensitiveParameter] mixed $value, bool $pretty = false): string
    {
        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        [$outerRaw, $outerNonce] = [self::$raw, self::$nonce];
        self::$raw = [];
        self::$nonce = bin2hex(random_bytes(16));

        try {
            try {
                $json = json_encode($value, self::FLAGS | ($pretty ? JSON_PRETTY_PRINT : 0));
            } catch (\JsonException $e) {
                // Not passed on: json_encode()'s exception has the value, which may hold a tls key, in its trace.
                throw new \JsonException($e->getMessage(), $e->getCode());
            }
            $raw = self::collected();

            return $raw === [] ? $json : self::putBack($json, $raw, self::$nonce);
        } finally {
            [self::$raw, self::$nonce] = [$outerRaw, $outerNonce];
            if ($precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }
    }

    /**
     * The string RawJson::jsonSerialize() returns while encode() runs, or null outside it.
     */
    public static function placeholder(string $json): ?string
    {
        if (self::$raw === null) {
            return null;
        }
        self::$raw[] = $json;

        return self::marker(self::$nonce) . (count(self::$raw) - 1);
    }

    /**
     * Filled by placeholder() while json_encode() runs.
     *
     * @return list<string>
     */
    private static function collected(): array
    {
        return self::$raw ?? [];
    }

    private static function marker(string $nonce): string
    {
        return 'volttest-raw-json-' . $nonce . '-';
    }

    /**
     * Replaces each quoted placeholder with its text in one pass. The nonce is new on every call,
     * so a user string can't match; each placeholder must still appear exactly once.
     *
     * @param list<string> $raw
     *
     * @throws \JsonException when a placeholder is missing, repeated or malformed
     */
    private static function putBack(string $json, array $raw, string $nonce): string
    {
        $needle = '"' . self::marker($nonce);
        $out = '';
        $pos = 0;
        $seen = [];
        while (($at = strpos($json, $needle, $pos)) !== false) {
            $start = $at + strlen($needle);
            $digits = strspn($json, '0123456789', $start);
            $end = $start + $digits;
            $index = (int) substr($json, $start, $digits);
            if ($digits === 0 || ($json[$end] ?? '') !== '"' || ! isset($raw[$index]) || isset($seen[$index])) {
                throw new \JsonException('a JSON body read by fromJson() could not be written back');
            }
            $seen[$index] = true;
            $out .= substr($json, $pos, $at - $pos) . $raw[$index];
            $pos = $end + 1;
        }
        if (count($seen) !== count($raw)) {
            throw new \JsonException('a JSON body read by fromJson() could not be written back');
        }

        return $out . substr($json, $pos);
    }
}
