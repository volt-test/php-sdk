<?php

namespace VoltTest\Cloud;

/**
 * The ids of a run VoltTest Cloud has started.
 *
 * @internal
 */
final readonly class CloudReceipt
{
    public function __construct(
        public string $runId,
        public string $testId,
        public string $dashboardUrl,
    ) {
    }

    /**
     * The receipt in the engine's output line, or null when one of its ids is missing.
     */
    public static function fromLine(?\stdClass $line): ?self
    {
        $runId = $line->run_id ?? null;
        $testId = $line->test_id ?? null;
        $dashboardUrl = $line->dashboard_url ?? null;
        if (! is_string($runId) || ! is_string($testId) || ! is_string($dashboardUrl)
            || $runId === '' || $testId === '' || $dashboardUrl === '') {
            return null;
        }

        return new self($runId, $testId, $dashboardUrl);
    }
}
