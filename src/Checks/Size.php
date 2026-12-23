<?php

namespace VoltTest\Checks;

/**
 * The size grammar of body size checks and http.max_body_size: a number of bytes, or a number
 * and a unit (b, kb, mb, gb, kib, mib or gib), any case.
 *
 * @internal
 */
final class Size
{
    /** The value does not match the grammar. */
    public const NOT_A_SIZE = 'not a size';

    /** The value is a fraction of a byte with b, kb, mb, gb or no unit. */
    public const NOT_WHOLE = 'not whole';

    /** The largest http.max_body_size, in bytes (1 GiB). */
    public const MAX_BODY_BYTES = '1073741824';

    // Matched after ASCII lowercasing. No unit means bytes.
    private const PATTERN = '/\A([0-9]+)(?:\.([0-9]+))?(b|kb|mb|gb|kib|mib|gib)?\z/';

    // Fraction digits a unit can move before the point; later ones must be 0 for whole bytes.
    private const DECIMAL_DIGITS = ['' => 0, 'b' => 0, 'kb' => 3, 'mb' => 6, 'gb' => 9];

    // The power of two of each binary unit. Whether a fraction of one is whole bytes is left to the engine.
    private const BINARY_BITS = ['kib' => 10, 'mib' => 20, 'gib' => 30];

    /**
     * NOT_A_SIZE, NOT_WHOLE, or null when $value is a size.
     */
    public static function problem(string $value): ?string
    {
        return self::parse($value)[0];
    }

    /**
     * What is wrong with $value as http.max_body_size, without the value, or null when it is
     * accepted: the grammar, more than zero and at most 1 GiB, computed exactly.
     *
     * @param string $discard how to drop every body instead, e.g. "discardBodies: true"
     */
    public static function maxBodySizeProblem(string $value, string $discard): ?string
    {
        [$problem, $integer, $fraction, $unit] = self::parse($value);
        if ($problem === self::NOT_A_SIZE) {
            return 'must be a number of bytes, or a number and a unit (b, kb, mb, gb, kib, mib or gib) such as "4mib"';
        }
        if ($problem === self::NOT_WHOLE) {
            return 'must be a whole number of bytes';
        }
        if (preg_match('/[1-9]/', $integer . $fraction) !== 1) {
            return 'must be greater than zero; to drop every body, use ' . $discard;
        }
        if (self::aboveMaxBody(ltrim($integer, '0'), $fraction, $unit)) {
            return 'must be at most 1gib (' . self::MAX_BODY_BYTES . ' bytes)';
        }

        return null;
    }

    /**
     * @return array{string|null, string, string, string} the problem, then the integer digits,
     *                                                    fraction digits and lowercase unit
     */
    private static function parse(string $value): array
    {
        if (preg_match(self::PATTERN, strtolower($value), $m) !== 1) {
            return [self::NOT_A_SIZE, '', '', ''];
        }
        [$integer, $fraction, $unit] = [$m[1], $m[2] ?? '', $m[3] ?? ''];
        $digits = self::DECIMAL_DIGITS[$unit] ?? null;
        if ($digits !== null && trim(substr($fraction, $digits), '0') !== '') {
            return [self::NOT_WHOLE, $integer, $fraction, $unit];
        }

        return [null, $integer, $fraction, $unit];
    }

    // $integer has no leading zeros. Compares digit strings, so no value overflows an int.
    private static function aboveMaxBody(string $integer, string $fraction, string $unit): bool
    {
        $max = self::MAX_BODY_BYTES;
        if (strlen($integer) > strlen($max)) {
            return true;
        }
        $bits = self::BINARY_BITS[$unit] ?? null;
        if ($bits !== null) {
            // 2^bits divides 2^30, so the value is over the cap only past this many units.
            $limit = 1 << (30 - $bits);
            $units = (int) $integer;

            return $units > $limit || ($units === $limit && preg_match('/[1-9]/', $fraction) === 1);
        }
        $digits = self::DECIMAL_DIGITS[$unit];
        $bytes = ltrim($integer . str_pad(substr($fraction, 0, $digits), $digits, '0'), '0');

        return strlen($bytes) > strlen($max) || (strlen($bytes) === strlen($max) && strcmp($bytes, $max) > 0);
    }
}
