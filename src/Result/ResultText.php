<?php

namespace VoltTest\Result;

use VoltTest\Duration;

/**
 * The short text run() and a cloud run's wait() print when a test ends. It is for people: its words
 * can change in any version, so a script reads Result instead.
 *
 * @internal
 */
final class ResultText
{
    // At most this many lines for each list, with its "... and 3 more" line.
    private const FAILURES = 5;

    private const OTHERS = 3;

    // Bytes of one line's text, and of its end that stays when it is longer.
    private const LINE_LIMIT = 200;

    private const LINE_END = 70;

    // Bytes of the test's name, and of the address in an error line.
    private const NAME_LIMIT = 100;

    // An address is not cut below this, and leaves this much of the line to the "1234x ".
    private const SHORTEST_ADDRESS = 30;

    private const COUNT_ROOM = 12;

    // Wide enough for the longest label. Labels are ASCII, so str_pad() is right.
    private const LABEL_WIDTH = 15;

    // How the reason in an error text starts. The last one is any reason without ": " in it.
    private const REASONS = [
        'http_\d+: check failed: ',
        '(?:net/http: |dial tcp |expression_error |TLS certificate )',
        '',
    ];

    /**
     * The verdict and what is behind it, one line each, with a newline at the end.
     *
     * Example: "Checkout: Failed\n  Why            p95 < 100ms (actual 180.991ms)\n  ..."
     *
     * @param string|null $link the page of a cloud run; null for a local run
     */
    public static function of(string $name, Result $result, bool $colors = false, ?string $link = null): string
    {
        $verdict = $result->passed() ? 'Passed' : 'Failed';
        if ($colors) {
            $verdict = ($result->passed() ? "\e[1;32m" : "\e[1;31m") . $verdict . "\e[0m";
        }
        $counted = array_filter($result->checks, static fn (CheckResult $check): bool => $check->fails > 0 && ! $check->failed());
        // A cloud run can end without its numbers. Summary makes a missing count 0, so the document is asked.
        $hasIterations = $link === null || array_key_exists('iterations', Fields::object($result->toArray(), 'summary') ?? []);
        $hasNumbers = $hasIterations || $result->summary->requests !== 0;

        return implode("\n", [
            self::cut($name, self::NAME_LIMIT) . ': ' . $verdict,
            ...self::rows('Why', self::capped($result->passed() ? [] : self::reasons($result, $hasNumbers), self::FAILURES)),
            ...self::rows('Errors', self::capped(self::errors($result), self::OTHERS)),
            ...self::rows('Only counted', self::capped(array_map(
                static fn (CheckResult $check): string => $check->describe(),
                array_values($counted)
            ), self::OTHERS)),
            ...self::rows('Requests', [$hasNumbers ? self::requests($result, $link !== null) : 'no numbers from the cloud, see the link']),
            ...self::rows('Response time', $hasNumbers ? self::responseTime($result->summary) : []),
            ...self::rows('Iterations', $hasIterations ? [self::iterations($result->summary)] : []),
            // Not through rows(): a link that was cut opens nothing.
            ...($link === null ? [] : ['  ' . str_pad('Details', self::LABEL_WIDTH) . Line::clean($link)]),
        ]) . "\n";
    }

    /**
     * The label stands on the first line only.
     *
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private static function rows(string $label, array $texts): array
    {
        $rows = [];
        foreach ($texts as $i => $text) {
            $rows[] = '  ' . str_pad($i === 0 ? $label : '', self::LABEL_WIDTH) . self::cut($text, self::LINE_LIMIT, self::LINE_END);
        }

        return $rows;
    }

    /**
     * @param list<string> $texts
     *
     * @return list<string>
     */
    private static function capped(array $texts, int $limit): array
    {
        $more = count($texts) - $limit;

        return $more <= 0 ? $texts : [...array_slice($texts, 0, $limit - 1), sprintf('... and %d more', $more + 1)];
    }

    /**
     * Why the result is Failed: what failures() can't say, then failures(). Never empty.
     *
     * @return list<string>
     */
    private static function reasons(Result $result, bool $hasNumbers): array
    {
        $failures = $result->failures();
        $requests = $result->summary->requests;
        $reasons = [];
        if ($result->status === 'aborted') {
            // The limits that ended the test, with the values of that moment.
            foreach ($result->abortThresholds as $limit) {
                $reasons[] = 'stopped early by a limit: ' . $limit->describe();
                $failures = array_filter($failures, static fn (Failure $failure): bool => ! $failure instanceof ThresholdResult
                    || [$failure->scenario, $failure->step, $failure->expr] !== [$limit->scenario, $limit->step, $limit->expr]);
            }
            if ($reasons === []) {
                $reasons[] = 'stopped early' . match ($result->abortReason) {
                    null => '',
                    // The cloud doesn't say which one.
                    'threshold' => ' by a limit',
                    default => ': ' . $result->abortReason,
                };
            }
        } elseif ($result->status === 'stopped') {
            $reasons[] = 'the test was stopped before its end';
        } elseif ($result->status !== 'completed') {
            $reasons[] = 'the test ended with status "' . $result->status . '"';
        } elseif ($hasNumbers && $requests === $result->summary->failedRequests) {
            // Can be the only reason: a test may allow every failed request.
            $reasons[] = $requests === 0 ? 'no request finished' : 'every request failed';
        } elseif ($failures === []) {
            $reasons[] = 'the engine gave no reason';
        }

        return [...$reasons, ...array_map(static fn (Failure $failure): string => $failure->describe(), array_values($failures))];
    }

