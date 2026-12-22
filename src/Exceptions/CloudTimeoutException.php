<?php

namespace VoltTest\Exceptions;

/**
 * Thrown by wait() when its timeout passed before the run ended: the run keeps going and wait()
 * can be called again. Also thrown when a request of dispatch() or status() took too long.
 */
class CloudTimeoutException extends CloudException
{
}
