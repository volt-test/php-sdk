<?php

namespace VoltTest\Exceptions;

/**
 * Thrown when the account's plan does not allow the run now, e.g. too many runs at once.
 */
class PlanLimitException extends CloudException
{
}
