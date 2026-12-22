<?php

namespace VoltTest\Cloud;

use Symfony\Component\Process\Process;

/**
 * Stops cloud engines still running when PHP shuts down, as after exit() in a signal handler or a
 * fatal error, which skip finally blocks. Without it, exit() lets Process::__destruct() kill the
 * engine at once and a fatal error leaves it unsignalled: either can leave a run going.
 * Shutdown functions run before destructors.
 *
 * @internal
 */
final class ShutdownStop
{
    /** @var array<int, array{Process, float}> by object id */
    private static array $engines = [];

    private static bool $registered = false;

    /**
     * Registers the shutdown function, once. A shutdown function that throws skips every one
     * registered after it, as ErrorHandler's does after a fatal error, so call this before those.
     */
    public static function register(): void
    {
        if (! self::$registered) {
            register_shutdown_function(self::stopAll(...));
            self::$registered = true;
        }
    }

    /**
     * Gives $process $killAfter seconds after a SIGTERM should PHP shut down before disarm().
     */
    public static function arm(#[\SensitiveParameter] Process $process, float $killAfter): void
    {
        self::register();
        self::$engines[spl_object_id($process)] = [$process, $killAfter];
    }

    public static function disarm(#[\SensitiveParameter] Process $process): void
    {
        unset(self::$engines[spl_object_id($process)]);
    }

    private static function stopAll(): void
    {
        $engines = self::$engines;
        self::$engines = [];
        foreach ($engines as [$process, $killAfter]) {
            if ($process->isRunning()) {
                $process->stop($killAfter);
            }
        }
    }
}
