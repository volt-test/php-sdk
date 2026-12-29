<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\ShutdownStop;

/**
 * The parts of the stop at PHP's shutdown that need no signals, so they also run on Windows.
 * tests/ShutdownTest.php has the rest.
 */
class ShutdownStopTest extends TestCase
{
    private const WINDOW = '{"event":"window","window_start":"2026-12-19T10:00:00Z","window_end":"2026-12-19T10:00:01Z",'
        . '"active_virtual_users":1,"total_requests":1,"failed_requests":0,"requests_per_second":1,"error_rate":0}' . "\n";

    /**
     * @return array<string, array{int, class-string<\Throwable>|null, bool}>
     */
    public static function endsOfARun(): array
    {
        return [
            'a result' => [0, null, false],
            'a stopped run' => [130, RunStoppedException::class, false],
            'an exception from onProgress' => [0, \DomainException::class, true],
        ];
    }

    /**
     * A kept process would hold the values of env for as long as PHP runs.
     *
     * @param class-string<\Throwable>|null $exception
     */
    #[DataProvider('endsOfARun')]
    public function testARunIsKnownOnlyWhileItsEngineRuns(int $exitCode, ?string $exception, bool $throw): void
    {
        $manager = new TestableProcessManager();
        $manager->setMockSteps([['stderr' => self::WINDOW], ['sleep_ms' => $throw ? 5000 : 100], ['stdout' => TestableProcessManager::PASSED_DOCUMENT . "\n"]]);
        $manager->setMockExitCode($exitCode);
        $during = null;
        $thrown = null;

        try {
            $manager->execute([], static function () use (&$during, $throw): void {
                $during = self::known();
                if ($throw) {
                    throw new \DomainException();
                }
            });
        } catch (\Throwable $e) {
            $thrown = $e::class;
        }

        $this->assertSame($exception, $thrown);
        $this->assertSame([1, true], $during);
        $this->assertSame([0, false], self::known());
    }

    public function testTheMemoryStaysReservedWhileAnotherEngineIsKnown(): void
    {
        $first = new Process([PHP_BINARY]);
        $second = new Process([PHP_BINARY]);

        try {
            ShutdownStop::arm($first, 1.0);
            ShutdownStop::arm($second, 1.0);
            ShutdownStop::disarm($first);

            $this->assertSame([1, true], self::known());
        } finally {
            ShutdownStop::disarm($first);
            ShutdownStop::disarm($second);
        }
        $this->assertSame([0, false], self::known());
    }

    /**
     * Running out of memory, because an error that is an exception, such as a call of an unknown
     * function, still runs the finally blocks.
     */
    public function testAFatalErrorInOnProgressStopsTheEngine(): void
    {
        $dir = sys_get_temp_dir() . '/volt-test-shutdown-' . bin2hex(random_bytes(6));
        mkdir($dir);
        $survived = $dir . '/survived';
        file_put_contents($dir . '/script.php', sprintf(
            <<<'PHP'
                <?php
                require %s;
                $manager = new Tests\Support\TestableProcessManager();
                $manager->setMockSteps([['stderr' => %s], ['sleep_ms' => 3000], ['touch' => %s]]);
                $manager->execute([], static function (): void {
                    ini_set('memory_limit', (string) (memory_get_usage() + 4 * 1024 * 1024));
                    echo strlen(str_repeat('x', 64 * 1024 * 1024));
                });
                PHP,
            var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true),
            var_export(self::WINDOW, true),
            var_export($survived, true)
        ));

        try {
            $process = new Process([PHP_BINARY, '-d', 'display_errors=1', $dir . '/script.php']);
            $process->run();
            $this->assertSame(255, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
            $this->assertStringContainsString('Allowed memory size', $process->getOutput());

            // Longer than the engine would still run.
            usleep(3_500_000);
            $this->assertFileDoesNotExist($survived, 'The engine ran on after PHP had ended');
        } finally {
            array_map(unlink(...), glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    /**
     * @return array{int, bool} how many engines ShutdownStop holds, and whether it keeps memory free
     */
    private static function known(): array
    {
        $engines = (new \ReflectionProperty(ShutdownStop::class, 'engines'))->getValue();
        $reserve = (new \ReflectionProperty(ShutdownStop::class, 'reserve'))->getValue();

        return [is_array($engines) ? count($engines) : -1, $reserve !== ''];
    }
}
