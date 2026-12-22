<?php

namespace VoltTest\Result;

use VoltTest\Duration;

/**
 * Reads typed values from a decoded result document. Never throws or warns: a missing key or a
 * value of the wrong type gives the default.
 *
 * @internal
 */
final class Fields
{
    /**
     * @param array<array-key, mixed> $data
     */
    public static function int(array $data, string $key): int
    {
        return self::optionalInt($data, $key) ?? 0;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function optionalInt(array $data, string $key): ?int
    {
        $value = $data[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function float(array $data, string $key): float
    {
        return self::optionalFloat($data, $key) ?? 0.0;
    }

    /**
     * A JSON number as a float. Go writes a whole float as a JSON integer, e.g. "error_rate": 0.
     * Null for a number too large for a float, e.g. 1e999, which json_decode() makes INF.
     *
     * @param array<array-key, mixed> $data
     */
    public static function optionalFloat(array $data, string $key): ?float
    {
        $value = $data[$key] ?? null;

        return is_int($value) || (is_float($value) && is_finite($value)) ? (float) $value : null;
    }

    /**
     * @param array<array-key, mixed> $data
     */
    public static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * A JSON object, or null when the key is missing or holds anything else, a non-empty JSON
     * array included. An empty one reads as an empty object: decoded, they are the same.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>|null
     */
    public static function object(array $data, string $key): ?array
    {
        $value = $data[$key] ?? null;

        return is_array($value) && self::isObject($value) ? $value : null;
    }

    /**
     * The objects of a JSON array, skipping items that are not objects. Anything other than an
     * array, a JSON object included, gives none.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<array<array-key, mixed>>
     */
    public static function entries(array $data, string $key): array
    {
        $value = $data[$key] ?? null;
        $entries = [];
        foreach (is_array($value) && array_is_list($value) ? $value : [] as $entry) {
            if (is_array($entry) && self::isObject($entry)) {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /**
     * A millisecond value as a Duration, or null when it is missing, not a number, negative or
     * too long.
     *
     * @param array<array-key, mixed> $data
     */
    public static function duration(array $data, string $key): ?Duration
    {
        $value = $data[$key] ?? null;
        if (! is_int($value) && ! is_float($value)) {
            return null;
        }

        return Duration::fromResultMilliseconds($value);
    }

    /**
     * The "percentiles" object of a summary or step. A cloud document can lack it for a scope with
     * requests: then p50, p90, p95, p99 and max come from the flat fields, in the same shape. Null
     * when both are missing, or the flat ones are the zeros of a scope without measurements.
     *
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>|null
     */
    public static function responseTimes(array $data): ?array
    {
        if (array_key_exists('percentiles', $data)) {
            return self::object($data, 'percentiles');
        }
        if (self::int($data, 'total_requests') <= 0 || self::float($data, 'max_latency_ms') <= 0) {
            return null;
        }

        return [
            'p50' => $data['p50_latency_ms'] ?? null,
            'p90' => $data['p90_latency_ms'] ?? null,
            'p95' => $data['p95_latency_ms'] ?? null,
            'p99' => $data['p99_latency_ms'] ?? null,
            'max' => $data['max_latency_ms'] ?? null,
        ];
    }

    /**
     * Every duration of a "percentiles" object, keyed as in the JSON (e.g. "p99.9") and in its
     * order, so a percentile a newer engine adds is kept. "max" is not a percentile, and a value
     * that is not a duration is left out, as is an all-digit key, which PHP makes an integer.
     *
     * @param array<array-key, mixed>|null $percentiles
     *
     * @return array<string, Duration>
     */
    public static function percentiles(?array $percentiles): array
    {
        $durations = [];
        foreach ($percentiles ?? [] as $name => $value) {
            $duration = is_string($name) && $name !== 'max' ? self::duration([$name => $value], $name) : null;
            if ($duration !== null) {
                $durations[$name] = $duration;
            }
        }

        return $durations;
    }

    /**
     * $problem followed by the names that do exist, or a note that there are none.
     *
     * @param list<string> $names
     */
    public static function notFound(string $problem, string $intro, array $names): string
    {
        if ($names === []) {
            return $problem . ' There are none in the result.';
        }

        return sprintf('%s %s: %s.', $problem, $intro, implode(', ', array_map(
            static fn (string $name): string => "'" . $name . "'",
            $names
        )));
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function isObject(array $value): bool
    {
        return $value === [] || ! array_is_list($value);
    }
}
