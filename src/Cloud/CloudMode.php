<?php

namespace VoltTest\Cloud;

/**
 * The SDK call an engine process ran for; the value is its name in messages.
 *
 * @internal
 */
enum CloudMode: string
{
    case Dispatch = 'dispatch()';
    case Status = 'status()';
    case Wait = 'wait()';
}
