<?php

namespace Tests\Units\Result;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Result\LiveLine;
use VoltTest\Result\LiveText;
use VoltTest\Result\ResultPrinter;

/**
 * When the line of a running test is written, and how. LiveLineOutputTest and LiveLineTerminalTest
 * have the same for real runs.
 */
class LiveLineTest extends TestCase
{
    private float $now = 100.0;

    private bool $mistake = false;

    // --- a terminal ---

    public function testATerminalGetsOneLineThatChanges(): void
    {
        [$live, $stream] = $this->line(terminal: true);

        $live->tick();
        $this->start($live, 300);
        $this->later($live, 0.2);
        $this->later($live, 65.0);

        $this->assertSame(
            self::frame('Checkout: starting') . self::frame('Checkout: 0s of 5m') . self::frame('Checkout: 1m 05s of 5m'),
            self::written($stream)
        );
    }

    public function testALineThatSaysTheSameIsNotWrittenAgain(): void
    {
        [$live, $stream] = $this->line(terminal: true);
        for ($i = 0; $i < 10; $i++) {
            $this->later($live, 0.2);
        }

        $this->assertSame(self::frame('Checkout: starting'), self::written($stream));
    }

    public function testItLooksTenTimesASecond(): void
    {
        [$live, $stream] = $this->line(terminal: true);
        $live->tick();
        $this->start($live, 300);

        $this->later($live, 0.05);
        $this->assertSame(self::frame('Checkout: starting'), self::written($stream));
        $this->later($live, 0.06);
        $this->assertSame(self::frame('Checkout: starting') . self::frame('Checkout: 0s of 5m'), self::written($stream));
    }

    public function testClearLeavesNothingBehind(): void
    {
        [$live, $stream] = $this->line(terminal: true);
        $live->clear();
        $this->assertSame('', self::written($stream));

        $live->tick();
        $live->clear();
        $live->clear();
        $this->assertSame(self::frame('Checkout: starting') . "\r\e[K", self::written($stream));
    }

    public function testAStopSignalShowsAtOnce(): void
    {
        [$live, $stream] = $this->line(terminal: true);
        $this->start($live, 300);
        $this->later($live, 2.0, stopping: true);

        $this->assertSame(self::frame('Checkout: stopping'), self::written($stream));
    }

    public function testTheDownloadInATerminal(): void
    {
        [$live, $stream] = $this->line(terminal: true);
        $live->tick();
        foreach ([[0, 0], [0, 154], [0, 14_400_000], [300_000, 14_400_000], [3_600_000, 14_400_000], [14_400_000, 14_400_000]] as [$done, $total]) {
            $live->download('v9.9.9', 'linux-amd64', $done, $total);
        }
        $this->later($live, 1.0);

        $this->assertSame(
            self::frame('Checkout: starting')
            . self::frame('Downloading the VoltTest engine v9.9.9')
            . self::frame('Downloading the VoltTest engine v9.9.9, 0 of 14 MB')
            . self::frame('Downloading the VoltTest engine v9.9.9, 4 of 14 MB')
            . self::frame('Downloading the VoltTest engine v9.9.9, 14 of 14 MB')
            . self::frame('Checkout: starting'),
            self::written($stream)
        );
    }

    /**
     * @return array<string, array{bool, string, string, bool, bool}>
     */
    public static function terminals(): array
    {
        return [
            'a terminal' => [true, 'xterm-256color', '', true, true],
            'no TERM, as on Windows' => [true, '', '', true, true],
            'a file or a pipe' => [false, 'xterm', '', true, false],
            'TERM=dumb' => [true, 'dumb', '', true, false],
            'no codes, as on an old Windows' => [true, '', '', false, false],
            'CI=true' => [true, 'xterm', 'true', true, false],
            'CI=1' => [true, 'xterm', '1', true, false],
            'CI=false' => [true, 'xterm', 'false', true, true],
            'CI=0' => [true, 'xterm', '0', true, true],
        ];
    }

    #[DataProvider('terminals')]
    public function testWhenTheLineMoves(bool $terminal, string $term, string $ci, bool $codes, bool $moves): void
    {
        $this->assertSame($moves, LiveLine::moves($terminal, $term, $ci, $codes));
    }

    // --- a file or a pipe ---

