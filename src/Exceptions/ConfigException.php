<?php

namespace VoltTest\Exceptions;

/**
 * Thrown when a setting of the test or of cloud() is wrong, or when a file or the engine that the test
 * needs is missing. The message says which one.
 */
class ConfigException extends VoltTestException
{
}
