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

    /**
     * Floats are written with the shortest text that reads back the same (19.9, not
     * 19.899999999999999), whatever serialize_precision is set to.
     *
     * @throws \JsonException when the value can't be encoded, e.g. invalid UTF-8, NAN or INF
     */
    public static function encode(mixed $value, bool $pretty = false): string
    {
        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');

        try {
            return json_encode($value, self::FLAGS | ($pretty ? JSON_PRETTY_PRINT : 0));
        } finally {
            if ($precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }
    }
}
