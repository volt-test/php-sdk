<?php

namespace VoltTest\Result;

use VoltTest\Duration;
use VoltTest\ThresholdExpression;

/**
 * One threshold as the engine evaluated it. The verdict is the engine's: $passed is the
 * entry's own, never worked out again from the expression.
 *
 * Example: foreach ($result->thresholds as $t) { echo $t->describe(), "\n"; }
 */
final readonly class ThresholdResult implements Failure
{
    /**
     * @param string $scope Where the threshold was declared: "test", "scenario" or "step".
     * @param string|null $scenario The scenario's name; null for the test scope.
     * @param string|null $step The step's name; null unless the scope is "step".
     * @param string $expr The expression as written, e.g. "p95 < 500ms".
     * @param float|null $actual The measured value in $unit; null when nothing was measured.
     * @param string $unit "ms" for durations, "%" for rates, "req/s" for rps, "bytes" for sizes
     *                     and "" for counts.
     * @param string|null $status "passed", "failed" or "no_data"; newer engines may add values.
     * @param bool $passed True when the threshold held. A missing value counts as false.
     */
    private function __construct(
        public string $scope,
        public ?string $scenario,
        public ?string $step,
        public string $expr,
        public ?float $actual,
        public string $unit,
        public ?string $status,
        public bool $passed,
    ) {
    }

    /**
     * @param array<array-key, mixed> $threshold An entry of the result document's "thresholds"
     *                                           or "abort_reason.thresholds", decoded.
     *
     * @internal
     */
    public static function fromArray(array $threshold): self
    {
        return new self(
            scope: Fields::string($threshold, 'scope') ?? '',
            scenario: Fields::string($threshold, 'scenario'),
            step: Fields::string($threshold, 'step'),
            expr: Fields::string($threshold, 'expr') ?? '',
            actual: Fields::optionalFloat($threshold, 'actual'),
            unit: Fields::string($threshold, 'unit') ?? '',
            status: Fields::string($threshold, 'status'),
            passed: ($threshold['passed'] ?? null) === true,
        );
    }

    /**
     * True when there was nothing to measure, e.g. for `p95 < 500ms` on a step that never ran. The engine
     * counts that as failed.
     *
     * Example:
     * foreach ($result->thresholds as $threshold) {
     *     if ($threshold->noData()) {
     *         echo $threshold->expr, "\n";
     *     }
     * }
     */
    public function noData(): bool
    {
        return $this->status === 'no_data';
    }

    /**
     * One line for a CI log: the scope's names, the expression and the measured value, with
     * ", passed" at the end when the threshold held.
     *
     * A rate or rps value is rounded to 2 decimals away from passing, so a failed
     * "error_rate < 0.01%" with 0.012 prints 0.02%, never 0.01%. A time from one second up is
     * rounded in the same way and printed in seconds, e.g. 1.82s.
     *
     * Lines look like "Checkout/Pay: p95 < 500ms (actual 612.4ms)", "error_rate < 1% (actual 0.4%), passed"
     * and "Buyer/Pay: p95 < 500ms (no data: nothing was measured)". The text can change in any 2.x version.
     * In code, read the properties, such as `$expr`, `$actual` and `$passed`.
     *
     * Example: foreach ($result->thresholds as $threshold) { echo $threshold->describe(), "\n"; }
     */
    public function describe(): string
    {
        $names = match ($this->scope) {
            'step' => [$this->scenario, $this->step],
            'scenario' => [$this->scenario],
            default => [],
        };
        $text = Line::prefix($names) . $this->expr;
        $detail = match (true) {
            $this->noData() => '(no data: nothing was measured)',
            $this->actual === null => '(actual unknown)',
            default => '(actual ' . $this->actualText($this->actual) . ')',
        };
        $text = $text === '' ? $detail : $text . ' ' . $detail;

        return Line::clean($this->passed ? $text . ', passed' : $text);
    }

    private function actualText(float $actual): string
    {
        $up = $this->roundUp();
        if ($this->unit === 'ms') {
            return $actual < 1000
                ? (string) (Duration::fromResultMilliseconds($actual) ?? Line::exact($actual) . 'ms')
                : Line::rounded($actual / 1000, 2, $up) . 's';
        }

        return match ($this->unit) {
            '%' => Line::rounded($actual, 2, $up) . '%',
            'req/s' => Line::rounded($actual, 2, $up) . ' req/s',
            'bytes' => Line::rounded($actual, 0, $up) . ' bytes',
            '' => Line::rounded($actual, 0, $up) . $this->noun($actual),
            default => Line::exact($actual) . ' ' . $this->unit,
        };
    }

    // Says what the number of a "failed" threshold counts; other counts are named by their metric.
    private function noun(float $actual): string
    {
        if (ThresholdExpression::metric($this->expr) !== 'failed') {
            return '';
        }

        return $actual === 1.0 ? ' failed request' : ' failed requests';
    }

    // Away from passing: a failed "<" rounds up and a failed ">" down; a passed one the other
    // way. Null when there is no direction to round in.
    private function roundUp(): ?bool
    {
        // Cleaned first, so a tab around the operator reads as a space.
        $upWhenFailed = match (Line::operator(Line::clean($this->expr))) {
            '<', '<=' => true,
            '>', '>=' => false,
            default => null,
        };

        return $upWhenFailed === null ? null : $upWhenFailed !== $this->passed;
    }
}
