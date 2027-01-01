<?php

namespace VoltTest;

/**
 * What a failed check does. Pass it as `onFail:` to any `Step::check...()` method or to Step::assert().
 *
 * Example: $step->checkStatus(200, onFail: OnFail::Abort)
 */
enum OnFail: string
{
    /**
     * Only counts the failure. It doesn't make the result Failed, unless a limit such as
     * `check_rate > 95%` fails. The request can still count as failed for another reason, such as its
     * status.
     */
    case Record = 'record';

    /** Makes the result Failed. The default for status checks. */
    case Fail = 'fail';

    /** Makes the result Failed and ends the virtual user's current iteration once the step's other checks have run. The test goes on. */
    case Abort = 'abort';
}