    public function testALogGetsALineAtTheStartAndOneEachMinute(): void
    {
        [$live, $stream] = $this->line(terminal: false);
        $live->tick();
        $this->start($live, 300);
        for ($i = 0; $i < 750; $i++) {
            $this->later($live, 0.2);
        }
        $live->clear();

        $this->assertSame("Checkout: 0s of 5m\nCheckout: 1m of 5m\nCheckout: 2m of 5m\n", self::written($stream));
    }

    public function testALogGetsNothingFromAShortTest(): void
    {
        [$live, $stream] = $this->line(terminal: false);
        $live->tick();
        $this->start($live, 29);
        for ($i = 0; $i < 299; $i++) {
            $this->later($live, 0.2);
        }
        $this->assertSame('', self::written($stream));

        $this->later($live, 0.4);
        $this->assertSame("Checkout: running for 1m\n", self::written($stream), 'a test that takes longer than planned');
    }

    public function testTheLogOfACloudRunHasTheLinkOnce(): void
    {
        [$live, $stream] = $this->line(terminal: false, cloud: true, link: "https://volt-test.com/runs/7f3c\n::error::");
        $live->tick();
        $live->event('log', (object) ['message' => 'run 7f3c is provisioning']);
        $this->later($live, 1.0);
        $this->later($live, 60.0);

        $this->assertSame(
            "Checkout: servers are starting, 1s, see https://volt-test.com/runs/7f3c ::error::\nCheckout: servers are starting, 1m 01s\n",
            self::written($stream)
        );
    }

    public function testTheDownloadInALogIsOneLine(): void
    {
        [$live, $stream] = $this->line(terminal: false);
        $live->tick();
        foreach ([0, 4_000_000, 14_400_000] as $done) {
            $live->download('v9.9.9', 'linux-amd64', $done, 14_400_000);
            $this->now += 50;
        }
        $live->tick();
        $this->assertSame("Downloading the VoltTest engine v9.9.9 for linux-amd64\n", self::written($stream));

        $this->start($live, 300);
        $this->later($live, 0.2);
        $this->assertSame("Downloading the VoltTest engine v9.9.9 for linux-amd64\nCheckout: 0s of 5m\n", self::written($stream));
    }

    // --- a stderr that can't be written to ---

