<?php

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\LiveRun;
use Tests\Support\LocalServer;
use Tests\Support\Terminal;

/**
 * The line of a running test in a real terminal: each test gives a PHP process one. CI runs this group
 * once more without skips, on Linux and macOS.
 */
#[Group('terminal')]
class LiveLineTerminalTest extends TestCase
{
    // A load of 3 s that says something after a second.
    private const RUN = <<<'PHP'
        $test = LiveRun::test(3, [
            ['sleep_ms' => 500],
            ['stderr' => LiveRun::window(5, 48, 2)],
            ['sleep_ms' => 1100],
        ]);
        PHP;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        if (! Process::isPtySupported()) {
            $this->markTestSkipped('This PHP can\'t give a process a terminal');
        }
        $this->dir = sys_get_temp_dir() . '/volt-test-terminal-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            array_map(unlink(...), glob($this->dir . '/*') ?: []);
            rmdir($this->dir);
        }
        parent::tearDown();
    }

    public function testTheLineChangesAndTheResultTakesItsPlace(): void
    {
        [$output, $exitCode] = Terminal::run($this->script(self::RUN . '$test->run();'));

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame([
            'Checkout: starting',
            'Checkout: 0s of 3s',
            'Checkout: 0s of 3s, 5 users, 48 requests per second, 2 failed',
            'Checkout: 1s of 3s, 5 users, 48 requests per second, 2 failed',
        ], Terminal::lines($output));
        $this->assertSame(self::text(), Terminal::screen($output));
    }

    public function testOnlyStdoutInAFile(): void
    {
        $file = $this->dir . '/result.txt';
        [$output] = Terminal::run($this->script(self::RUN . '$test->run();'), stdout: $file);

        $this->assertSame(self::text(), file_get_contents($file));
        $this->assertContains('Checkout: 1s of 3s, 5 users, 48 requests per second, 2 failed', Terminal::lines($output));
        $this->assertSame('', Terminal::screen($output));
    }

    public function testTheLineIsGoneBeforeAnException(): void
    {
        $code = 'try { LiveRun::test(3, [["sleep_ms" => 600], ["stderr" => "Error: no\n"]], 2)->run(); } catch (Exception $e) { echo $e->getMessage(); }';
        [$output] = Terminal::run($this->script($code));

        $this->assertContains('Checkout: 0s of 3s', Terminal::lines($output));
        $this->assertSame('The engine could not run the test: Error: no', Terminal::screen($output));
    }

    public function testTheLineIsGoneWhenThereIsNoEngine(): void
    {
        $code = 'try { VoltTest\VoltTest::create("Checkout")->engine(VoltTest\Engine::at($dir . "/none"))->run(); } catch (Exception $e) { echo "no engine"; }';
        [$output] = Terminal::run($this->script(str_replace('->engine', '->target("http://127.0.0.1:9")->engine', $code)));

        $this->assertSame('no engine', Terminal::screen($output));
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function environments(): array
    {
        return [
            'NO_COLOR' => [['NO_COLOR' => '1'], true],
            'CI' => [['CI' => 'true'], false],
            'a dumb terminal' => [['TERM' => 'dumb'], false],
        ];
    }

    /**
     * @param array<string, string> $env
     */
    #[DataProvider('environments')]
    public function testWhereTheLineMoves(array $env, bool $moves): void
    {
        $code = 'LiveRun::test(60, [["sleep_ms" => 600]])->run();';
        [$output] = Terminal::run($this->script($code), $env);

        $this->assertSame($moves ? ['Checkout: starting', 'Checkout: 0s of 1m'] : [], Terminal::lines($output));
        $this->assertSame(($moves ? '' : "Checkout: 0s of 1m\n") . self::text(), Terminal::screen($output));
        if (! $moves) {
            $this->assertStringNotContainsString("\e[K", $output);
        }
    }

    public function testPrintResultFalseWritesNothing(): void
    {
        [$output] = Terminal::run($this->script(self::RUN . '$test->run(printResult: false);'));

        $this->assertSame('', $output);
    }

    public function testOnProgressTurnsTheLineOff(): void
    {
        [$output] = Terminal::run($this->script(self::RUN . '$test->run(fn () => null);'));

        $this->assertSame([], Terminal::lines($output));
        $this->assertSame(self::text(), Terminal::screen($output));
    }

    /**
     * @return array<string, array{string, string, string}> the run, its last line before the signal and after it
     */
    public static function stoppedRuns(): array
    {
        return [
            'on this machine' => ['LiveRun::test(30, [["wait_signal_ms" => 20000]], signals: $dir)->run()', '1s of 30s', 'stopping'],
            'in the cloud' => [
                'LiveRun::cloud([["stderr" => LiveRun::log("run 7f3c2a9e is provisioning")], ["stderr" => LiveRun::log("run 7f3c2a9e is running")], ["wait_signal_ms" => 20000]], signals: $dir)->wait()',
                'running in the cloud, 1s',
                'stopping the cloud run',
            ],
        ];
    }

