<?php

namespace Tests\Units;

use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\TestableProcessManager;
use VoltTest\Configuration;
use VoltTest\Data\Csv;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\UnsupportedByEngineException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\VoltTest;

/**
 * tls() and histograms(): the definition's tls object, the local run payload, and the engine arguments.
 */
class TlsTest extends TestCase
{
    // Shaped like key material, so a test can look for it in messages, traces and dumps.
    private const KEY = "-----BEGIN PRIVATE KEY-----\nSENTINELKEYMATERIAL\n-----END PRIVATE KEY-----\n";

    private const CERT = "-----BEGIN CERTIFICATE-----\nSENTINELCERT\n-----END CERTIFICATE-----\n";

    private ?string $dir = null;

    private string|false $cwd = false;

    protected function tearDown(): void
    {
        if ($this->cwd !== false) {
            chdir($this->cwd);
        }
        if ($this->dir !== null) {
            array_map('unlink', glob($this->dir . '/certs/*') ?: []);
            rmdir($this->dir . '/certs');
            rmdir($this->dir);
        }
        ErrorHandler::unregister();
        parent::tearDown();
    }

    // --- the definition ---

    public function testEveryOptionIsWrittenInTheDefinitionsOrder(): void
    {
        $test = self::test()->tls(
            caCert: 'certs/ca.pem',
            clientKey: 'certs/client-key.pem',
            clientCert: 'certs/client.pem',
            minVersion: '1.3',
            insecureSkipVerify: true,
        );

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame([
            'insecure_skip_verify' => true,
            'min_version' => '1.3',
            'client_cert' => 'certs/client.pem',
            'client_key' => 'certs/client-key.pem',
            'ca_cert' => 'certs/ca.pem',
        ], $array['tls']);
        $this->assertSame(['tls', 'scenarios'], array_slice(array_keys($array), -2));
        $this->assertStringContainsString(
            '"tls": {' . "\n"
                . '        "insecure_skip_verify": true,' . "\n"
                . '        "min_version": "1.3",' . "\n"
                . '        "client_cert": "certs/client.pem",' . "\n"
                . '        "client_key": "certs/client-key.pem",' . "\n"
                . '        "ca_cert": "certs/ca.pem"' . "\n"
                . '    },',
            $test->toJson()
        );
    }

