<?php

namespace VoltTest\Exceptions;

/**
 * Thrown when VoltTest Cloud could not be reached. A run that was already started keeps going.
 */
class CloudConnectionException extends CloudException
{
}
