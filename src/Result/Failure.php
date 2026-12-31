<?php

namespace VoltTest\Result;

/**
 * A threshold or check result that can say what it measured in one line. Result::failures()
 * lists the ones that made the result Failed.
 *
 * Example: foreach ($result->failures() as $failure) { echo $failure->describe(), "\n"; }
 */
interface Failure
{
    /**
     * One line for a CI log, e.g. "Checkout/Pay: p95 < 500ms (actual 612.4ms)". Names are
     * printed with control characters and line breaks replaced by spaces.
     *
     * The text can change in any 2.x version. In code, read the properties of `ThresholdResult` and
     * `CheckResult`.
     *
     * Example: foreach ($result->failures() as $failure) { fwrite(STDERR, $failure->describe() . "\n"); }
     */
    public function describe(): string;
}