    public function testAFullPipeIsSkippedAndTriedAgain(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows can\'t tell whether a pipe is full');
        }
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        $this->assertIsArray($pair);
        [$reader, $writer] = $pair;
        stream_set_blocking($writer, false);
        while (fwrite($writer, str_repeat('x', 1000)) > 0) {
        }
        stream_set_blocking($writer, true);
        $live = $this->on($writer, terminal: true);

        $before = hrtime(true);
        for ($i = 0; $i < 20; $i++) {
            $this->later($live, 1.0);
        }
        $live->clear();
        $this->assertLessThan(1.0, (hrtime(true) - $before) / 1e9);

        stream_set_blocking($reader, false);
        while ((string) fread($reader, 65536) !== '') {
        }
        $this->later($live, 1.0);
        $this->assertSame(self::frame('Checkout: starting'), fread($reader, 1000));
    }

    public function testAClosedStreamIsNoProblem(): void
    {
        [$live, $stream] = $this->line(terminal: true);
        $live->tick();
        fclose($stream);

        $this->start($live, 300);
        $this->later($live, 1.0);
        $live->download('v9.9.9', 'linux-amd64', 0, 0);
        $live->clear();
        $this->addToAssertionCount(1);
    }

    public function testAnErrorHandlerThatThrowsIsNotCalled(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'vt-live-');
        $this->assertIsString($file);
        $stream = fopen($file, 'r');
        $this->assertIsResource($stream);
        $live = $this->on($stream, terminal: true);
        set_error_handler(static fn (int $level, string $message): never => throw new \ErrorException($message));

        try {
            $live->tick();
            $live->event('window', (object) ['failed_requests' => [], 'active_virtual_users' => new \stdClass()]);
            $live->download('v9.9.9', 'linux-amd64', 0, 0);
            $live->clear();
        } finally {
            restore_error_handler();
            fclose($stream);
            unlink($file);
        }
        $this->addToAssertionCount(1);
    }

    // --- its own errors ---

    /**
     * @return array<string, array{bool, \Closure(LiveLine): void, string}>
     */
    public static function mistakes(): array
    {
        $cleared = self::frame('Checkout: starting') . "\r\e[K";

        return [
            'in tick()' => [true, static fn (LiveLine $live) => $live->tick(), $cleared],
            'in event()' => [true, static fn (LiveLine $live) => $live->event('started', new \stdClass()), $cleared],
            'in download()' => [false, static fn (LiveLine $live) => $live->download('v9.9.9', 'linux-amd64', 0, 0), "Downloading the VoltTest engine v9.9.9 for linux-amd64\n"],
        ];
    }

    /**
     * @param \Closure(LiveLine): void $call
     */
    #[DataProvider('mistakes')]
    public function testItsOwnErrorTurnsTheLineOff(bool $terminal, \Closure $call, string $written): void
    {
        [$live, $stream] = $this->line($terminal);
        $live->tick();
        $this->mistake = true;
        $call($live);

        $this->mistake = false;
        $this->start($live, 300);
        $this->later($live, 90.0);
        $live->download('v9.9.9', 'linux-amd64', 0, 0);
        $live->clear();

        $this->assertSame($written, self::written($stream));
    }

    /**
     * As an app's signal handler throws to end a run that takes too long: PHP can call it here.
     */
    public function testAnExceptionOfTheAppIsNotKept(): void
    {
        $live = new LiveLine(new LiveText('Checkout', false, 0.0), self::stream(), true, null, static fn (): float => throw new \RuntimeException('The time limit of the app'));

        $this->expectExceptionMessage('The time limit of the app');
        $live->tick();
    }

    public function testEveryWriteFitsIntoAPipeThatHasRoomForOne(): void
    {
        $name = str_repeat("\u{1F6D2}", 200);
        foreach ([true, false] as $terminal) {
            $stream = self::stream();
            $live = new LiveLine(new LiveText($name, true, $this->now), $stream, $terminal, 'https://volt-test.com/runs/' . str_repeat('x', 5000), fn (): float => $this->now);
            $live->event('log', (object) ['message' => 'run 7f3c is provisioning']);
            $live->tick();

            $written = self::written($stream);
            $this->assertStringContainsString('...: servers are starting', $written);
            // POSIX lets a pipe be ready for a write with room for only this many bytes, and macOS does.
            $this->assertLessThanOrEqual(512, strlen($written));
        }
    }

    // --- where there is no line ---

    public function testUnderPhpunitThereIsNoLine(): void
    {
        $muted = ResultPrinter::$muted;
        ResultPrinter::$muted = false;

        try {
            $this->assertNull(LiveLine::open('Checkout'));
        } finally {
            ResultPrinter::$muted = $muted;
        }
    }

    // --- helpers ---

    /**
     * @return array{LiveLine, resource} the line and what it writes to
     */
    private function line(bool $terminal, bool $cloud = false, ?string $link = null): array
    {
        $stream = self::stream();

        return [$this->on($stream, $terminal, $cloud, $link), $stream];
    }

    /**
     * @param resource $stream
     */
    private function on($stream, bool $terminal, bool $cloud = false, ?string $link = null): LiveLine
    {
        return new LiveLine(new LiveText('Checkout', $cloud, $this->now), $stream, $terminal, $link, $this->clock(...));
    }

    private function clock(): float
    {
        return $this->mistake ? throw new \TypeError('A mistake in the line') : $this->now;
    }

    private function start(LiveLine $live, int $seconds): void
    {
        $live->event('started', (object) ['load' => (object) ['duration_ms' => $seconds * 1000]]);
    }

    private function later(LiveLine $live, float $seconds, bool $stopping = false): void
    {
        // Rounded, so that five times 0.2 is 1.
        $this->now = round($this->now + $seconds, 3);
        $live->tick($stopping);
    }

    private static function frame(string $text): string
    {
        return "\r\e[?7l" . $text . "\e[K\e[?7h";
    }

    /**
     * @return resource
     */
    private static function stream()
    {
        $stream = tmpfile();
        self::assertIsResource($stream);

        return $stream;
    }

    /**
     * @param resource $stream
     */
    private static function written($stream): string
    {
        return (string) stream_get_contents($stream, -1, 0);
    }
}
