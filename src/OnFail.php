<?php

namespace VoltTest;

/**
 * What a failed check does. Pass it as onFail: to any Step::check...() method or Step::assert().
 *
 * Example: $step->checkStatus(200, onFail: OnFail::Abort)
 */
enum OnFail: string
{
    /** Counts the failure in the check rate only; the run does not fail. */
    case Record = 'record';

    /** Also fails the run. The default for status checks. */
    case Fail = 'fail';

    /** Fails the run and ends the virtual user's current iteration once the step's other checks have run. The test goes on. */
    case Abort = 'abort';
}
