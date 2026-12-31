<?php

namespace VoltTest\Exceptions;

/**
 * The parent of every exception of the SDK, so catching it catches them all. It is also thrown itself, e.g.
 * for a load that can't be used, such as `duration: '30'` without a unit, or for a step that the result
 * doesn't have.
 */
class VoltTestException extends \Exception
{
    public function __construct(string $message, int $code = 0, ?\Exception $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
