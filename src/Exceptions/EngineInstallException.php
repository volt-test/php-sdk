<?php

namespace VoltTest\Exceptions;

/**
 * Thrown when the SDK can't install the engine in Composer's bin directory: the platform is
 * unsupported, the download fails or its SHA-256 is not the pinned one, or the binary can't be
 * written.
 */
class EngineInstallException extends VoltTestException
{
}
