<?php

namespace VoltTest\Exceptions;

/**
 * Thrown by step() when the name of the step is empty. The name '0' counts as empty too.
 */
class InvalidStepException extends VoltTestException
{
    public static function create(string $message): self
    {
        return new self(
            sprintf(
                'Invalid step provided: "%s".',
                $message
            )
        );
    }
}
