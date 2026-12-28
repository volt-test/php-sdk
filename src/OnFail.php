<?php

namespace VoltTest;

/**
 * What a failed check does. Pass it as onFail: to any Step::check...() method or Step::assert().
 *
 * Example: $step->checkStatus(200, onFail: OnFail::Abort)
 */
enum OnFail: string
{
    /** Only counts the failure, in the check rate. The request can still count as failed, e.g. because of its status. */
    case Record = 'record';

    /** Makes the result Failed. The default for status checks. */
    case Fail = 'fail';

    /** Makes the result Failed and ends the virtual user's current iteration once the step's other checks have run. The test goes on. */
    case Abort = 'abort';
}
