<?php

namespace Tests\Units\Cloud;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudEngine;
use VoltTest\ProcessManager;

/**
 * When a cloud call signals and kills the engine, on the SDK's real limits. A signal reaches PHP at 100 s.
 */
class StopRuleTest extends TestCase
{
    private const TERM = 15;

    private const KILL = 9;

    public function testSigtermIsSentOnceAfterTwoSeconds(): void
    {
        foreach ([self::engine()->dispatchStop, self::engine()->waitStop] as $rule) {
            $this->assertNull($rule->next(100.0, null, 101.9, false));
            $this->assertSame(self::TERM, $rule->next(100.0, null, 102.0, false));
            $this->assertNull($rule->next(100.0, 102.0, 102.1, false));
            $this->assertNull($rule->next(100.0, 102.0, 130.0, false));
        }
    }

    public function testNoSigtermOnceTheEngineSaysItStops(): void
    {
        $this->assertNull(self::engine()->waitStop->next(100.0, null, 110.0, true));
    }

    public function testDispatchLeavesTheEngineAtLeast130Seconds(): void
    {
        $rule = self::engine()->dispatchStop;

        // An upload in flight at the signal can take 120 s, and a run start 75 s.
        $this->assertNull($rule->next(100.0, 102.0, 229.9, false), 'Killed within 130 s of the signal: that can orphan a run');
        $this->assertNull($rule->next(100.0, 102.0, 231.9, false));
        $this->assertSame(self::KILL, $rule->next(100.0, 102.0, 232.0, false));
    }

    public function testWaitLeavesTheEngineMoreThan35Seconds(): void
    {
        $rule = self::engine()->waitStop;

        $this->assertNull($rule->next(100.0, 102.0, 144.9, false), 'Killed within 45 s of the signal');
        $this->assertSame(self::KILL, $rule->next(100.0, 102.0, 147.0, false));
        $this->assertNull($rule->next(100.0, null, 144.9, true));
        $this->assertSame(self::KILL, $rule->next(100.0, null, 145.0, true));
    }

    public function testAnEngineThatGotNoSignalIsNeverKilledFirst(): void
    {
        // PHP was suspended past every limit before it could send the SIGTERM.
        $this->assertSame(self::TERM, self::engine()->dispatchStop->next(100.0, null, 9000.0, false));
    }

    private static function engine(): CloudEngine
    {
        return new CloudEngine(static fn (): ProcessManager => new TestableProcessManager());
    }
}