    public function testTlsComesAfterHttp(): void
    {
        $array = self::test()->tls(minVersion: '1.2')->http(version: '1.1')->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['http', 'tls', 'scenarios'], array_slice(array_keys($array), -3));
    }

    /**
     * @return array<string, array{\Closure(VoltTest): VoltTest, array<string, mixed>}>
     */
    public static function singleOptions(): array
    {
        return [
            'insecureSkipVerify' => [static fn (VoltTest $t) => $t->tls(insecureSkipVerify: true), ['insecure_skip_verify' => true]],
            'minVersion' => [static fn (VoltTest $t) => $t->tls(minVersion: '1.0'), ['min_version' => '1.0']],
            'caCert' => [static fn (VoltTest $t) => $t->tls(caCert: 'ca.pem'), ['ca_cert' => 'ca.pem']],
            'client pair' => [static fn (VoltTest $t) => $t->tls(clientCert: 'c.pem', clientKey: 'k.pem'), ['client_cert' => 'c.pem', 'client_key' => 'k.pem']],
            'inline PEM kept as given' => [static fn (VoltTest $t) => $t->tls(caCert: self::CERT), ['ca_cert' => self::CERT]],
            'skip verify false is not written' => [static fn (VoltTest $t) => $t->tls(insecureSkipVerify: false, minVersion: '1.1'), ['min_version' => '1.1']],
        ];
    }

    /**
     * @param \Closure(VoltTest): VoltTest $build
     * @param array<string, mixed> $tls
     */
    #[DataProvider('singleOptions')]
    public function testOnlyTheOptionsGivenAreWritten(\Closure $build, array $tls): void
    {
        $array = $build(self::test())->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame($tls, $array['tls']);
    }

    /**
     * @return array<string, array{\Closure(VoltTest): VoltTest}>
     */
    public static function emptyCalls(): array
    {
        return [
            'no arguments' => [static fn (VoltTest $t) => $t->tls()],
            'insecureSkipVerify false' => [static fn (VoltTest $t) => $t->tls(insecureSkipVerify: false)],
            'a later empty call' => [static fn (VoltTest $t) => $t->tls(insecureSkipVerify: true, clientCert: 'c.pem', clientKey: 'k.pem')->tls()],
        ];
    }

    /**
     * @param \Closure(VoltTest): VoltTest $build
     */
    #[DataProvider('emptyCalls')]
    public function testTlsThatSetsNothingWritesNoTlsKey(\Closure $build): void
    {
        $test = $build(self::test());

        $this->assertSame(
            '{' . "\n"
                . '    "schema_version": "2.0",' . "\n"
                . '    "name": "T",' . "\n"
                . '    "virtual_users": 1,' . "\n"
                . '    "thresholds": [' . "\n"
                . '        "failed < 1"' . "\n"
                . '    ],' . "\n"
                . '    "scenarios": [' . "\n"
                . '        {' . "\n"
                . '            "name": "S",' . "\n"
                . '            "description": "",' . "\n"
                . '            "steps": [' . "\n"
                . '                {' . "\n"
                . '                    "name": "A",' . "\n"
                . '                    "request": {' . "\n"
                . '                        "method": "GET",' . "\n"
                . '                        "url": "https://example.com/"' . "\n"
                . '                    }' . "\n"
                . '                }' . "\n"
                . '            ]' . "\n"
                . '        }' . "\n"
                . '    ]' . "\n"
                . '}',
            $test->toJson()
        );
        $this->assertStringNotContainsString('"tls"', $this->runPayload($test));
    }

    public function testLaterCallReplacesTheWholeObject(): void
    {
        $array = self::test()->tls(insecureSkipVerify: true, clientCert: 'c.pem', clientKey: 'k.pem', caCert: 'ca.pem')
            ->tls(minVersion: '1.3')
            ->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['min_version' => '1.3'], $array['tls']);
    }

    // --- checks ---

    /**
     * @return array<string, array{\Closure(VoltTest): VoltTest, string}>
     */
    public static function badArguments(): array
    {
        $minVersion = "tls() minVersion must be '1.0', '1.1', '1.2' or '1.3'; leave it out for the engine default of '1.2'";
        $pair = 'tls() clientCert and clientKey go together: mutual TLS needs the client certificate and its private key';
        $lineBreak = ' must be a file path or inline PEM with a -----BEGIN line';

        return [
            'minVersion 1.4' => [static fn (VoltTest $t) => $t->tls(minVersion: '1.4'), $minVersion],
            'minVersion empty' => [static fn (VoltTest $t) => $t->tls(minVersion: ''), $minVersion],
            'minVersion with a prefix' => [static fn (VoltTest $t) => $t->tls(minVersion: 'TLS1.2'), $minVersion],
            'minVersion with a space' => [static fn (VoltTest $t) => $t->tls(minVersion: '1.2 '), $minVersion],
            'minVersion 1' => [static fn (VoltTest $t) => $t->tls(minVersion: '1'), $minVersion],
            'cert without key' => [static fn (VoltTest $t) => $t->tls(clientCert: 'c.pem'), $pair],
            'key without cert' => [static fn (VoltTest $t) => $t->tls(clientKey: self::KEY), $pair],
            'empty clientCert' => [static fn (VoltTest $t) => $t->tls(clientCert: '', clientKey: 'k.pem'), 'tls() clientCert must not be blank: pass a file path or inline PEM, or leave it out'],
            'blank clientKey' => [static fn (VoltTest $t) => $t->tls(clientCert: 'c.pem', clientKey: " \t\f"), 'tls() clientKey must not be blank'],
            'blank caCert' => [static fn (VoltTest $t) => $t->tls(caCert: "\n"), 'tls() caCert must not be blank'],
            'LF in a path' => [static fn (VoltTest $t) => $t->tls(caCert: "ca.pem\nx"), 'tls() caCert' . $lineBreak],
            'CR in a clientKey path' => [static fn (VoltTest $t) => $t->tls(clientCert: 'c.pem', clientKey: "SENTINELKEYMATERIAL\rMORE"), 'tls() clientKey' . $lineBreak],
            'key material without its BEGIN line' => [static fn (VoltTest $t) => $t->tls(clientCert: 'c.pem', clientKey: "SENTINELKEYMATERIAL\n-----END PRIVATE KEY-----\n"), 'tls() clientKey' . $lineBreak],
        ];
    }

    /**
     * @param \Closure(VoltTest): VoltTest $build
     */
    #[DataProvider('badArguments')]
    public function testBadArgumentIsRefusedAndNothingChanges(\Closure $build, string $message): void
    {
        $test = self::test()->tls(minVersion: '1.2');

        try {
            $build($test);
            $this->fail('tls() took the arguments');
        } catch (ConfigException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertStringNotContainsString('SENTINEL', $e->getMessage());
            $this->assertStringNotContainsString('c.pem', $e->getMessage());
            $this->assertStringNotContainsString('ca.pem', $e->getMessage());
            $this->assertStringNotContainsString('1.4', $e->getMessage());
        }
        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['min_version' => '1.2'], $array['tls']);
    }

    public function testInlinePemWithLineBreaksIsAccepted(): void
    {
        $array = self::test()->tls(clientCert: self::CERT, clientKey: "\r\n" . self::KEY, caCert: self::CERT)->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['client_cert' => self::CERT, 'client_key' => "\r\n" . self::KEY, 'ca_cert' => self::CERT], $array['tls']);
    }

    // --- the local run ---

    public function testRunResolvesRelativePathsAgainstTheCurrentDirectoryAndKeepsInlinePem(): void
    {
        $dir = $this->certDirectory();
        $this->cwd = getcwd();
        chdir($dir);
        $test = self::test()->tls(clientCert: 'certs/client.pem', clientKey: 'certs/client-key.pem', caCert: self::CERT);

        $payload = json_decode($this->runPayload($test), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame([
            'client_cert' => (string) realpath($dir . '/certs/client.pem'),
            'client_key' => (string) realpath($dir . '/certs/client-key.pem'),
            'ca_cert' => self::CERT,
        ], $payload['tls']);
        // The definition itself keeps the values as given.
        $this->assertSame(['client_cert' => 'certs/client.pem', 'client_key' => 'certs/client-key.pem', 'ca_cert' => self::CERT], $test->toArray()['tls']);
    }

    public function testAbsolutePathsAreKept(): void
    {
        $path = (string) realpath($this->certDirectory() . '/certs/ca.pem');
        $test = self::test()->tls(caCert: $path);

        $payload = json_decode($this->runPayload($test), true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame(['ca_cert' => $path], $payload['tls']);
    }

    /**
     * @return array<string, array{array{clientCert?: string, clientKey?: string, caCert?: string}, string}>
     */
    public static function missingFiles(): array
    {
        return [
            'client_cert' => [['clientCert' => 'certs/SENTINEL-missing.pem', 'clientKey' => 'certs/client-key.pem'], 'tls.client_cert'],
            'client_key' => [['clientCert' => 'certs/client.pem', 'clientKey' => 'SENTINELKEYMATERIAL'], 'tls.client_key'],
            'ca_cert' => [['caCert' => 'certs/SENTINEL-missing.pem'], 'tls.ca_cert'],
            'a directory' => [['caCert' => 'certs'], 'tls.ca_cert'],
            'a NUL byte' => [['caCert' => "certs/ca.pem\0SENTINEL"], 'tls.ca_cert'],
            'both missing: client_cert first' => [['clientCert' => 'SENTINEL-a.pem', 'clientKey' => 'SENTINEL-b.pem'], 'tls.client_cert'],
        ];
    }

    /**
     * @param array{clientCert?: string, clientKey?: string, caCert?: string} $tls
     */
    #[DataProvider('missingFiles')]
    public function testMissingFileFailsTheRunBeforeAnyEngineStarts(array $tls, string $key): void
    {
        $this->cwd = getcwd();
        chdir($this->certDirectory());
        $test = self::test()->tls(...$tls);
        $manager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);

        try {
            $test->run();
            $this->fail('The run started');
        } catch (ConfigException $e) {
            $this->assertSame(
                $key . ' file not found; a relative path is resolved against the current directory, and inline PEM needs its -----BEGIN line',
                $e->getMessage()
            );
            $this->assertNull($e->getPrevious());
        }
        $this->assertFalse($manager->wasProcessStarted());
        $this->assertSame(0, $manager->engineVersionReads());
        // Only the run needs the files.
        $this->assertSame('2.0', $test->toArray()['schema_version']);
    }

    // --- keeping the key out of traces and dumps ---

    public function testDumpsOfATestDoNotHoldTheKey(): void
    {
        $test = self::test()->tls(clientCert: self::CERT, clientKey: self::KEY, caCert: 'ca.pem');

        $config = (new \ReflectionProperty(VoltTest::class, 'config'))->getValue($test);
        $this->assertInstanceOf(Configuration::class, $config);
        $tls = (new \ReflectionProperty(Configuration::class, 'tls'))->getValue($config);
        ob_start();
        var_dump($test);
        $dump = (string) ob_get_clean() . print_r($test, true)
            . var_export($test, true)
            . print_r((array) $test, true)
            . var_export((array) $tls, true);

        $this->assertStringNotContainsString('SENTINELKEYMATERIAL', $dump);
        $this->assertStringNotContainsString('SENTINELCERT', $dump);
        $this->assertStringContainsString('ca.pem', $dump, 'the dump has no tls options to check');
    }

    public function testATestWithAnInlineKeyIsNotSerialized(): void
    {
        $test = self::test()->tls(clientCert: self::CERT, clientKey: self::KEY);

        try {
            $serialized = serialize($test);
        } catch (\Exception $e) {
            $this->assertStringNotContainsString('SENTINEL', $e->getMessage());

            return;
        }
        $this->assertStringNotContainsString('SENTINELKEYMATERIAL', $serialized);
        $this->assertStringNotContainsString('SENTINELCERT', $serialized);
    }

    /**
     * The failing call, and the exact exception class where it matters.
     *
     * @return array<string, array{0: \Closure(): mixed, 1?: class-string}>
     */
    public static function failuresWithAnInlineKey(): array
    {
        $engine = static function (VoltTest $test, string $version = TestableProcessManager::PASSED_DOCUMENT, int $exit = 0): VoltTest {
            $manager = new TestableProcessManager('/never/used');
            $manager->setMockEngineVersion($exit, $version);
            (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);

            return $test;
        };
        $keyed = static fn (string $name = 'T'): VoltTest => self::test($name)->tls(clientCert: self::CERT, clientKey: self::KEY);
        $exits = static function (int $exit, string $stdout = ''): \Closure {
            return static function () use ($exit, $stdout): mixed {
                $test = self::test()->tls(clientCert: self::CERT, clientKey: self::KEY);
                $manager = new TestableProcessManager('/never/used');
                $manager->setMockExitCode($exit);
                $manager->setMockOutput($stdout);
                $manager->setMockStderr('{"event":"error","message":"refused"}' . "\n");
                (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);

                return $test->run();
            };
        };

        return [
            'the engine version check in execute()' => [
                static fn () => $engine($keyed(), '{"protocol_version":2,"supported_schema_versions":["1"]}')->run(),
                UnsupportedByEngineException::class,
            ],
            'a 1.x engine, which refuses --json' => [
                static fn () => $engine($keyed(), "flag provided but not defined: -json\n", 2)->run(),
                UnsupportedByEngineException::class,
            ],
            'the engine version check in dispatch()' => [
                static fn () => $engine($keyed(), '{"protocol_version":3,"supported_schema_versions":["1"]}')->cloud('vt_' . str_repeat('a', 32))->dispatch(),
                UnsupportedByEngineException::class,
            ],
            'an engine without the cloud modes in dispatch()' => [
                static fn () => $engine($keyed(), '{"protocol_version":2,"supported_schema_versions":["2.0"]}')->cloud('vt_' . str_repeat('a', 32))->dispatch(),
                UnsupportedByEngineException::class,
            ],
            'a definition run() cannot encode' => [static fn () => $engine($keyed("bad \xff"))->run()],
            'a definition toJson() cannot encode' => [static fn () => $keyed("bad \xff")->toJson()],
            'a definition cloud() cannot encode' => [static fn () => $engine($keyed("bad \xff"), '{"protocol_version":3,"supported_schema_versions":["2.0"]}')->cloud('vt_' . str_repeat('a', 32))],
            'the engine refusing the test' => [$exits(2)],
            'the engine stopped by a signal' => [$exits(130, TestableProcessManager::PASSED_DOCUMENT . "\n")],
            'the engine ending without a result' => [$exits(3)],
            'an engine that cannot be started' => [static function (): mixed {
                $test = self::test()->tls(clientCert: self::CERT, clientKey: self::KEY);
                $manager = new class () extends TestableProcessManager {
                    protected function newProcess(array $command): \Symfony\Component\Process\Process
                    {
                        return new \Symfony\Component\Process\Process($command, '/nonexistent/directory');
                    }
                };
                (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);

                return $test->run();
            }],
            'weights checked with the definition built' => [static function () use ($keyed): mixed {
                $test = $keyed();
                $test->scenario('W', weight: 2)->step('A')->get('https://example.com/');

                return $test->run();
            }],
            'a missing CSV file' => [static function () use ($keyed): mixed {
                $test = $keyed();
                $test->scenario('Data')->data(Csv::file('/nonexistent/SENTINEL.csv'))->step('A')->get('https://example.com/');

                return $test->run();
            }],
            'tls() refusing a key without its certificate' => [static fn () => self::test()->tls(clientKey: self::KEY)],
            'tls() refusing a key without its BEGIN line' => [static fn () => self::test()->tls(clientCert: self::CERT, clientKey: "SENTINELKEYMATERIAL\n")],
            'tls() refusing a clientCert that holds key material without its BEGIN line' => [static fn () => self::test()->tls(clientCert: "SENTINELKEYMATERIAL\n", clientKey: 'k.pem')],
            'a missing client_key file whose value is a one-line key' => [static fn () => $engine(self::test()->tls(clientCert: self::CERT, clientKey: 'SENTINELKEYMATERIAL'))->run()],
            'fromJson() on text that is not JSON' => [static fn () => VoltTest::fromJson('{"tls":{"client_key":' . json_encode(self::KEY) . '},')],
            'fromJson() on a bad load beside a tls key' => [static fn () => VoltTest::fromJson((string) json_encode([
                'schema_version' => '2.0', 'name' => 'T', 'virtual_users' => -1, 'tls' => ['client_cert' => self::CERT, 'client_key' => self::KEY],
            ]))],
            'fromJson() on a bad tls value' => [static fn () => VoltTest::fromJson((string) json_encode([
                'schema_version' => '2.0', 'name' => 'T', 'virtual_users' => 1, 'tls' => ['client_cert' => self::CERT, 'client_key' => self::KEY, 'min_version' => '9'],
            ]))],
            'fromJson() on a bad scenario beside a tls key' => [static fn () => VoltTest::fromJson((string) json_encode([
                'schema_version' => '2.0', 'name' => 'T', 'virtual_users' => 1, 'tls' => ['client_cert' => self::CERT, 'client_key' => self::KEY],
                'scenarios' => [['name' => 'S', 'steps' => [['name' => 'A', 'request' => ['method' => 'POST', 'url' => 'https://e.example/', 'body_type' => 'json', 'body_json' => 'not an object']]]]],
            ]))],
        ];
    }

    /**
     * @param class-string|null $class
     */
    #[DataProvider('failuresWithAnInlineKey')]
    public function testTracesOfFailuresDoNotHoldTheKey(\Closure $call, ?string $class = null): void
    {
        $e = $this->assertThrowsWithoutTheKey($call);

        if ($class !== null) {
            $this->assertSame($class, $e::class);
        }
    }

    #[Group('posix-signals')]
    public function testTraceOfAnEngineKilledAfterAStopSignalDoesNotHoldTheKey(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Needs ext-pcntl and ext-posix');
        }
        $signalFile = (string) tempnam(sys_get_temp_dir(), 'vt-tls-signals-');
        $pidFile = (string) tempnam(sys_get_temp_dir(), 'vt-tls-pid-');
        // PHP gets SIGTERM once the engine runs; the engine ignores signals, so the SDK kills it.
        $manager = new class ($pidFile) extends TestableProcessManager {
            public function __construct(private readonly string $pidFile)
            {
                parent::__construct();
            }

            protected function newProcess(array $command): Process
            {
                return new class ($command, $this->pidFile) extends Process {
                    /** @param list<string> $command */
                    public function __construct(array $command, private readonly string $pidFile)
                    {
                        parent::__construct($command);
                    }

                    /** @param array<string, string|\Stringable|false> $env */
                    public function start(?callable $callback = null, array $env = []): void
                    {
                        parent::start($callback, $env);
                        // A signal before the engine's handlers are in kills it outright, which a
                        // slow runner turns into an EngineException. isRunning() feeds its stdin.
                        $deadline = microtime(true) + 10;
                        while ($this->isRunning()) {
                            clearstatcache(true, $this->pidFile);
                            if (filesize($this->pidFile) > 0) {
                                break;
                            }
                            if (microtime(true) > $deadline) {
                                Assert::fail('The engine did not install its signal handlers within 10 s');
                            }
                            usleep(5000);
                        }
                        posix_kill((int) getmypid(), SIGTERM);
                    }
                };
            }
        };
        $manager->setMockScript(['signal_file' => $signalFile, 'pid_file' => $pidFile]);
        $manager->setMockSteps([['sleep_ms' => 10000]]);
        $manager->setStopTimings(0.0, 0.05);
        $test = self::test()->tls(clientCert: self::CERT, clientKey: self::KEY);
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);

        try {
            $e = $this->assertThrowsWithoutTheKey(static fn () => $test->run());
        } finally {
            unlink($signalFile);
            unlink($pidFile);
        }
        $this->assertInstanceOf(RunStoppedException::class, $e);
        $this->assertStringContainsString('was killed', $e->getMessage());
    }

    // --- histograms ---

    public function testHistogramsAddTheEngineFlagOnlyWhenOn(): void
    {
        $test = self::test();
        $manager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);

        $test->run();
        $test->histograms()->run();
        $test->histograms(false)->run();
        $test->histograms(true)->run();

        $this->assertSame([
            ['--output', 'json', '--progress', 'jsonl'],
            ['--output', 'json', '--progress', 'jsonl', '--include-histograms'],
            ['--output', 'json', '--progress', 'jsonl'],
            ['--output', 'json', '--progress', 'jsonl', '--include-histograms'],
        ], $manager->engineArguments());
    }

    public function testHistogramsAreNotPartOfTheDefinition(): void
    {
        $test = self::test();
        $before = $test->toJson();

        $this->assertSame($before, $test->histograms()->toJson());
        $this->assertSame('2.0', $test->toArray()['schema_version']);
    }

    /**
     * Runs $call with exception arguments on and checks every frame but this test's own, in the
     * exception and each previous one: the SDK's, Symfony's, and PHP's functions such as json_encode().
     */
    private function assertThrowsWithoutTheKey(\Closure $call): VoltTestException
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            $call();
        } catch (VoltTestException $e) {
            $arguments = '';
            for ($error = $e; $error !== null; $error = $error->getPrevious()) {
                $this->assertStringNotContainsString('SENTINELKEYMATERIAL', $error->getMessage() . $error->getTraceAsString());
                foreach ($error->getTrace() as $frame) {
                    if (! str_starts_with($frame['class'] ?? '', 'Tests\\') && ! str_starts_with($frame['class'] ?? '', 'PHPUnit\\')) {
                        $arguments .= print_r($frame['args'] ?? [], true);
                    }
                }
            }
            $this->assertStringNotContainsString('SENTINELKEYMATERIAL', $arguments);
            $this->assertStringContainsString('SensitiveParameterValue', $arguments, 'The trace has no arguments to check');

            return $e;
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
        $this->fail('Nothing was thrown');
    }

    private function runPayload(VoltTest $test): string
    {
        $manager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);
        $test->run();

        return $manager->getWrittenInput();
    }

    /**
     * A temp directory with certs/client.pem, certs/client-key.pem and certs/ca.pem.
     */
    private function certDirectory(): string
    {
        $this->dir = sys_get_temp_dir() . '/vt-tls-' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/certs', 0o700, true);
        foreach (['client.pem' => self::CERT, 'client-key.pem' => self::KEY, 'ca.pem' => self::CERT] as $file => $content) {
            file_put_contents($this->dir . '/certs/' . $file, $content);
        }

        return $this->dir;
    }

    private static function test(string $name = 'T'): VoltTest
    {
        $test = VoltTest::create($name);
        $test->scenario('S')->step('A')->get('https://example.com/');

        return $test;
    }
}
