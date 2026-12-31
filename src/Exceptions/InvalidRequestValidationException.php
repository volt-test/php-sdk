<?php

namespace VoltTest\Exceptions;

/**
 * Thrown when a step gets a request that can't be sent: a URL such as 'example.com' without https://, a
 * body on a GET request, or a line break in a header. The message names the step.
 */
class InvalidRequestValidationException extends VoltTestException
{
    public static function create(string $message): self
    {
        return new self(
            sprintf(
                'Invalid request validation provided: "%s".',
                $message
            )
        );
    }
}
