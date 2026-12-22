<?php

namespace VoltTest\Cloud;

/**
 * What an engine process in a cloud mode left behind.
 *
 * @internal
 */
final readonly class EngineExit
{
    /**
     * @param string $errorText the engine's last lines on stderr, or ''
     * @param int|null $termSignal the signal that ended the engine
     * @param bool $signalled whether PHP got SIGINT or SIGTERM while it ran
     * @param float|null $killedAfter seconds from PHP's signal to the SDK's SIGKILL, when that ended it
     */
    public function __construct(
        public int $code,
        public string $stdout,
        public string $errorText = '',
        public ?int $termSignal = null,
        public bool $signalled = false,
        public ?float $killedAfter = null,
    ) {
    }
}
