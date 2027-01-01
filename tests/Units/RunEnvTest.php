<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\InvalidArgumentException as ProcessInvalidArgumentException;
use Symfony\Component\Process\Exception\RuntimeException as ProcessRuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\ChecksTraces;
use Tests\Support\SavedEnv;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\VoltTest;

/**
 * run(env: ...): what the engine process gets, and where the values must not show.
 */
class RunEnvTest extends TestCase
{
    use ChecksTraces;

    private const TOKEN = 'VOLT_TEST_ENV_TOKEN';

    private const OTHER = 'VOLT_TEST_ENV_OTHER';

    private const SECRET = 'SENTINELENV';

    private const WINDOW = '{"event":"window","time":"2026-12-19T14:29:19Z","window_start":"2026-12-19T14:29:18Z",'
        . '"window_end":"2026-12-19T14:29:19Z","phase":"load","active_virtual_users":2,"total_requests":30,"failed_requests":3,'
        . '"requests_per_second":36.5,"error_rate":10}' . "\n";

    private const NO_KEY = 'cloud() needs a VoltTest Cloud API key: pass apiKey or set VOLTTEST_API_KEY. '
        . 'Create a key at https://volt-test.com/settings?tab=api_keys';

    private const BAD_KEY = "The API key passed to cloud() or set in VOLTTEST_API_KEY is not a VoltTest Cloud key: one starts with 'vt_' "
        . 'and holds no spaces or line breaks. Your keys are at https://volt-test.com/settings?tab=api_keys';

