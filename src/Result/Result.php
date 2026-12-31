<?php

namespace VoltTest\Result;

use VoltTest\Duration;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\ProgressStream;
use VoltTest\UserClass;

/**
 * The engine's result document of a run. The verdict is the engine's, or for a cloud run the
 * cloud's, on the data of all its load nodes: the SDK does not evaluate thresholds or checks again.
 *
 * Example: if (! $result->passed()) { echo $result->status; }
 */
final class Result
{
    /**
     * How the run ended: "completed", "stopped", "failed" or "aborted". Other values may come from
     * newer engines.
     */
    public readonly string $status;

    /**
     * Why the engine aborted the run, e.g. "threshold" when a threshold with abortOnFail() failed.
     * Null unless the status is "aborted".
     */
    public readonly ?string $abortReason;

    /**
     * The abort_on_fail thresholds that failed when the engine aborted the run, evaluated from
     * the start to the moment it aborted. Empty unless the status is "aborted".
     *
     * @var list<ThresholdResult>
     */
    public readonly array $abortThresholds;

    /**
     * Every threshold of the definition, evaluated over the whole run, in definition order: the
     * test's, then each scenario's followed by its steps'. An added "failed < 1" (see
     * VoltTest::thresholds()) is the last of the test's.
     *
     * @var list<ThresholdResult>
     */
    public readonly array $thresholds;

    /**
     * Every check of every step, in definition order.
     *
     * @var list<CheckResult>
     */
    public readonly array $checks;

    /**
     * Failed requests grouped by their error text, most frequent first.
     *
     * @var list<ErrorDetail>
     */
    public readonly array $errors;

    /**
     * Every request of the run together. Never null: a document without a summary gives zeros
     * and null durations.
     */
    public readonly Summary $summary;

    /**
     * Every scenario of the definition, in definition order.
     *
     * @var list<ScenarioResult>
     */
    public readonly array $scenarios;

    /**
     * When the run started, or null when the engine's time is missing or not RFC 3339.
     */
    public readonly ?\DateTimeImmutable $startedAt;

    /**
     * When the load ended, including any stop grace, or null when the engine's time is missing
     * or not RFC 3339.
     */
    public readonly ?\DateTimeImmutable $endedAt;

    /**
     * endedAt minus startedAt to the microsecond, or null when either is null, the end is
     * before the start, or it is longer than about 292 years.
     */
    public readonly ?Duration $duration;

    /**
     * @param array<array-key, mixed> $document
     * @param array<string, list<string>> $classes the names of the scenarios made from each scenario
     *                                             class, by UserClass::key()
     */
    private function __construct(
        private readonly bool $passed,
        string $status,
        private readonly array $document,
        private readonly string $json,
        private readonly array $classes,
    ) {
        $this->status = $status;
        $abort = Fields::object($document, 'abort_reason') ?? [];
        $this->abortReason = Fields::string($abort, 'reason');
        $this->abortThresholds = array_map(ThresholdResult::fromArray(...), Fields::entries($abort, 'thresholds'));
        $this->thresholds = array_map(ThresholdResult::fromArray(...), Fields::entries($document, 'thresholds'));
        $this->checks = array_map(CheckResult::fromArray(...), Fields::entries($document, 'checks'));
        $this->errors = array_map(ErrorDetail::fromArray(...), Fields::entries($document, 'errors'));
        $this->summary = Summary::fromArray(Fields::object($document, 'summary') ?? []);
        $this->scenarios = array_map(ScenarioResult::fromArray(...), Fields::entries($document, 'scenario_stats'));
        $this->startedAt = ProgressStream::time($document['started_at'] ?? null);
        $this->endedAt = ProgressStream::time($document['ended_at'] ?? null);
        $this->duration = $this->startedAt === null || $this->endedAt === null
            ? null
            : self::between($this->startedAt, $this->endedAt);
    }

    /**
     * The result read from the engine's stdout, or null when stdout is not one complete result
     * document followed by a newline.
     *
     * @param array<string, list<string>> $classes the names of the scenarios made from each scenario
     *                                             class, by UserClass::key()
     *
     * @internal
     */
    public static function fromEngineOutput(string $stdout, array $classes = []): ?self
    {
        if (! str_ends_with($stdout, "\n")) {
            return null;
        }
        $json = substr($stdout, 0, -1);
        // A duplicate key keeps its last value, as json_decode() does.
        $document = json_decode($json, true);
        if (! is_array($document) || ! is_bool($document['passed'] ?? null) || ! is_string($document['status'] ?? null)) {
            return null;
        }

        return new self($document['passed'], $document['status'], $document, $json, $classes);
    }

