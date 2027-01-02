<?php

namespace VoltTest;

use Tests\Support\TestableProcessManager;

/**
 * The SDK's classes in this namespace call this one instead of PHP's usleep(). Load it in a process of
 * its own, before the SDK's first pause there.
 */
function usleep(int $microseconds): void
{
    TestableProcessManager::$pauses[] = $microseconds;
    \usleep($microseconds);
}
