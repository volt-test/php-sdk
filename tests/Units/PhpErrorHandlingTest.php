<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The SDK leaves PHP's error handling to the app. Each test runs a script in its own PHP process,
 * because PHPUnit installs an error handler of its own.
 */
class PhpErrorHandlingTest extends TestCase
{
    /**
     * @param string $handlers PHP code for the error and the exception handler
     * @param string $code PHP code that calls the SDK
     */
    #[DataProvider('handlers')]
    public function testTheHandlersStayTheSame(string $handlers, string $code): void
    {
        $script = self::script(<<<PHP
            \$handlers = {$handlers};
            set_error_handler(\$handlers[0]);
            set_exception_handler(\$handlers[1]);
            \$before = PhpHandlers::current() === \$handlers;
            {$code};
            echo json_encode(['before' => \$before, 'after' => PhpHandlers::current() === \$handlers]);
            PHP);

        $this->assertSame('{"before":true,"after":true}', $script->getOutput());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function handlers(): array
    {
        $handlers = [
            "the app's own" => '[static fn (): bool => false, static function (\Throwable $e): void {}]',
            'none' => '[null, null]',
        ];
        $calls = [
            'create()' => "VoltTest::create('Shop')",
            'fromJson()' => <<<'PHP'
                VoltTest::fromJson('{"schema_version":"2.0","name":"Shop","virtual_users":1,"scenarios":[]}')
                PHP,
            'cloud()' => <<<'PHP'
                $test = VoltTest::create('Shop');
                $test->scenario('Buyer')->step('Home')->get('https://example.com/');
                $test->cloud('vt_test')
                PHP,
        ];

        $cases = [];
        foreach ($handlers as $whose => $handler) {
            foreach ($calls as $name => $code) {
                $cases["{$name}, handlers: {$whose}"] = [$handler, $code];
            }
        }

        return $cases;
    }

    public function testUncaughtExceptionIsPrintedOnce(): void
    {
        $script = self::script(<<<'PHP'
            VoltTest::create('Shop')->scenario('');
            PHP);

        $output = $script->getOutput();
        $this->assertSame(255, $script->getExitCode(), $output);
        $this->assertSame(1, substr_count($output, 'Fatal error: '), $output);
        $this->assertSame(1, substr_count($output, 'Uncaught '), $output);
        $this->assertStringContainsString('Uncaught VoltTest\Exceptions\ConfigException: ', $output);
    }

    public function testWarningDoesNotStopTheScript(): void
    {
        $script = self::script(<<<'PHP'
            VoltTest::create('Shop');
            file_get_contents('no-such-file');
            echo 'The script goes on';
            PHP);

        $output = $script->getOutput();
        // PHP 8.6 leaves the file name out of the brackets.
        $this->assertMatchesRegularExpression('/^Warning: file_get_contents\(.*\): Failed to open stream/m', $output);
        $this->assertStringEndsWith('The script goes on', $output);
        $this->assertSame(0, $script->getExitCode(), $output);
    }

    /**
     * Runs the code with settings that print each error once, to stdout, whatever php.ini says.
     * Deprecations are left out: a newer PHP can report some in the vendor packages.
     */
    private static function script(string $code): Process
    {
        $levels = E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED;
        $process = new Process([PHP_BINARY, '-d', 'display_errors=1', '-d', 'log_errors=0', '-d', 'error_reporting=' . $levels]);
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $process->setInput("<?php\nuse Tests\\Support\\PhpHandlers;\nuse VoltTest\\VoltTest;\nrequire {$autoload};\n{$code}\n");
        $process->run();

        return $process;
    }
}
