<?php

namespace VoltTest\Exceptions;

/**
 * Thrown by run(), dispatch(), status() and wait() when the version check shows that the engine
 * can't run 2.0 definitions, is a 2.0 preview too old for this SDK, or can't run cloud tests. The
 * call ran nothing and sent nothing; a cloud run that had already started keeps going. The message
 * names the engine binary and the oldest engine version that works.
 */
class UnsupportedByEngineException extends ConfigException
{
}
