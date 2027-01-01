<?php

namespace VoltTest\Exceptions;

/**
 * Thrown by run(), dispatch(), status() and wait() when the version check shows that the engine is
 * too old for this SDK, gives no version report or can't run cloud tests. The call ran nothing and
 * sent nothing; a cloud run that had already started keeps going. The message names the engine
 * binary and the oldest engine version that works.
 */
class UnsupportedByEngineException extends ConfigException
{
}
