<?php

namespace VoltTest\Result;

/**
 * One check of one step, with how often it passed and failed in the whole test.
 *
 * Example: foreach ($result->checks as $check) { echo $check->describe(), "\n"; }
 */
final readonly class CheckResult implements Failure
{
    /**
     * @param string $name The check's name. A check without a `name:` gets one, such as "status in [200]",
     *                     which can change in any 2.x version.
     * @param string $scenario The scenario of the step the check is on.
     * @param string $step The step the check is on; for a step group's repeat_max, the group's name.
     * @param string|null $type The kind of check, e.g. "status" or "json"; null when it isn't known. A
     *                          later version can add values.
     * @param string|null $onFail What a failure does: "record", "fail" or "abort".
     * @param int $passes How often the check passed.
     * @param int $fails How often the check failed.
     * @param float $rate How often the check passed, in percent (0 to 100); 0 when it never ran.
     */
    private function __construct(
        public string $name,
        public string $scenario,
        public string $step,
        public ?string $type,
        public ?string $onFail,
        public int $passes,
        public int $fails,
        public float $rate,
    ) {
    }

    /**
     * @param array<array-key, mixed> $check An entry of the result document's "checks", decoded.
     *
     * @internal
     */
    public static function fromArray(array $check): self
    {
        $scope = Fields::object($check, 'scope') ?? [];

        return new self(
            name: Fields::string($check, 'name') ?? '',
            scenario: Fields::string($scope, 'scenario') ?? '',
            step: Fields::string($scope, 'step') ?? '',
            type: Fields::string($check, 'type'),
            onFail: Fields::string($check, 'on_fail'),
            passes: Fields::int($check, 'passes'),
            fails: Fields::int($check, 'fails'),
            rate: Fields::float($check, 'rate'),
        );
    }

    /**
     * True when the check failed at least once and that makes the result Failed. A check with
     * `OnFail::Record` never does that by itself, only through a limit on `check_rate`.
     *
     * Example:
     * foreach ($result->checks as $check) {
     *     if ($check->failed()) {
     *         echo $check->step, ': ', $check->name, "\n";
     *     }
     * }
     */
    public function failed(): bool
    {
        return $this->fails > 0 && $this->onFail !== 'record';
    }

    /**
     * One line for a CI log.
     *
     * Lines look like `Browse/Slow page: check "status in [200]" failed 3 of 197 (98.47% passed)` and
     * `Browse/Slow page: check "status in [200]" passed 196 of 196`. The text can change in any 2.x version.
     * In code, read the properties, such as `$step`, `$passes` and `$fails`.
     *
     * Example: foreach ($result->checks as $check) { echo $check->describe(), "\n"; }
     */
    public function describe(): string
    {
        $text = Line::prefix([$this->scenario, $this->step]) . 'check "' . $this->name . '" ';
        $text .= $this->fails > 0
            ? 'failed ' . $this->fails . ' of ' . ($this->passes + $this->fails)
                . ' (' . Line::rounded($this->rate, 2, false) . '% passed)'
            : 'passed ' . $this->passes . ' of ' . $this->passes;

        return Line::clean($text);
    }
}
