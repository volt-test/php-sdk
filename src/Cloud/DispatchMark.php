<?php

namespace VoltTest\Cloud;

/**
 * What became of the clients VoltTest::cloud() returned, so that run() can tell when all of them were
 * dropped unused. The test and its clients share it. It points at none of them, so it keeps nothing
 * alive, and a test that has one can still be serialized.
 *
 * @internal
 */
final class DispatchMark
{
    /** Whether dispatch() was called on one of them. */
    public bool $dispatched = false;

    /** How many of them are still alive. */
    public int $clients = 0;
}