    /**
     * The error lines, most frequent first. Texts that are equal once cleaned are one line.
     *
     * @return list<string>
     */
    private static function errors(Result $result): array
    {
        $counts = [];
        foreach ($result->errors as $error) {
            $text = self::error($error->message === '' ? $error->type : $error->message);
            $counts[$text] = ($counts[$text] ?? 0) + $error->count;
        }
        arsort($counts);
        $lines = [];
        foreach ($counts as $text => $count) {
            $lines[] = $count . 'x ' . $text;
        }

        return $lines;
    }

    /**
     * An engine error text, such as "[Pay] GET https://shop.test/pay: http_500", without the secrets
     * of its address: the printed text ends up in CI logs. A long address is shortened, so the reason
     * behind it stays.
     */
    private static function error(string $message): string
    {
        // Nothing marks the end of the address, and it can have ": " in it too. So each pattern takes
        // the last place that fits: it is better to lose a part of the reason than to print a secret.
        foreach (self::REASONS as $start) {
            if (preg_match('~^((?:\[.*?\] )?(?:[a-z ]+: )*[A-Z]+ )(.*)(: ' . $start . '.*)$~s', $message, $parts) !== 1) {
                continue;
            }
            [, $request, $address, $reason] = $parts;
            $room = self::LINE_LIMIT - self::COUNT_ROOM - strlen($request . $reason);

            return $request . self::cut(self::withoutSecrets($address), max(self::SHORTEST_ADDRESS, min(self::NAME_LIMIT, $room))) . $reason;
        }

        // Such as "[Pay] failed to process response: ...", which names no address.
        return str_contains($message, '://') ? self::withoutSecrets($message) : $message;
    }

    /**
     * $address without its user name, password, query and fragment, such as "https://shop.test/pay?...",
     * or only "https://..." when a password may hold "/", "?" or "#": nobody can tell where it ends.
     */
    private static function withoutSecrets(string $address): string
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

    private static function requests(Result $result, bool $fromCloud): string
    {
        $summary = $result->summary;
        $time = $result->duration;
        $rate = ' (' . number_format($summary->rps, 1, '.', '') . ' per second)';
        // A run takes time, and requests have a rate, so such a 0 is a number the cloud did not record.
        if ($fromCloud) {
            $time = $time?->toMilliseconds() === 0.0 ? null : $time;
            $rate = $summary->requests !== 0 && $summary->rps === 0.0 ? '' : $rate;
        }

        return $summary->requests
            . ($time === null ? '' : ' in ' . self::length($time) . $rate)
            . ', ' . $summary->failedRequests . ' failed'
            . ($summary->failedRequests === 0 ? '' : ' (' . self::percent($summary->failedRequests, $summary->requests) . ')');
    }

    /**
     * @return list<string> one text, or none when nothing was measured
     */
    private static function responseTime(Summary $summary): array
    {
        $times = [];
        foreach (['p50' => $summary->p50, 'p95' => $summary->p95, 'max' => $summary->max] as $name => $time) {
            if ($time !== null) {
                // A percentile comes from a histogram and can be a little above the exact maximum.
                $times[] = $name . ' ' . self::time(min($time->toMilliseconds(), $summary->max?->toMilliseconds() ?? INF));
            }
        }

        return $times === [] ? [] : [implode(', ', $times)];
    }

    private static function iterations(Summary $summary): string
    {
        return $summary->iterations . ' finished'
            . ($summary->interruptedIterations === 0 ? '' : sprintf(', %d cut off at the end (a request still waiting then is not counted)', $summary->interruptedIterations))
            . ($summary->droppedIterations === 0 ? '' : sprintf(', %d not started (every virtual user was busy)', $summary->droppedIterations));
    }

    /**
     * Never "0%" for a failed request, and "100%" only when every one failed.
     */
    private static function percent(int $failed, int $requests): string
    {
        if ($failed >= $requests || $requests <= 0) {
            return '100%';
        }
        $percent = $failed / $requests * 100;

        return $percent < 0.01 ? 'under 0.01%' : Line::exact(min(round($percent, 2), 99.99)) . '%';
    }

    private static function time(float $ms): string
    {
        return match (true) {
            $ms < 9.95 => number_format($ms, 1, '.', '') . 'ms',
            $ms < 999.5 => number_format($ms, 0, '.', '') . 'ms',
            default => number_format($ms / 1000, 2, '.', '') . 's',
        };
    }

    private static function length(Duration $duration): string
    {
        $ms = $duration->toMilliseconds();
        $seconds = (int) round($ms / 1000);

        return match (true) {
            $ms < 950 => self::time($ms),
            $ms < 59_950 => number_format($ms / 1000, 1, '.', '') . 's',
            default => sprintf('%dm %02ds', intdiv($seconds, 60), $seconds % 60),
        };
    }

    /**
     * $text on one line, and shortened to about $limit bytes: "..." replaces what was before the last
     * $end bytes.
     */
    private static function cut(string $text, int $limit, int $end = 0): string
    {
        $text = Line::clean($text);
        if (strlen($text) <= $limit) {
            return $text;
        }

        // A character that was cut in two would print as garbage.
        return preg_replace('/[\xC0-\xFF][\x80-\xBF]*\z/', '', substr($text, 0, $limit - $end)) . '...'
            . ($end === 0 ? '' : preg_replace('/\A[\x80-\xBF]+/', '', substr($text, -$end)));
    }
}