    #[DataProvider('stoppedRuns')]
    public function testAStopSignal(string $run, string $before, string $after): void
    {
        if (! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Needs ext-pcntl and ext-posix');
        }
        $sent = false;
        $code = "try { {$run}; } catch (VoltTest\\Exceptions\\RunStoppedException) { echo 'stopped'; }";
        [$output, $exitCode] = Terminal::run($this->script($code), watch: static function (string $output, int $pid) use (&$sent, $before): void {
            if (! $sent && str_contains($output, $before)) {
                $sent = posix_kill($pid, SIGINT);
            }
        });

        $this->assertSame(0, $exitCode, $output);
        $this->assertSame(["Checkout: {$before}", "Checkout: {$after}"], array_slice(Terminal::lines($output), -2));
        $this->assertMatchesRegularExpression('~\A\nCheckout: Passed\n(?:  .+\n)+\nstopped\z~', Terminal::screen($output));
    }

    public function testACloudRun(): void
    {
        [$output] = Terminal::run($this->script(<<<'PHP'
            LiveRun::cloud([
                ['sleep_ms' => 300],
                ['stderr' => LiveRun::log('run 7f3c2a9e is provisioning')],
                ['sleep_ms' => 600],
                ['stderr' => LiveRun::log('run 7f3c2a9e is running')],
                ['sleep_ms' => 1500],
                ['stderr' => LiveRun::log('run 7f3c2a9e is completed')],
                ['sleep_ms' => 600],
            ])->wait();
            PHP));

        $this->assertSame([
            'Checkout: waiting for the cloud',
            'Checkout: servers are starting',
            'Checkout: running in the cloud',
            'Checkout: running in the cloud, 1s',
            'Checkout: the run has ended, reading the results',
        ], Terminal::lines($output));
        $this->assertStringStartsWith("\nCheckout: Passed\n  Errors", Terminal::screen($output));
    }

    public function testTheLineIsGoneBeforeTheExceptionOfACloudRun(): void
    {
        [$output] = Terminal::run($this->script(<<<'PHP'
            try {
                LiveRun::cloud([['stderr' => LiveRun::log('run 7f3c2a9e is running')], ['sleep_ms' => 600]], 'error-wait-timeout.json', 2)->wait();
            } catch (VoltTest\Exceptions\CloudTimeoutException) {
                echo 'timeout';
            }
            PHP));

        $this->assertContains('Checkout: running in the cloud', Terminal::lines($output));
        $this->assertSame('timeout', Terminal::screen($output));
    }

    public function testAFullTerminalDoesNotHoldUpTheRun(): void
    {
        $script = $this->script(<<<'PHP'
            LiveRun::fillStderr();
            $started = microtime(true);
            $passed = LiveRun::test(60, [['sleep_ms' => 1500]])->run()->passed();
            file_put_contents($report, json_encode([$passed, microtime(true) - $started < 6]));
            PHP);
        $process = proc_open($script, [['pipe', 'r'], ['file', $this->dir . '/stdout', 'w'], ['pty']], $pipes, null, ['TERM' => 'xterm', 'PATH' => (string) getenv('PATH')]);
        $this->assertIsResource($process);

        try {
            $report = $this->dir . '/report';
            $deadline = microtime(true) + 12;
            while (! is_file($report) && microtime(true) < $deadline) {
                usleep(20000);
                clearstatcache(true, $report);
            }
            $this->assertFileExists($report, 'The run did not end');
            usleep(100000);
            $this->assertSame([true, true], json_decode((string) file_get_contents($report), true));
            $this->assertSame(self::text(), file_get_contents($this->dir . '/stdout'));
        } finally {
            proc_terminate($process, 9);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    /**
     * The engine Composer installed, as a script of a user.
     */
    public function testARealRun(): void
    {
        $engine = dirname(__DIR__) . '/vendor/bin/volt-test';
        $this->assertFileExists($engine, 'Run composer install to download the engine');
        $server = new LocalServer();
        $server->start();

        try {
            [$output, $exitCode] = Terminal::run([PHP_BINARY, __DIR__ . '/fixtures/two-runs.php', dirname(__DIR__) . '/vendor/autoload.php', $engine, $server->url() . '/']);
        } finally {
            $server->stop();
        }

        $this->assertSame(0, $exitCode, $output);
        $this->assertContains('Shop: 0s of 1s', Terminal::lines($output));
        $this->assertMatchesRegularExpression('~\A\nShop: Passed\n(?:  .+\n){3}\n\nShop: Failed\n(?:  .+\n){4}\n\z~', Terminal::screen($output));
    }

    // --- helpers ---

    /**
     * @return list<string> the command that runs the code, which has $dir, and $report for what it wants to tell
     */
    private function script(string $code): array
    {
        $script = $this->dir . '/script.php';
        file_put_contents($script, sprintf(
            "<?php\nuse Tests\\Support\\LiveRun;\nrequire %s;\n\$dir = %s;\n\$report = \$dir . '/report';\n%s\n",
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export($this->dir, true),
            $code
        ));

        return [PHP_BINARY, $script];
    }

    private static function text(): string
    {
        return "\n" . file_get_contents(LiveRun::TEXT) . "\n";
    }
}
