<?php

namespace VoltTest;

use Symfony\Component\Process\Process;

/**
 * Stops engines still running when PHP shuts down, as after exit() in a callback or a signal
 * handler, or after a fatal error. Both skip finally blocks. Without it, exit() lets
 * Process::__destruct() kill the engine at once, and a fatal error leaves it running to the end of
 * its test: either can also leave a cloud run going. Shutdown functions run before destructors.
 *
 * @internal
 */
final class ShutdownStop
{
    // Bytes kept free for stopAll(): after a fatal error at the memory limit, PHP has none left, and
    // Process reads the engine's pipes, at most 64 KB each, before it sends a signal.
    private const RESERVE = 262144;

    /** @var array<int, array{Process, float}> by object id */
    private static array $engines = [];

    private static string $reserve = '';

    private static bool $registered = false;

    /**
     * Registers the shutdown function, once. Call it early: an app's shutdown function that throws
     * or exits skips every one registered after it.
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
        if (self::$reserve === '') {
            self::$reserve = str_repeat("\0", self::RESERVE);
        }
    }

    public static function disarm(#[\SensitiveParameter] Process $process): void
    {
        unset(self::$engines[spl_object_id($process)]);
        if (self::$engines === []) {
            self::$reserve = '';
        }
    }

    private static function stopAll(): void
    {
        self::$reserve = '';
        $engines = self::$engines;
        self::$engines = [];
        foreach ($engines as [$process, $killAfter]) {
            // Never true in a child the app forked, so the end of a child leaves the engine alone.
            if ($process->isRunning()) {
                $process->stop($killAfter);
            }
        }
    }
}