    /**
     * The engine's verdict: true when the run completed, every threshold passed, no check failed (a
     * "record" check aside) and at least one request got an answer. A Failed result doesn't throw, so
     * set the exit code of your script from it.
     *
     * Example: exit($result->passed() ? 0 : 1);
     */
    public function passed(): bool
    {
        return $this->passed;
    }

    /**
     * What made the result Failed: the thresholds that did not pass, "no data" ones included, in
     * definition order, then the checks that failed(). A failed "record" check is in $checks but
     * not here.
     *
     * An empty list does not mean the result is Passed: a stopped run is not passed(), and neither
     * is a run in which no request got an answer, even when every threshold and check held. A
     * request still waiting when the test ended counts as interrupted, not as failed. Check
     * passed() for the verdict, and $errors for why requests failed.
     *
     * Example: foreach ($result->failures() as $failure) { echo $failure->describe(), "\n"; }
     *
     * @return list<Failure>
     */
    public function failures(): array
    {
        return [
            ...array_filter($this->thresholds, static fn (ThresholdResult $threshold): bool => ! $threshold->passed),
            ...array_filter($this->checks, static fn (CheckResult $check): bool => $check->failed()),
        ];
    }

    /**
     * The scenario with this name, or the one a scenario class was used for. A name wins over a class.
     *
     * The class works on the result of a run of the test that has the class. A scenario read by
     * VoltTest::fromJson() has no class: look it up by name.
     *
     * Example: echo $result->scenario('Checkout')->step('Pay')->p95;
     * Example: echo $result->scenario(CheckoutScenario::class)->iterations;
     *
     * @throws VoltTestException when the result has no such scenario, or the class was used for
     *                           several scenarios; the message lists their names
     */
    public function scenario(string $name): ScenarioResult
    {
        return $this->named($name) ?? $this->ofClass($name) ?? throw new VoltTestException(Fields::notFound(
            sprintf("The result has no scenario named '%s'.", UserClass::label($name)),
            'Its scenarios are',
            array_map(static fn (ScenarioResult $scenario): string => $scenario->name, $this->scenarios),
        ));
    }

    private function named(string $name): ?ScenarioResult
    {
        foreach ($this->scenarios as $scenario) {
            if ($scenario->name === $name) {
                return $scenario;
            }
        }

        return null;
    }

    /**
     * @throws VoltTestException when the class was used for several scenarios
     */
    private function ofClass(string $class): ?ScenarioResult
    {
        $key = UserClass::key($class);
        foreach ($this->classes as $used => $names) {
            if (strcasecmp($used, $key) !== 0) {
                continue;
            }
            if (count($names) > 1) {
                throw new VoltTestException(sprintf(
                    "%s was used for %d scenarios; pass the name of one: '%s'.",
                    UserClass::label($used),
                    count($names),
                    implode("', '", $names)
                ));
            }

            return $this->named($names[0]);
        }

        return null;
    }

    /**
     * The whole result document, decoded with JSON objects as associative arrays.
     *
     * Example: echo $result->toArray()['engine_version'];
     *
     * @return array<array-key, mixed>
     */
    public function toArray(): array
    {
        return $this->document;
    }

    /**
     * The result document as the engine wrote it, without the trailing newline. After a cloud run,
     * your VoltTest API key is replaced by [REDACTED]; other secrets in it are not.
     *
     * Example: file_put_contents('result.json', $result->toJson());
     */
    public function toJson(): string
    {
        return $this->json;
    }

    // Whole microseconds, as the progress stream counts elapsed time: a float of seconds since
    // 1970 loses precision.
    private static function between(\DateTimeImmutable $start, \DateTimeImmutable $end): ?Duration
    {
        $micros = ((int) $end->format('U') - (int) $start->format('U')) * 1_000_000
            + (int) $end->format('u') - (int) $start->format('u');
        // Checked before the multiply, which would overflow to a float.
        if ($micros < 0 || $micros > intdiv(PHP_INT_MAX, 1000)) {
            return null;
        }

        return Duration::fromNanoseconds($micros * 1000);
    }
}
