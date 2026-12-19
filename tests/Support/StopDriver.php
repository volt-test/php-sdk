<?php

namespace Tests\Support;

use PHPUnit\Framework\Assert;
use Symfony\Component\Process\Process;

/**
 * Runs tests/fixtures/stop-driver.php in its own process group, signals it as a terminal or a
 * process manager would, and reads what happened. cleanUp() kills whatever is left.
 */
final class StopDriver
{
    private const DRIVER = __DIR__ . '/../fixtures/stop-driver.php';

    private string $dir;

    private ?Process $process = null;

    private ?int $pgid = null;

    private ?float $signalledAt = null;

    /** @var list<string> */
    private array $slowMarks = [];

    public function __construct()
    {
        $dir = sys_get_temp_dir() . '/vt-stop-' . bin2hex(random_bytes(6));
        if (! mkdir($dir)) {
            throw new \RuntimeException('Could not create ' . $dir);
        }
        $this->dir = $dir;
    }

    public function file(string $name): string
    {
        return $this->dir . '/' . $name;
    }

    /**
     * A name for the local server's /slow route, and the file that route touches.
     *
     * @return array{0: string, 1: string}
     */
    public function slowMark(): array
    {
        $name = 'm' . bin2hex(random_bytes(6));
        $this->slowMarks[] = $file = sys_get_temp_dir() . '/volt-test-slow-' . $name;

        return [$name, $file];
    }

    /**
     * Starts the driver and waits until it leads its own process group.
     *
     * @param array<string, mixed> $config
     * @param list<string> $phpOptions e.g. ['-d', 'disable_functions=...']
     */
    public function start(array $config, array $phpOptions = []): void
    {
        $config += [
            'ready_file' => $this->file('ready'),
            'report_file' => $this->file('report'),
            'pid_file' => $this->file('engine-pid'),
        ];
        if (($config['engine'] ?? 'fake') === 'fake') {
            $fake = is_array($config['fake'] ?? null) ? $config['fake'] : [];
            $config['fake'] = $fake + ['pid_file' => $this->file('engine-pid'), 'signal_file' => $this->file('engine-signals')];
        }

        $this->process = new Process([
            PHP_BINARY,
            ...$phpOptions,
            self::DRIVER,
            dirname(__DIR__, 2) . '/vendor/autoload.php',
            base64_encode((string) json_encode($config)),
        ]);
        $this->process->setTimeout(null);
        $this->process->start();

        $this->waitForFile($this->file('ready'), 10);
        $this->pgid = (int) file_get_contents($this->file('ready'));
        Assert::assertSame($this->process->getPid(), $this->pgid, 'The driver is not the process it was started as');
        Assert::assertSame($this->pgid, posix_getpgid($this->pgid), 'The driver does not lead its own process group');
    }

    /**
     * The engine's pid, once it started (the fake writes it after installing its handlers).
     */
    public function enginePid(float $timeout = 10): int
    {
        $this->waitForFile($this->file('engine-pid'), $timeout);

        return (int) file_get_contents($this->file('engine-pid'));
    }

    /**
     * A terminal's Ctrl-C or kill: the signal goes to the driver and the engine.
     */
    public function signalGroup(int $signal): void
    {
        $this->signalledAt = microtime(true);
        Assert::assertTrue(posix_kill(-$this->pgid(), $signal), 'Could not signal the process group');
    }

    /**
     * A process manager stopping PHP: the signal goes to the driver only.
     */
    public function signalPhp(int $signal): void
    {
        $this->signalledAt = microtime(true);
        Assert::assertTrue(posix_kill($this->pgid(), $signal), 'Could not signal the driver');
    }

    public function signalledAt(): float
    {
        Assert::assertNotNull($this->signalledAt, 'No signal was sent');

        return $this->signalledAt;
    }

    /**
     * Waits for the driver to end and returns it.
     */
    public function wait(float $timeout = 60): Process
    {
        $process = $this->process;
        Assert::assertNotNull($process, 'The driver was not started');
        $deadline = microtime(true) + $timeout;
        while ($process->isRunning()) {
            if (microtime(true) > $deadline) {
                Assert::fail('The driver did not end within ' . $timeout . ' s: ' . $process->getErrorOutput());
            }
            usleep(10000);
        }

        return $process;
    }

    /**
     * The driver's report, or null when it ended without writing one.
     *
     * @return array<string, mixed>|null
     */
    public function report(): ?array
    {
        $file = $this->file('report');
        if (! is_file($file)) {
            return null;
        }
        $report = json_decode((string) file_get_contents($file), true);
        Assert::assertIsArray($report);

        /** @var array<string, mixed> $report */
        return $report;
    }

    /**
     * The signals the SDK sent, as [signal, unix time].
     *
     * @return list<array{int, float}>
     */
    public function sends(): array
    {
        $sends = $this->report()['sends'] ?? null;
        Assert::assertIsArray($sends, 'The driver wrote no report');
        $list = [];
        foreach ($sends as $send) {
            Assert::assertIsArray($send);
            Assert::assertIsInt($send[0] ?? null);
            Assert::assertTrue(is_float($send[1] ?? null) || is_int($send[1] ?? null));
            $list[] = [$send[0], (float) $send[1]];
        }

        return $list;
    }

    /**
     * The signals the fake engine received, as [signal, unix time].
     *
     * @return list<array{int, float}>
     */
    public function engineSignals(): array
    {
        $file = $this->file('engine-signals');
        $signals = [];
        foreach (is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $line) {
            [$signal, $time] = explode(' ', $line) + ['', ''];
            $signals[] = [(int) $signal, (float) $time];
        }

        return $signals;
    }

    public static function isAlive(int $pid): bool
    {
        return $pid > 0 && posix_kill($pid, 0);
    }

    /**
     * Waits until $pid is gone; false when it still runs after $timeout.
     */
    public static function waitGone(int $pid, float $timeout = 5): bool
    {
        $deadline = microtime(true) + $timeout;
        while (self::isAlive($pid)) {
            if (microtime(true) > $deadline) {
                return false;
            }
            usleep(10000);
        }

        return true;
    }

    /**
     * Waits until $file exists, and holds something unless it is a mark that is only touched.
     */
    public function waitForFile(string $file, float $timeout, bool $mark = false): void
    {
        $deadline = microtime(true) + $timeout;
        while (true) {
            clearstatcache(true, $file);
            if (is_file($file) && ($mark || filesize($file) > 0)) {
                return;
            }
            if (microtime(true) > $deadline) {
                $error = $this->process?->getErrorOutput() ?? '';
                Assert::fail(sprintf('%s did not appear within %s s%s', basename($file), $timeout, $error !== '' ? ': ' . $error : ''));
            }
            usleep(5000);
        }
    }

    /**
     * Kills the driver's process group and the engine if they still run, and removes the files.
     */
    public function cleanUp(): void
    {
        if ($this->pgid !== null) {
            @posix_kill(-$this->pgid, SIGKILL);
        }
        $pidFile = $this->file('engine-pid');
        if (is_file($pidFile)) {
            $pid = (int) file_get_contents($pidFile);
            if (self::isAlive($pid)) {
                posix_kill($pid, SIGKILL);
            }
            self::waitGone($pid);
        }
        if ($this->process !== null && $this->process->isRunning()) {
            $this->process->stop(0);
        }
        foreach ((array) glob($this->dir . '/*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }
        @rmdir($this->dir);
        foreach ($this->slowMarks as $file) {
            @unlink($file);
        }
    }

    private function pgid(): int
    {
        Assert::assertNotNull($this->pgid, 'The driver was not started');

        return $this->pgid;
    }
}
