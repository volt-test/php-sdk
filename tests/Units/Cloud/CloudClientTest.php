<?php

namespace Tests\Units\Cloud;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudClient;
use VoltTest\Cloud\CloudRun;
use VoltTest\Duration;
use VoltTest\Exceptions\CloudException;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\RunFailedException;
use VoltTest\Exceptions\UnsupportedByEngineException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\VoltTest;

/**
 * What the SDK gives the engine for a cloud run, and what it keeps to itself.
 */
class CloudClientTest extends CloudTestCase
{
    private const ENV_VALUE = 'SENTINELENV';

    private const LITERAL_SECRET = 'SENTINELHEADER';

    // As long as KEY, with the character that ends the SDK's own patterns near both ends.
    private const KEY_WITH_TILDES = 'vt_~SENTINEL~KEY1~45';

    // --- the engine processes ---

    public function testDispatchThenWaitThenResult(): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $test = $this->test($manager);

        $run = $test->cloud(self::KEY, ['us-east-1'])->dispatch();
        $submitted = $manager->getWrittenInput();
        $manager->setMockOutput(self::fixture('document-completed-passed.json'));

        $this->assertTrue($run->wait('90s')->result()->passed());
        $this->assertSame([
            ['--cloud', '--detach', '--progress', 'jsonl'],
            ['--cloud', '--attach', self::RUN_ID, '--output', 'json', '--progress', 'jsonl', '--cloud-timeout', '90s'],
        ], $manager->engineArguments());
        $this->assertSame($submitted, $manager->getWrittenInput(), 'wait() must read the definition that was submitted');
        $this->assertSame(1, $manager->engineVersionReads());
    }

    public function testStatusStartsOneProcessWithoutADefinition(): void
    {
        $manager = $this->engine(self::fixture('status-running.json'));

        $this->assertSame('running', $this->cloudRun($manager)->status());
        $this->assertSame([['--cloud-status', self::RUN_ID]], $manager->engineArguments());
        $this->assertSame('', $manager->getWrittenInput());
    }

    public function testStatusGetsTheKeyAndNoEnvValue(): void
    {
        $manager = $this->engine(self::fixture('status-running.json'));
        $manager->reportEnv(['VOLTTEST_API_KEY', 'VOLT_TEST_ENV_TOKEN']);

        $this->cloudRun($manager)->status();

        $this->assertSame(['VOLTTEST_API_KEY' => self::KEY, 'VOLT_TEST_ENV_TOKEN' => false], $manager->reportedEnv());
    }

    #[DataProvider('timeouts')]
    public function testWaitTimeout(Duration|string|int|null $timeout, string $expected): void
    {
        $manager = $this->engine(self::fixture('document-completed-passed.json'));
        $run = $this->cloudRun($manager);

        $timeout === null ? $run->wait() : $run->wait($timeout);

        $this->assertSame($expected, $manager->engineArguments()[0][8] ?? null);
    }

    /**
     * @return array<string, array{Duration|string|int|null, string}>
     */
    public static function timeouts(): array
    {
        return [
            'default' => [null, '30m'],
            'string' => ['1h30m', '1h30m'],
            'seconds' => [90, '90s'],
            'Duration' => [Duration::minutes(5), '5m'],
        ];
    }

    #[DataProvider('badTimeouts')]
    public function testWaitRefusesATimeoutBeforeAnyProcess(string|int $timeout): void
    {
        $manager = $this->engine('');

        try {
            $this->cloudRun($manager)->wait($timeout);
            $this->fail('wait() accepted ' . var_export($timeout, true));
        } catch (ConfigException $e) {
            $this->assertStringContainsString('wait() timeout', $e->getMessage());
        }
        $this->assertSame([], $manager->engineArguments());
    }

    /**
     * @return array<string, array{string|int}>
     */
    public static function badTimeouts(): array
    {
        return ['zero' => [0], 'negative' => [-5], 'zero string' => ['0s'], 'a flag' => ['--detach'], 'blank' => ['']];
    }

    public function testWaitCanBeCalledAgainAfterATimeout(): void
    {
        $manager = $this->engine(self::fixture('error-wait-timeout.json'), 2);
        $run = $this->cloudRun($manager);

        foreach (['before wait()', 'after a timeout'] as $when) {
            try {
                $run->result();
                $this->fail('result() returned ' . $when);
            } catch (VoltTestException $e) {
                $this->assertStringContainsString('call wait() first', $e->getMessage());
            }

            try {
                $run->wait();
                $this->fail('wait() returned');
            } catch (VoltTestException) {
            }
        }

        $manager->setMockOutput(self::fixture('document-completed-passed.json'));
        $manager->setMockExitCode(0);
        $this->assertTrue($run->wait()->result()->passed());
    }

    public function testEngineWithoutCloudModesIsRefused(): void
    {
        $reports = [
            'protocol_version 2' => '{"engine_version":"2.0.0","protocol_version":2,"supported_schema_versions":["1","2.0"]}',
            'no protocol_version' => '{"engine_version":"2.0.0","supported_schema_versions":["1","2.0"]}',
            'reports no protocol_version' => '{"engine_version":"2.0.0","protocol_version":"3","supported_schema_versions":["1","2.0"]}',
        ];
        foreach ($reports as $reported => $report) {
            $manager = $this->engine(self::fixture('receipt.json'));
            $manager->setMockEngineVersion(0, $report);
            $test = $this->test($manager);

            try {
                $test->cloud(self::KEY)->dispatch();
                $this->fail('An engine without cloud modes was started');
            } catch (ConfigException $e) {
                $this->assertStringContainsString('/opt/volt-test (version 2.0.0)', $e->getMessage());
                $this->assertStringContainsString($reported, $e->getMessage());
                $this->assertStringContainsString('protocol_version 3 or higher', $e->getMessage());
                $this->assertSame(UnsupportedByEngineException::class, $e::class);
                $this->assertStringEndsWith('Point VOLTTEST_BINARY or Engine::at() at one.' . self::oldestVersion(), $e->getMessage());
            }
            $this->assertFalse($manager->wasProcessStarted());

            // The same engine still runs local tests.
            $manager->setMockOutput(TestableProcessManager::PASSED_DOCUMENT . "\n");
            $this->assertTrue($test->run()->passed());
            $this->assertSame(1, $manager->engineVersionReads());
        }
    }

    // --- the API key ---

    public function testMissingKeyNamesThePageThatHasOne(): void
    {
        $this->setEnv('VOLTTEST_API_KEY', '');
        $test = $this->test($this->engine(''));

        foreach ([fn () => $test->cloud(), fn () => $test->cloud('')] as $call) {
            try {
                $call();
                $this->fail('cloud() accepted a missing key');
            } catch (ConfigException $e) {
                $this->assertStringStartsWith('cloud() needs a VoltTest Cloud API key: pass apiKey or set VOLTTEST_API_KEY', $e->getMessage());
                $this->assertStringEndsWith('https://volt-test.com/settings?tab=api_keys', $e->getMessage());
            }
        }
    }

    #[DataProvider('malformedKeys')]
    public function testMalformedKeyIsRefusedWithoutRepeatingIt(string $key): void
    {
        try {
            $this->test($this->engine(''))->cloud($key);
            $this->fail('cloud() accepted a malformed key');
        } catch (ConfigException $e) {
            $this->assertStringContainsString("starts with 'vt_'", $e->getMessage());
            $this->assertStringNotContainsString('SENTINEL', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedKeys(): array
    {
        return [
            'no prefix' => ['SENTINEL'],
            'line break' => ["vt_SENTINEL\n"],
            'space' => ['vt_SENTINEL x'],
            'prefix alone' => ['vt_'],
        ];
    }

    public function testKeyComesFromTheEnvironmentAndApiKeyWins(): void
    {
        $this->setEnv('VOLTTEST_API_KEY', 'vt_a');

        $this->assertSame('vt_a', $this->submittedEnv(fn (VoltTest $test) => $test->cloud(), ['VOLTTEST_API_KEY'])['VOLTTEST_API_KEY']);
        $this->assertSame('vt_b', $this->submittedEnv(fn (VoltTest $test) => $test->cloud('vt_b'), ['VOLTTEST_API_KEY'])['VOLTTEST_API_KEY']);
    }

    // --- env values ---

    public function testEnvValuesWinOverTheEnvironmentAndOthersStillPass(): void
    {
        $this->setEnv('VOLT_TEST_ENV_X', 'a');
        $this->setEnv('VOLT_TEST_ENV_Y', 'ambient');

        $env = $this->submittedEnv(
            fn (VoltTest $test) => $test->cloud(self::KEY, env: ['X' => 'b']),
            ['VOLT_TEST_ENV_X', 'VOLT_TEST_ENV_Y', 'VOLTTEST_SCHEMA_PREVIEW']
        );

        $this->assertSame(['VOLT_TEST_ENV_X' => 'b', 'VOLT_TEST_ENV_Y' => 'ambient', 'VOLTTEST_SCHEMA_PREVIEW' => '2.0'], $env);
        $this->assertSame('a', getenv('VOLT_TEST_ENV_X'));
    }

    /**
     * @param array<array-key, mixed> $env
     */
    #[DataProvider('badEnvs')]
    public function testBadEnvIsRefusedWithoutRepeatingAValue(array $env, string $message): void
    {
        try {
            $this->test($this->engine(''))->cloud(self::KEY, env: $env);
            $this->fail('cloud() accepted the env');
        } catch (ConfigException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertStringNotContainsString(self::ENV_VALUE, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function badEnvs(): array
    {
        return [
            'a list' => [[self::ENV_VALUE], 'entry 0 has no name'],
            'empty name' => [['' => self::ENV_VALUE], 'env names'],
            'name with =' => [['A=B' => self::ENV_VALUE], "'A=B'"],
            'number' => [['PORT' => 8080], "'PORT' must be a string, got int"],
            'null' => [['TOKEN' => null], "'TOKEN' must be a string, got null"],
            'NUL byte' => [['TOKEN' => self::ENV_VALUE . "\0x"], "'TOKEN' must not hold a NUL byte"],
        ];
    }

    // --- regions and the definition ---

    /**
     * @param array<array-key, mixed> $regions
     * @param array<string, int> $expected
     */
    #[DataProvider('regions')]
    public function testRegions(array $regions, array $expected): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $this->test($manager)->cloud(self::KEY, $regions)->dispatch();

        $config = self::definition($manager)['region_config'] ?? null;
        $this->assertIsArray($config);
        $this->assertSame($expected, array_column($config, 'weight', 'region'));
        $this->assertTrue(array_is_list($config));
        $this->assertSame(100, array_sum(array_column($config, 'weight')));
    }

    /**
     * @return array<string, array{array<array-key, mixed>, array<string, int>}>
     */
    public static function regions(): array
    {
        return [
            'one' => [['us-east-1'], ['us-east-1' => 100]],
            'two' => [['us-east-1', 'eu-west-1'], ['us-east-1' => 50, 'eu-west-1' => 50]],
            'three' => [['us-east-1', 'eu-west-1', 'ap-south-1'], ['us-east-1' => 34, 'eu-west-1' => 33, 'ap-south-1' => 33]],
            'percents' => [['us-east-1' => 70, 'eu-west-1' => 30], ['us-east-1' => 70, 'eu-west-1' => 30]],
        ];
    }

    public function testNoRegionsLeavesTheKeyOut(): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $this->test($manager)->cloud(self::KEY)->dispatch();

        $this->assertArrayNotHasKey('region_config', self::definition($manager));
    }

    /**
     * @param array<array-key, mixed> $regions
     */
    #[DataProvider('badRegions')]
    public function testBadRegionsAreRefusedBeforeAnyProcess(array $regions, string $message): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));

        try {
            $this->test($manager)->cloud(self::KEY, $regions)->dispatch();
            $this->fail('cloud() accepted the regions');
        } catch (ConfigException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertSame(0, $manager->engineVersionReads());
        $this->assertFalse($manager->wasProcessStarted());
    }

    /**
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function badRegions(): array
    {
        return [
            'under 100' => [['us-east-1' => 70, 'eu-west-1' => 20], 'must add up to 100, got 90'],
            'over 100' => [['us-east-1' => 70, 'eu-west-1' => 40], 'must add up to 100, got 110'],
            'zero' => [['us-east-1' => 100, 'eu-west-1' => 0], "'eu-west-1' must be a whole number of 1 or more, got 0"],
            'float' => [['us-east-1' => 100.0], 'got 100.0'],
            'string' => [['us-east-1' => '100'], "got '100'"],
            'blank code' => [[' '], 'has no region code'],
            'mixed' => [['us-east-1' => 50, 0 => 'eu-west-1'], "entry '0' has no region code"],
            'twice' => [['us-east-1', 'us-east-1'], "'us-east-1' twice"],
        ];
    }

    public function testDefinitionIsTheTestAndLeavesOutTheLocalTargetPlaceholder(): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://shop.example.com/');
        $this->on($manager, $test)->cloud(self::KEY, ['us-east-1'])->dispatch();

        $this->assertSame(
            ['target' => ['idle_timeout' => '30s'], 'region_config' => [['region' => 'us-east-1', 'weight' => 100]]],
            array_diff_key(self::definition($manager), $test->toArray())
        );
    }

    public function testDispatchLeavesTheTestAsItWas(): void
    {
        $json = '{"schema_version":"2.0","name":"Imported","virtual_users":1,"scenarios":[{"name":"S","steps":[{"name":"Buy",'
            . '"request":{"method":"POST","url":"https://example.com/","header":{},"body_type":"json","body_json":{"price":19.90,"id":12345678901234567890,"none":{},"list":[]}}}]}]}';
        $manager = $this->engine(self::fixture('receipt.json'));
        $test = $this->on($manager, VoltTest::fromJson($json));
        $before = $test->toJson();

        $client = $test->cloud(self::KEY, ['us-east-1', 'eu-west-1'], ['TOKEN' => self::ENV_VALUE]);
        $client->dispatch();

        $this->assertSame($before, $test->toJson());
        $body = '{"price":19.90,"id":12345678901234567890,"none":{},"list":[]}';
        $this->assertStringContainsString($body, $manager->getWrittenInput(), 'The body lost its number literals');
        $this->assertStringContainsString('"header": {}', $manager->getWrittenInput(), 'An empty object became a list');
        $this->assertStringContainsString('"region_config"', $manager->getWrittenInput());

        // The client holds the test as it was when cloud() was called.
        $test->setName('Renamed');
        $client->dispatch();
        $this->assertSame('Imported', self::definition($manager)['name']);
    }

    // --- secrets ---

    public function testSecretsAreNeverArguments(): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $manager->reportEnv(['VOLTTEST_API_KEY', 'VOLT_TEST_ENV_TOKEN']);
        $run = $this->secretClient($manager)->dispatch();
        $manager->setMockOutput(self::fixture('document-completed-passed.json'));
        $run->wait();
        $manager->setMockOutput(self::fixture('status-running.json'));
        $run->status();

        $arguments = (string) json_encode($manager->engineArguments());
        $this->assertCount(3, $manager->engineArguments());
        $this->assertNoSecret($arguments);
    }

    public function testEngineGetsTheSecretsInItsEnvironment(): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $manager->reportEnv(['VOLTTEST_API_KEY', 'VOLT_TEST_ENV_TOKEN']);
        $this->secretClient($manager)->dispatch();

        $this->assertSame(['VOLTTEST_API_KEY' => self::KEY, 'VOLT_TEST_ENV_TOKEN' => self::ENV_VALUE], $manager->reportedEnv());
        $this->assertStringNotContainsString('SENTINELKEY', $manager->getWrittenInput());
        $this->assertStringNotContainsString(self::ENV_VALUE, $manager->getWrittenInput());
    }

    public function testTestNeverHoldsTheKeyOrAnEnvValue(): void
    {
        $test = $this->test($this->engine(self::fixture('receipt.json')));
        $test->cloud(self::KEY, ['us-east-1'], ['TOKEN' => self::ENV_VALUE])->dispatch();

        $this->assertNoSecret($test->toJson() . var_export($test->toArray(), true));
    }

    public function testDumpsOfTheClientAndTheRunHideSecrets(): void
    {
        $client = $this->secretClient($this->engine(self::fixture('receipt.json')));
        $run = $client->dispatch();

        foreach ([$client, $run] as $object) {
            ob_start();
            var_dump($object);
            $this->assertNoSecret((string) ob_get_clean() . print_r($object, true));
        }
        $this->assertStringContainsString(self::RUN_ID, print_r($run, true));
    }

    public function testObjectsBehindTheClientAndTheRunHoldNoSecret(): void
    {
        // Past __debugInfo(), on the classes a user's code really has: no test double keeps a process.
        $test = VoltTest::create('T')->engine(\VoltTest\Engine::at('/nonexistent/volt-test'));
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $client = $test->cloud(self::KEY, env: ['TOKEN' => self::ENV_VALUE]);
        $run = new CloudRun(
            new \VoltTest\Cloud\CloudEngine(static fn (): \VoltTest\ProcessManager => new \VoltTest\ProcessManager('/nonexistent/volt-test')),
            new \VoltTest\Cloud\CloudReceipt(self::RUN_ID, self::TEST_ID, self::DASHBOARD_URL),
            '{}',
            ['VOLTTEST_API_KEY' => self::KEY, 'VOLT_TEST_ENV_TOKEN' => self::ENV_VALUE]
        );

        foreach ([[$client, fn () => $client->dispatch()], [$run, fn () => $run->wait()]] as [$object, $call]) {
            try {
                $call();
                $this->fail('The engine at /nonexistent ran');
            } catch (ConfigException) {
            }
            $this->assertStringNotContainsString('SENTINEL', print_r((array) $object, true) . var_export($object, true));
        }
    }

    public function testClientAndRunCannotBeSerialized(): void
    {
        $client = $this->secretClient($this->engine(self::fixture('receipt.json')));
        foreach ([$client, $client->dispatch()] as $object) {
            try {
                serialize($object);
                $this->fail($object::class . ' was serialized');
            } catch (\Exception $e) {
                $this->assertStringContainsString('not allowed', $e->getMessage());
            }
        }
    }

    public function testExceptionsHideSecrets(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            foreach (['error-authentication.json', 'error-config.json', 'error-stopped.json'] as $file) {
                $this->assertThrowsWithoutSecrets(
                    fn (): CloudRun => $this->secretClient($this->engine(self::fixture($file), 2))->dispatch()
                );
            }
            $this->assertThrowsWithoutSecrets(fn (): CloudRun => $this->secretClient($this->engine('', 2))->dispatch());

            $manager = $this->engine(self::fixture('receipt.json'));
            $run = $this->secretClient($manager)->dispatch();
            $manager->setMockOutput(self::fixture('error-wait-timeout.json'));
            $this->assertThrowsWithoutSecrets(fn (): CloudRun => $run->wait());
            $this->assertThrowsWithoutSecrets(fn (): string => $run->status());

            // An engine that can't be started: Symfony's exception holds the process and its environment.
            $broken = new class () extends TestableProcessManager {
                protected function newProcess(array $command): \Symfony\Component\Process\Process
                {
                    return new \Symfony\Component\Process\Process($command, '/nonexistent/directory');
                }
            };
            $broken->setMockEngineVersion(0, '{"protocol_version":3,"supported_schema_versions":["2.0"]}');
            $this->assertThrowsWithoutSecrets(fn (): CloudRun => $this->secretClient($broken)->dispatch());

            // An engine the version check refuses.
            foreach (['{"protocol_version":3,"supported_schema_versions":["1"]}', '{"protocol_version":2,"supported_schema_versions":["1","2.0"]}'] as $report) {
                $refused = $this->engine(self::fixture('receipt.json'));
                $refused->setMockEngineVersion(0, $report);
                $e = $this->assertThrowsWithoutSecrets(fn (): CloudRun => $this->secretClient($refused)->dispatch());
                $this->assertSame(UnsupportedByEngineException::class, $e::class);
            }

            // Thrown below ProcessManager::termSignal(), whose argument is the process.
            $this->assertThrowsWithoutSecrets(fn (): CloudRun => $this->secretClient($this->failingProcess('hasBeenSignaled'))->dispatch());

            // The key is checked first, so an env entry fails with a good key in the call.
            $test = $this->test($this->engine(''));
            $this->assertThrowsWithoutSecrets(fn (): CloudClient => $test->cloud(self::KEY, env: ['TOKEN' => self::ENV_VALUE, 'BAD' => 1]));
            $this->assertThrowsWithoutSecrets(fn (): CloudClient => $test->cloud(self::KEY . ' ', env: ['TOKEN' => self::ENV_VALUE]));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    /**
     * The engine takes the key out itself, but the SDK must not depend on it.
     */
    public function testTheKeyIsTakenOutOfTheResult(): void
    {
        $document = str_replace('"message":"b"', '"message":"GET https://example.com/?key=' . self::KEY . '"', self::fixture('document-completed-passed.json'));
        $run = $this->cloudRun($this->engine($document));
        $result = $run->wait()->result();

        $this->assertSame('GET https://example.com/?key=[REDACTED]', $result->errors[0]->message);
        ob_start();
        var_dump($run);
        $this->assertNoSecret((string) ob_get_clean() . $result->toJson() . print_r($result, true));
    }

    public function testAKeyThatJsonEscapesIsTakenOutAndTheDocumentStaysValid(): void
    {
        $key = 'vt_"SENTINEL\\x/y';
        $document = json_encode(['passed' => false, 'status' => 'completed', 'errors' => [['message' => "key {$key}, wrong"]]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $manager = $this->engine(self::fixture('receipt.json'));
        $run = $this->test($manager)->cloud($key)->dispatch();
        $manager->setMockOutput($document . "\n");
        $manager->setMockExitCode(1);
        $result = $run->wait()->result();

        $this->assertSame('key [REDACTED], wrong', $result->errors[0]->message);
        $this->assertNoSecret($result->toJson());
    }

    public function testTheKeyIsTakenOutOfExceptions(): void
    {
        $line = json_encode(['error' => ['type' => 'authentication', 'code' => 'UNAUTHORIZED', 'message' => 'bad key ' . self::KEY]]) . "\n";
        $stderr = 'refused ' . self::KEY . "\n";
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            foreach ([
                'an error line' => [$line, 2, '', 'bad key [REDACTED]'],
                'text on stderr' => ['', 2, $stderr, 'refused [REDACTED]'],
            ] as $case => [$stdout, $exit, $stderrText, $message]) {
                $manager = $this->engine(self::fixture('receipt.json'));
                $client = $this->secretClient($manager);
                $run = $client->dispatch();
                $manager->setMockOutput($stdout);
                $manager->setMockExitCode($exit);
                $manager->setMockStderr($stderrText);
                foreach ([fn (): CloudRun => $client->dispatch(), fn (): CloudRun => $run->wait(), fn (): string => $run->status()] as $call) {
                    $this->assertStringContainsString($message, $this->assertThrowsWithoutSecrets($call)->getMessage(), $case);
                }
            }

            // The two that hold a result.
            foreach ([['document-failed-no-verdict.json', 2], ['document-completed-passed.json', 3]] as [$file, $exit]) {
                $document = str_replace('"message":"b"', '"message":"' . self::KEY . '"', self::fixture($file));
                $run = $this->cloudRun($this->engine($document, $exit, $stderr));
                $e = $this->assertThrowsWithoutSecrets(fn (): CloudRun => $run->wait());
                $this->assertStringContainsString('refused [REDACTED]', $e->getMessage());
                $this->assertTrue($e instanceof RunFailedException || $e instanceof EngineException);
                $this->assertNoSecret((string) $e->result()?->toJson());
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    public function testTheKeyIsTakenOutOfAnAddress(): void
    {
        // A "?" or a "#" in the key ends the part of the address that is shown.
        foreach ([[self::KEY, '/p?...'], ['vt_SENTINEL?KEY12345', '...'], ['vt_SENTINEL#KEY12345', '...']] as [$key, $end]) {
            $message = $this->dispatchError("GET http://bob:PW9@h/{$key}/p?k={$key}: refused\n", $key);

            $this->assertStringContainsString("GET http://h/[REDACTED]{$end}: refused", $message);
            $this->assertNoPieceOfTheKey($message, $key);
        }
    }

    public function testNoPieceOfTheKeyStaysAtTheEndOfAShortenedLine(): void
    {
        foreach ([[6, self::KEY], [19, self::KEY], [6, self::KEY_WITH_TILDES]] as [$left, $key]) {
            // A line keeps its first 4000 bytes.
            $message = $this->dispatchError(str_repeat('x', 4000 - $left) . $key . "\nthe next line\n", $key);

            $this->assertStringContainsString("x[REDACTED]...\nthe next line", $message);
            $this->assertNoPieceOfTheKey($message, $key);
        }
    }

    public function testNoPieceOfTheKeyStaysAtTheStartOfAShortenedText(): void
    {
        foreach ([[6, self::KEY], [19, self::KEY], [6, self::KEY_WITH_TILDES]] as [$left, $key]) {
            // The whole text keeps its last 4000 bytes.
            $message = $this->dispatchError('refused ' . $key . "\n" . str_repeat('x', 3999 - $left) . "\n", $key);

            $this->assertStringContainsString("...[REDACTED]\nx", $message);
            $this->assertNoPieceOfTheKey($message, $key);
        }
    }

    public function testNoPieceOfTheKeyStaysWhenTheLineAndTheTextAreCutInIt(): void
    {
        // The line keeps the key up to $end, and then the text keeps it from $start.
        foreach ([[1, 19], [3, 18], [1, 7], [13, 19]] as [$start, $end]) {
            $line = str_repeat('x', 4000 - $end) . self::KEY . " refused\n";
            $message = $this->dispatchError($line . str_repeat('y', 4000 - strlen("...\n") - ($end - $start)) . "\n");

            $this->assertStringContainsString("...[REDACTED]...\ny", $message);
            $this->assertNoPieceOfTheKey($message);
        }
        // Not a piece of the key.
        $message = $this->dispatchError(str_repeat('x', 4001) . "\n" . str_repeat('y', 3988) . "\n");
        $this->assertStringContainsString("...xxxxxxxx...\ny", $message);
    }

    #[Group('posix-signals')]
    public function testTraceOfAFailedSignalForwardHidesSecrets(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('pcntl_signal') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Needs ext-pcntl and ext-posix');
        }
        $previous = ini_set('zend.exception_ignore_args', '0');

        try {
            // PHP gets SIGTERM once the engine runs; passing it on throws below send() and signalEngine().
            $this->assertThrowsWithoutSecrets(fn (): CloudRun => $this->secretClient($this->failingProcess('signal'))->dispatch());
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    // --- helpers ---

    /**
     * An engine whose Process throws from $method; for 'signal', PHP also gets SIGTERM once it started.
     */
    private function failingProcess(string $method): TestableProcessManager
    {
        $manager = new class ($method) extends TestableProcessManager {
            public function __construct(private readonly string $method)
            {
                parent::__construct();
            }

            protected function newProcess(array $command): Process
            {
                return new class ($command, $this->method) extends Process {
                    /** @param list<string> $command */
                    public function __construct(array $command, private readonly string $method)
                    {
                        parent::__construct($command);
                    }

                    /** @param array<string, string|\Stringable|false> $env */
                    public function start(?callable $callback = null, array $env = []): void
                    {
                        parent::start($callback, $env);
                        if ($this->method === 'signal') {
                            posix_kill((int) getmypid(), SIGTERM);
                        }
                    }

                    public function signal(int $signal): static
                    {
                        return $this->method === 'signal' ? throw new CloudException('signal failed') : parent::signal($signal);
                    }

                    public function hasBeenSignaled(): bool
                    {
                        return $this->method === 'hasBeenSignaled' ? throw new CloudException('status failed') : parent::hasBeenSignaled();
                    }
                };
            }
        };
        $manager->setMockEngineVersion(0, '{"protocol_version":3,"supported_schema_versions":["2.0"]}');
        if ($method === 'signal') {
            $manager->setMockSteps([['sleep_ms' => 10000]]);
        } else {
            $manager->setMockOutput(self::fixture('receipt.json'));
        }

        return $manager;
    }

    /**
     * A client of a test with a literal secret in a header, a key and an env value.
     */
    private function secretClient(TestableProcessManager $manager, string $key = self::KEY): CloudClient
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/')->header('Authorization', self::LITERAL_SECRET);

        return $this->on($manager, $test)->cloud($key, env: ['TOKEN' => self::ENV_VALUE]);
    }

    /**
     * @param callable(VoltTest): CloudClient $cloud
     * @param list<string> $names
     *
     * @return array<string, string|false>
     */
    private function submittedEnv(callable $cloud, array $names): array
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $manager->reportEnv($names);
        $cloud($this->test($manager))->dispatch();

        return $manager->reportedEnv();
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function definition(TestableProcessManager $manager): array
    {
        $definition = json_decode($manager->getWrittenInput(), true);
        self::assertIsArray($definition);

        return $definition;
    }

    private function assertThrowsWithoutSecrets(\Closure $call): VoltTestException
    {
        try {
            $call();
        } catch (VoltTestException $e) {
            $arguments = '';
            for ($error = $e; $error !== null; $error = $error->getPrevious()) {
                $text = $error->getMessage() . $error->getTraceAsString();
                // The SDK's frames only: getTraceAsString() cuts strings at 15 bytes, so the
                // arguments themselves are read, and this test's own frames hold the secrets.
                foreach ($error->getTrace() as $frame) {
                    if (str_starts_with($frame['class'] ?? '', 'VoltTest\\') || str_starts_with($frame['class'] ?? '', 'Symfony\\')) {
                        $arguments .= print_r($frame['args'] ?? [], true);
                    }
                }
                $this->assertNoSecret($text . $arguments);
            }
            $this->assertStringContainsString('SensitiveParameterValue', $arguments, 'The trace has no arguments to check');

            return $e;
        }
        $this->fail('Nothing was thrown');
    }

    /**
     * The message of a dispatch() with this key whose engine only wrote $stderr.
     */
    private function dispatchError(string $stderr, string $key = self::KEY): string
    {
        try {
            $this->secretClient($this->engine('', 2, $stderr), $key)->dispatch();
        } catch (EngineException $e) {
            return $e->getMessage();
        }
        $this->fail('Nothing was thrown');
    }

    private function assertNoPieceOfTheKey(string $text, string $key = self::KEY): void
    {
        for ($start = 0; $start <= strlen($key) - 6; $start++) {
            $this->assertStringNotContainsString(substr($key, $start, 6), $text);
        }
    }

    private function assertNoSecret(string $text): void
    {
        // Not the whole key: a trace cuts it short.
        $this->assertStringNotContainsString('SENTINEL', $text);
    }
}
