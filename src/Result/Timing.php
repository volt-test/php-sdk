<?php

namespace VoltTest\Result;

/**
 * Where the time of the requests went, phase by phase, for the requests that got an answer and could be
 * timed. `connecting` and `tlsHandshaking` are 0 for a request that uses an open connection. Looking up
 * the host name isn't in any phase. With redirects, only the last request is timed.
 *
 * Example: $timing = $result->summary->timing; printf("ttfb avg %s, tls max %s\n", $timing?->waiting?->avg, $timing?->tlsHandshaking?->max);
 */
final readonly class Timing
{
    /**
     * @param int $count How many requests were timed; at most the number of requests.
     * @param PhaseTiming|null $connecting Opening the TCP connection.
     * @param PhaseTiming|null $tlsHandshaking The TLS handshake; zero on plain HTTP.
     * @param PhaseTiming|null $sending Writing the request.
     * @param PhaseTiming|null $waiting The time to first byte: from sending the request until the answer
     *                                  starts. The only phase with percentiles.
     * @param PhaseTiming|null $receiving Reading the response body.
     */
    private function __construct(
        public int $count,
        public ?PhaseTiming $connecting,
        public ?PhaseTiming $tlsHandshaking,
        public ?PhaseTiming $sending,
        public ?PhaseTiming $waiting,
        public ?PhaseTiming $receiving,
    ) {
    }

    /**
     * @param array<array-key, mixed> $timings The "timings" object of the result document, decoded.
     *
     * @internal
     */
    public static function fromArray(array $timings): self
    {
        return new self(
            count: Fields::int($timings, 'count'),
            connecting: self::phase($timings, 'connecting'),
            tlsHandshaking: self::phase($timings, 'tls_handshaking'),
            sending: self::phase($timings, 'sending'),
            waiting: self::phase($timings, 'waiting'),
            receiving: self::phase($timings, 'receiving'),
        );
    }

    /**
     * @param array<array-key, mixed> $timings
     */
    private static function phase(array $timings, string $key): ?PhaseTiming
    {
        $phase = Fields::object($timings, $key);

        return $phase === null ? null : PhaseTiming::fromArray($phase);
    }
}
