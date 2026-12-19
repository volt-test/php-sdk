<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\ProgressStream;

/**
 * The stop state the SDK reads from the engine's events: started, aborting and completed.
 */
class ProgressStreamTest extends TestCase
{
    public function testEventsSetTheStopState(): void
    {
        $stream = new ProgressStream();
        $stream->write('{"event":"started","time":"2026-12-19T10:00:00Z"}' . "\n");
        $this->assertSame([true, false, false], self::state($stream));

        $stream->write('{"event":"aborting","reason":"threshold"}' . "\n" . '{"event":"aborting","reason":"signal"}' . "\n");
        $this->assertSame([true, true, false], self::state($stream));
        $this->assertSame('threshold', $stream->abortReason());

        $stream->write('{"event":"completed"}' . "\n");
        $this->assertSame([true, true, true], self::state($stream));
    }

    #[DataProvider('eventsThatAreNotStrings')]
    public function testEventThatIsNotAStringIsIgnored(string $value): void
    {
        $stream = new ProgressStream();

        $stream->write('{"event":' . $value . ',"reason":"signal"}' . "\n");

        $this->assertSame([false, false, false], self::state($stream));
        $this->assertNull($stream->abortReason());
        $this->assertSame('', $stream->errorText());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function eventsThatAreNotStrings(): array
    {
        return ['true' => ['true'], 'zero' => ['0'], 'null' => ['null'], 'array' => ['["started"]']];
    }

    /**
     * @return array{bool, bool, bool}
     */
    private static function state(ProgressStream $stream): array
    {
        return [$stream->started(), $stream->aborting(), $stream->completed()];
    }
}