    private SavedEnv $phpEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->phpEnv = new SavedEnv();
        $this->phpEnv->remove(self::TOKEN);
        $this->phpEnv->remove(self::OTHER);
        $this->phpEnv->remove('VOLTTEST_API_KEY');
    }

    protected function tearDown(): void
    {
        $this->phpEnv->restore();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- what the engine gets ---

    public function testEnvValuesAreGivenToTheEngine(): void
    {
        $this->phpEnv->set(self::OTHER, 'from-php');
        $this->phpEnv->remove('VOLTTEST_SCHEMA_PREVIEW');
        $manager = self::reportingManager([self::TOKEN, 'VOLT_TEST_ENV_a_1', 'VOLTTEST_SCHEMA_PREVIEW', self::OTHER]);

        $result = self::testOn($manager)->run(env: ['TOKEN' => 'x', 'a_1' => 'a=b c']);

        $this->assertTrue($result->passed());
        $this->assertSame([
            self::TOKEN => 'x',
            'VOLT_TEST_ENV_a_1' => 'a=b c',
            'VOLTTEST_SCHEMA_PREVIEW' => false,
            self::OTHER => 'from-php',
        ], $manager->reportedEnv());
    }

    public function testEnvIsTheArgumentAfterOnProgress(): void
    {
        $manager = self::reportingManager([self::TOKEN]);
        $manager->setMockStderr(self::WINDOW);
        $windows = 0;

        self::testOn($manager)->run(static function () use (&$windows): void {
            $windows++;
        }, ['TOKEN' => 'x']);

        $this->assertSame(1, $windows);
        $this->assertSame([self::TOKEN => 'x'], $manager->reportedEnv());
    }

    #[DataProvider('winningValues')]
    public function testAnEnvValueWinsOverTheVariable(string $value): void
    {
        $this->phpEnv->set(self::TOKEN, 'from-php');
        $manager = self::reportingManager([self::TOKEN]);

        self::testOn($manager)->run(env: ['TOKEN' => $value]);

        $this->assertSame([self::TOKEN => $value], $manager->reportedEnv());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function winningValues(): array
    {
        return ['a value' => ['from-run'], 'an empty value counts as set' => [''], 'a value PHP reads as false' => ['0']];
    }

    public function testAVariableIsStillReadWithoutEnv(): void
    {
        $this->phpEnv->set(self::TOKEN, 'from-php');
        $this->phpEnv->set(self::OTHER, 'also-from-php');
        $manager = self::reportingManager([self::TOKEN, self::OTHER]);
        $test = self::testOn($manager);

        $test->run();
        $this->assertSame([self::TOKEN => 'from-php', self::OTHER => 'also-from-php'], $manager->reportedEnv());

        $test->run(env: ['TOKEN' => 'x']);
        $this->assertSame([self::TOKEN => 'x', self::OTHER => 'also-from-php'], $manager->reportedEnv());
    }

    public function testTheNextRunOfTheSameTestDoesNotGetTheValues(): void
    {
        $manager = self::reportingManager([self::TOKEN, self::OTHER]);
        $test = self::testOn($manager);

        $test->run(env: ['TOKEN' => 'x']);
        $this->assertSame([self::TOKEN => 'x', self::OTHER => false], $manager->reportedEnv());

        $test->run(env: ['OTHER' => 'y']);
        $this->assertSame([self::TOKEN => false, self::OTHER => 'y'], $manager->reportedEnv());

        $test->run();
        $this->assertSame([self::TOKEN => false, self::OTHER => false], $manager->reportedEnv());
    }

    #[DataProvider('phpValues')]
    public function testRunDoesNotChangeTheVariableInPhp(?string $before): void
    {
        if ($before !== null) {
            $this->phpEnv->set(self::TOKEN, $before);
        }
        // This variable only: a failure must not print PHP's whole environment.
        $read = static fn (): array => [getenv(self::TOKEN), getenv(self::TOKEN, true), $_ENV[self::TOKEN] ?? null, $_SERVER[self::TOKEN] ?? null];
        $expected = $read();
        $this->assertSame([$before ?? false, $before ?? false], array_slice($expected, 0, 2));
        $manager = self::reportingManager([self::TOKEN]);
        $manager->setMockStderr(self::WINDOW);
        $during = null;

        self::testOn($manager)->run(static function () use (&$during, $read): void {
            $during = $read();
        }, ['TOKEN' => 'from-run']);

        $this->assertSame([self::TOKEN => 'from-run'], $manager->reportedEnv());
        $this->assertSame($expected, $during);
        $this->assertSame($expected, $read());
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function phpValues(): array
    {
        return ['unset' => [null], 'set' => ['from-php']];
    }

    public function testTheVersionCheckGetsNoValue(): void
    {
        $manager = new class (PHP_BINARY) extends TestableProcessManager {
            /** @var list<Process> */
            public array $processes = [];

            protected function newProcess(array $command): Process
            {
                return $this->processes[] = parent::newProcess($command);
            }
        };
        $manager->useFakeEngineForVersion();

        self::testOn($manager)->run(env: ['TOKEN' => self::SECRET]);

        $this->assertCount(2, $manager->processes);
        [$version, $run] = $manager->processes;
        $this->assertStringContainsString('--version', $version->getCommandLine());
        $this->assertFalse(in_array(self::SECRET, $version->getEnv(), true), 'The version check got the value');
        $this->assertSame(self::SECRET, $run->getEnv()[self::TOKEN] ?? null);
    }

    // --- checks ---

    /**
     * @param array<array-key, mixed> $env
     */
    #[DataProvider('badEnvs')]
    public function testBadEnvIsRefused(array $env, string $message): void
    {
        $manager = new TestableProcessManager();
        $test = self::testOn($manager);

        foreach ([
            'run()' => static fn () => $test->run(env: $env),
            'cloud()' => static fn () => $test->cloud('vt_key', env: $env),
        ] as $where => $call) {
            $this->assertSame($where . $message, self::configError($call));
        }
        $this->assertSame(0, $manager->engineVersionReads());
        $this->assertFalse($manager->wasProcessStarted());
    }

    /**
     * No message repeats a value, which each row's full text shows.
     *
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function badEnvs(): array
    {
        $names = " env names may only hold letters, digits and '_', got ";

        return [
            'a list' => [[self::SECRET], ' env must map names to values; entry 0 has no name'],
            'an entry without a name after a good one' => [['A' => 'x', 7 => self::SECRET], ' env must map names to values; entry 7 has no name'],
            'a space in a name' => [['A B' => self::SECRET], $names . "'A B'"],
            'an empty name' => [['' => self::SECRET], $names . "''"],
            'a line break after a name' => [["TOKEN\n" => self::SECRET], $names . "'TOKEN\n'"],
            'a letter that is not ASCII' => [['CAFÉ' => self::SECRET], $names . "'CAFÉ'"],
            'an integer' => [['TOKEN' => 8080], " env 'TOKEN' must be a string, got int"],
            'null' => [['TOKEN' => null], " env 'TOKEN' must be a string, got null"],
            'a NUL byte' => [['TOKEN' => self::SECRET . "\0x"], " env 'TOKEN' must not hold a NUL byte"],
        ];
    }

    public function testRunChecksEnvBeforeTheTest(): void
    {
        $manager = new TestableProcessManager();
        $test = self::testOn($manager);
        $test->scenario('Pay', weight: 5)->step('Pay')->get('https://example.com/pay');

        $this->assertSame("run() env 'TOKEN' must be a string, got int", self::configError(static fn () => $test->run(env: ['TOKEN' => 1])));
        $this->assertStringContainsString('weight', self::configError(static fn () => $test->run(env: ['TOKEN' => 'x'])));
        $this->assertSame(0, $manager->engineVersionReads());
        $this->assertFalse($manager->wasProcessStarted());
    }

    public function testCloudChecksHistogramsThenKeyThenEnvThenRegions(): void
    {
        $test = self::testOn(new TestableProcessManager());
        $test->scenario('Pay', weight: 5)->step('Pay')->get('https://example.com/pay');
        $badEnv = ['TOKEN' => 1];
        $badRegions = ['us-east-1' => 1];

        $test->histograms();
        $this->assertSame(
            'cloud() runs have no histograms: call histograms(false) before cloud()',
            self::configError(static fn () => $test->cloud(null, $badRegions, $badEnv))
        );
        $test->histograms(false);
        $this->assertSame(self::NO_KEY, self::configError(static fn () => $test->cloud(null, $badRegions, $badEnv)));
        $this->assertSame(self::BAD_KEY, self::configError(static fn () => $test->cloud('key', $badRegions, $badEnv)));
        $this->assertSame(
            "cloud() env 'TOKEN' must be a string, got int",
            self::configError(static fn () => $test->cloud('vt_key', $badRegions, $badEnv))
        );
        $this->assertSame(
            'cloud() regions: the percents must add up to 100, got 1',
            self::configError(static fn () => $test->cloud('vt_key', $badRegions))
        );
        $this->assertStringContainsString('weight', self::configError(static fn () => $test->cloud('vt_key')));
    }

    // --- where the values must not show ---

    public function testEnvValuesAreNotInTheDefinition(): void
    {
        $manager = self::reportingManager([self::TOKEN]);
        $test = self::testOn($manager);

        $test->run();
        $withoutEnv = $manager->getWrittenInput();
        $result = $test->run(env: ['TOKEN' => self::SECRET]);

        $this->assertSame([self::TOKEN => self::SECRET], $manager->reportedEnv());
        $this->assertSame($withoutEnv, $manager->getWrittenInput());
        $this->assertStringContainsString('${env.TOKEN}', $withoutEnv);
        $commandLine = $manager->lastProcess()?->getCommandLine();
        $this->assertNotNull($commandLine);
        $everything = $withoutEnv . $test->toJson() . print_r($test->toArray(), true) . $result->toJson()
            . print_r($result, true) . print_r($manager->engineArguments(), true) . $commandLine;
        $this->assertStringNotContainsString(self::SECRET, $everything);
    }

    /**
     * @param \Closure(): TestableProcessManager $engine
     * @param class-string<\Throwable> $class
     */
    #[DataProvider('failures')]
    public function testEnvValuesStayOutOfTraces(\Closure $engine, string $valueEnd, string $class, string $message): void
    {
        $manager = $engine();
        $manager->setMockStderr(self::WINDOW);
        $test = self::testOn($manager);
        $onProgress = static function (): void {
            throw new \DomainException('from onProgress');
        };

        $thrown = $this->assertThrowsWithoutShowing(
            self::SECRET,
            static fn () => $test->run($onProgress, ['TOKEN' => self::SECRET . $valueEnd])
        );

        $this->assertSame($class, $thrown::class);
        $this->assertSame($message, $thrown->getMessage());
        $this->assertNull($thrown->getPrevious());
    }

    /**
     * @return array<string, array{\Closure(): TestableProcessManager, string, class-string<\Throwable>, string}>
     */
    public static function failures(): array
    {
        return [
            'onProgress throws' => [
                static fn () => new TestableProcessManager(), '', \DomainException::class, 'from onProgress',
            ],
            'a NUL byte in the value' => [
                static fn () => new TestableProcessManager(), "\0", ConfigException::class, "run() env 'TOKEN' must not hold a NUL byte",
            ],
            'an engine that can\'t be started, with an exception that holds the process' => [
                static fn () => self::managerWith(static fn (array $command): Process => new class ($command) extends Process {
                    /** @param array<string, string|\Stringable|false> $env */
                    public function start(?callable $callback = null, array $env = []): void
                    {
                        throw new class ($this) extends ProcessRuntimeException {
                            public function __construct(public readonly Process $process)
                            {
                                parent::__construct('no fork for you');
                            }
                        };
                    }
                }), '', ConfigException::class, 'Could not start the engine at /never/used: no fork for you',
            ],
            // As Symfony does on Windows for an environment over the size limit.
            'an engine that can\'t be started, with an exception that is no RuntimeException' => [
                static fn () => self::managerWith(static fn (array $command): Process => new class ($command) extends Process {
                    /** @param array<string, string|\Stringable|false> $env */
                    public function start(?callable $callback = null, array $env = []): void
                    {
                        $this->refuse($this->getEnv());
                    }

                    /** @param array<array-key, mixed> $env */
                    private function refuse(array $env): never
                    {
                        throw new ProcessInvalidArgumentException(sprintf('%s variables', $env === [] ? 'no' : 'too many'));
                    }
                }), '', ConfigException::class, 'Could not start the engine at /never/used: too many variables',
            ],
            // As a signal handler of the caller's can.
            'a throw while the SDK reads the progress' => [
                static fn () => self::managerWith(static fn (array $command): Process => new class ($command) extends Process {
                    public function getIncrementalErrorOutput(): string
                    {
                        throw new \DomainException('from a signal handler');
                    }
                }), '', \DomainException::class, 'from a signal handler',
            ],
        ];
    }

    public function testEnvValuesStayOutOfAnEngineError(): void
    {
        $manager = new TestableProcessManager();
        $manager->setMockOutput('');
        $manager->setMockExitCode(2);
        $test = self::testOn($manager);

        $thrown = $this->assertThrowsWithoutShowing(self::SECRET, static fn () => $test->run(env: ['TOKEN' => self::SECRET]));

        $this->assertSame(EngineException::class, $thrown::class);
    }

    // --- helpers ---

    /**
     * @param list<string> $names
     */
    private static function reportingManager(array $names): TestableProcessManager
    {
        $manager = new TestableProcessManager();
        $manager->reportEnv($names);

        return $manager;
    }

    /**
     * @param \Closure(list<string>): Process $process
     */
    private static function managerWith(\Closure $process): TestableProcessManager
    {
        return new class ($process) extends TestableProcessManager {
            /** @param \Closure(list<string>): Process $process */
            public function __construct(private readonly \Closure $process)
            {
                parent::__construct();
            }

            protected function newProcess(array $command): Process
            {
                return ($this->process)($command);
            }
        };
    }

    private static function testOn(TestableProcessManager $manager): VoltTest
    {
        $test = VoltTest::create('Checkout');
        $test->scenario('Browse')->step('Home')->get('https://example.com/')->bearer('${env.TOKEN}');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);

        return $test;
    }

    private static function configError(\Closure $call): string
    {
        try {
            $call();
        } catch (VoltTestException $e) {
            self::assertSame(ConfigException::class, $e::class);

            return $e->getMessage();
        }
        self::fail('Nothing was thrown');
    }
}
