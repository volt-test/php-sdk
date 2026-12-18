<?php

namespace VoltTest\Checks;

use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;

/**
 * Turns the five comparison words (below:, atMost:, above:, atLeast:, exactly:) into a
 * comparison such as "< 500ms" or "> 0", with the value forms the definition format accepts.
 *
 * @internal
 */
final class Comparison
{
    /** Each word and the operator it writes. */
    public const WORDS = ['below' => '<', 'atMost' => '<=', 'above' => '>', 'atLeast' => '>=', 'exactly' => '=='];

    private const WORD_LIST = 'one of below:, atMost:, above:, atLeast: or exactly:';

    // Matched after ASCII lowercasing. No unit means bytes.
    private const SIZE = '/\A[0-9]+(?:\.([0-9]+))?(b|kb|mb|gb|kib|mib|gib)?\z/';

    // Fraction digits a unit can move before the point; later ones must be 0 for whole bytes.
    // kib, mib and gib are left to the engine.
    private const SIZE_DIGITS = ['' => 0, 'b' => 0, 'kb' => 3, 'mb' => 6, 'gb' => 9];

    // Matched after ASCII lowercasing and never with the i flag, which under /u would let a
    // Greek capital Mu stand for an M. [0-9], because \d under /u takes other digits too.
    private const DURATION = '/\A[0-9]+(?:\.[0-9]+)?(?:us|\x{B5}s|\x{3BC}s|ms|s|m)\z/u';

    /**
     * @param array<string, int|null> $words the five words, null when not given
     *
     * @return string the operator, one space and the value, e.g. "> 0"
     *
     * @throws ConfigException without the step name, when not exactly one word is given or its
     *                         value is negative
     */
    public static function count(string $method, array $words): string
    {
        [$word, $value] = self::pick($method, $words);
        if ($value < 0) {
            throw new ConfigException(sprintf('%s() %s: must be 0 or more, got %d', $method, $word, $value));
        }
        $text = (string) $value;
        self::refuseNeverPasses($method, $word, $text, $text);

        return self::WORDS[$word] . ' ' . $text;
    }

    /**
     * @param array<string, int|string|null> $words the five words, null when not given
     *
     * @return string the operator, one space and the value, e.g. "< 50kb"
     *
     * @throws ConfigException without the step name, when not exactly one word is given or its
     *                         value is not a size
     */
    public static function size(string $method, array $words): string
    {
        [$word, $value] = self::pick($method, $words);
        if (is_int($value)) {
            if ($value < 0) {
                throw new ConfigException(sprintf('%s() %s: must be 0 or more bytes, got %d', $method, $word, $value));
            }
            $text = (string) $value;
            self::refuseNeverPasses($method, $word, $text, $text);

            return self::WORDS[$word] . ' ' . $text;
        }

        self::checkText($method, $word, $value, '50kb');
        if (preg_match(self::SIZE, strtolower($value), $m) !== 1) {
            throw new ConfigException(sprintf(
                '%s() %s: must be a whole number of bytes, or a number and a unit (b, kb, mb, gb, kib, mib or gib) such as "50kb", got %s',
                $method,
                $word,
                Check::quoteShort($value)
            ));
        }
        $digits = self::SIZE_DIGITS[$m[2] ?? ''] ?? null;
        if ($digits !== null && trim(substr($m[1] ?? '', $digits), '0') !== '') {
            throw new ConfigException(sprintf('%s() %s: must be a whole number of bytes, got %s', $method, $word, Check::quoteShort($value)));
        }
        self::refuseNeverPasses($method, $word, $value, Check::quoteShort($value));

        return self::WORDS[$word] . ' ' . $value;
    }

    /**
     * @param array<string, Duration|string|null> $words the five words, null when not given
     *
     * @return string the operator, one space and the value, e.g. "< 500ms"
     *
     * @throws ConfigException without the step name, when not exactly one word is given or its
     *                         value is not a duration
     */
    public static function duration(string $method, array $words): string
    {
        [$word, $value] = self::pick($method, $words);
        if ($value instanceof Duration) {
            // Duration's own text has forms like 1s500ms, which a comparison can't take.
            $value = $value->toMilliseconds() . 'ms';
        } else {
            self::checkText($method, $word, $value, '500ms');
            $lower = strtolower($value);
            if (preg_match(self::DURATION, $lower) !== 1) {
                throw new ConfigException(sprintf(
                    '%s() %s: must be a number and a unit (us, ms, s or m) such as "500ms" or "1.5s", got %s%s',
                    $method,
                    $word,
                    Check::quoteShort($value),
                    self::durationHint($lower)
                ));
            }
        }
        self::refuseNeverPasses($method, $word, $value, Check::quoteShort($value));

        return self::WORDS[$word] . ' ' . $value;
    }

    /**
     * @template T of Duration|int|string
     *
     * @param array<string, T|null> $words
     *
     * @return array{string, T} the word given and its value
     *
     * @throws ConfigException when not exactly one word is given
     */
    private static function pick(string $method, array $words): array
    {
        $given = array_filter($words, static fn (mixed $value): bool => $value !== null);
        if ($given === []) {
            throw new ConfigException(sprintf('%s() needs %s', $method, self::WORD_LIST));
        }
        if (count($given) > 1) {
            $names = array_map(static fn (string $word): string => $word . ':', array_keys($given));
            $last = array_pop($names);

            throw new ConfigException(sprintf('%s() takes only %s, got %s and %s', $method, self::WORD_LIST, implode(', ', $names), $last));
        }
        $word = array_key_first($given);

        return [$word, $given[$word]];
    }

    /**
     * Refuses invalid UTF-8, which a /u regex can't read, and a value that starts with an operator.
     *
     * @throws ConfigException
     */
    private static function checkText(string $method, string $word, string $value, string $example): void
    {
        if (preg_match('//u', $value) !== 1) {
            throw new ConfigException(sprintf('%s() %s: must be valid UTF-8', $method, $word));
        }
        if (preg_match('/\A[ \t\r\n]*[<>=!]/', $value) === 1) {
            $bare = trim($value, " \t\r\n<>=!");

            throw new ConfigException(sprintf(
                '%s() %s: takes the value without an operator, such as %s; the word sets the operator, got %s',
                $method,
                $word,
                Check::quoteShort($bare === '' ? $example : $bare),
                Check::quoteShort($value)
            ));
        }
    }

    /**
     * Refuses below: with a zero value, which no response can pass.
     *
     * @throws ConfigException
     */
    private static function refuseNeverPasses(string $method, string $word, string $value, string $shown): void
    {
        if ($word === 'below' && preg_match('/[1-9]/', $value) !== 1) {
            throw new ConfigException(sprintf('%s() below: %s can never pass; use a value above zero', $method, $shown));
        }
    }

    private static function durationHint(string $lower): string
    {
        return match (true) {
            preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $lower) === 1 => sprintf('; did you mean %s?', Check::quoteShort($lower . 'ms')),
            preg_match('/\A[0-9]+(?:\.[0-9]+)?h\z/', $lower) === 1 => '; write hours as minutes, such as "60m"',
            preg_match('/\A(?:[0-9]+(?:\.[0-9]+)?(?:h|m|s|ms|us|ns|\x{B5}s|\x{3BC}s)){2,}\z/u', $lower) === 1 => '; write one number and one unit, such as "90s"',
            preg_match('/\A[0-9]+(?:\.[0-9]+)?[ \t]+[^ \t]/', $lower) === 1 => '; remove the space between the number and its unit',
            default => '',
        };
    }
}
