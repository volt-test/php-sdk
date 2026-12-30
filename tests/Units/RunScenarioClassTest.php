<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Tests\Scenarios\BaseScenario;
use Tests\Scenarios\BuyerScenario;
use Tests\Scenarios\CleanupScenario;
use Tests\Scenarios\FailingScenario;
use Tests\Scenarios\MemberScenario;
use Tests\Scenarios\OwnLoadScenario;
use Tests\Scenarios\PrivateScenario;
use Tests\Scenarios\RecordingScenario;
use Tests\Scenarios\RegionScenario;
use Tests\Scenarios\SecretRuns;
use Tests\Scenarios\SeedScenario;
use Tests\Scenarios\ShopperScenario;
use Tests\Scenarios\UploadScenario;
use Tests\Scenarios\WeightedScenario;
use Tests\Support\ChecksTraces;
use Tests\Support\EngineLookupEnvironment;
use Tests\Support\SavedEnv;
use Tests\Support\TestableProcessManager;
use VoltTest\Duration;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\UnsupportedByEngineException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;
use VoltTest\Threshold;
use VoltTest\VoltTest;

/**
 * Scenario::run(): the test it builds and what it refuses. No test here can send load: VOLTTEST_BINARY
 * names a missing file, which run() reports before it looks anywhere else, or PHP, which is no engine.
 */
class RunScenarioClassTest extends TestCase
{
    use ChecksTraces;
    use EngineLookupEnvironment;

    // Nothing listens on port 1.
    private const TARGET = 'http://127.0.0.1:1';

    private const PEM = "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n";

    private const HTTP_OPTIONS = 'timeout, idleTimeout, debug, followRedirects, maxRedirects, version, maxBodySize, discardBodies, '
        . 'connectTimeout, tlsHandshakeTimeout, responseHeaderTimeout';

    private const TLS_OPTIONS = 'insecureSkipVerify, minVersion, clientCert, clientKey, caCert';

    private const ANONYMOUS = 'VoltTest\Scenario@anonymous';

    private SavedEnv $phpEnv;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateEngineLookup();
        putenv('VOLTTEST_BINARY=' . $this->emptyPathDir() . '/no-engine');
        // Below a file, so the SDK can't install an engine either.
        $this->phpEnv = new SavedEnv();
        $this->phpEnv->set('COMPOSER_VENDOR_DIR', __FILE__ . '/vendor');
        RecordingScenario::$calls = [];
    }

    protected function tearDown(): void
    {
        $this->phpEnv->restore();
        $this->restoreEngineLookup();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    /**
     * @return array<string, array{\Closure(): mixed, string}>
     */
    public static function runsWithAPassword(): array
    {
        $load = Load::constant(virtualUsers: 1, duration: '1s');

        return [
            'a target that is refused' => [static fn () => BuyerScenario::run('b:PW9@h', $load), "got 'h'"],
            'a wrong option' => [static fn () => BuyerScenario::run('http://b:PW9@h', $load, http: ['maxRedirects' => -1]), 'maxRedirects'],
            'no engine' => [static fn () => BuyerScenario::run('http://b:PW9@h', $load), 'which is not an executable file'],
        ];
    }

    /**
     * @param \Closure(): mixed $run
     */
    #[DataProvider('runsWithAPassword')]
    public function testPasswordInTheTargetIsNotInTheTrace(\Closure $run, string $message): void
    {
        $this->assertStringContainsString($message, $this->assertThrowsWithoutShowing('PW9', $run)->getMessage());
    }

    // --- the test it builds ---

    /**
     * @return array<string, array{class-string<Scenario>, string, Load|null}>
     */
    public static function classes(): array
    {
        $load = Load::constant(virtualUsers: 3, duration: '1m', rampUp: '5s');

        return [
            'a class' => [BuyerScenario::class, 'Buyer', $load],
            'a name and a weight from configure(), and a data file next to the class' => [MemberScenario::class, 'Member of the shop', $load],
            'optional constructor arguments' => [ShopperScenario::class, 'Shopper', Load::rate(rps: 5, duration: '1m', preallocatedVirtualUsers: 2)],
            'upload files next to the class' => [UploadScenario::class, 'Upload', Load::stages()->rampTo(5, over: '1m')],
            'its own load' => [OwnLoadScenario::class, 'Nightly', null],
            'an anonymous class with a name' => [self::anonymous()::class, 'S', $load],
        ];
    }

    /**
     * @param class-string<Scenario> $class
     */
    #[DataProvider('classes')]
    public function testRunWritesATestWithOneScenario(string $class, string $name, ?Load $load): void
    {
        $alone = VoltTest::forScenario(
            $class,
            'https://shop.example.com',
            $load,
            ['timeout' => '10s', 'followRedirects' => false],
            ['insecureSkipVerify' => true, 'caCert' => self::PEM],
            ['p95 < 500ms', Threshold::errorRate(below: '1%')->abortOnFail()]
        );
        $built = VoltTest::create($name)->target('https://shop.example.com')
            ->http(timeout: '10s', followRedirects: false)
            ->tls(insecureSkipVerify: true, caCert: self::PEM)
            ->thresholds(['p95 < 500ms', Threshold::errorRate(below: '1%')->abortOnFail()])
            ->scenarios([$class => null]);
        if ($load !== null) {
            $built->load($load);
        }

        $this->assertSame($built->toJson(), $alone->toJson());
        $this->assertSame(self::engineInput($built), self::engineInput($alone));
        $definition = $alone->toArray();
        $this->assertSame($name, $definition['name']);
        $this->assertSame('2.0', $definition['schema_version']);
        $this->assertSame($name, self::scenario($alone)['name']);
    }

    public function testTheClassWeightIsLeftOut(): void
    {
        foreach ([WeightedScenario::class => Load::constant(1), OwnLoadScenario::class => null] as $class => $load) {
            $test = VoltTest::forScenario($class, self::TARGET, $load, [], [], []);

            $this->assertArrayNotHasKey('weight', self::scenario($test), $class);
        }
    }

    public function testHttpTlsAndThresholdsReachTheDefinition(): void
    {
        $test = VoltTest::forScenario(BuyerScenario::class, 'https://shop.example.com', Load::constant(2), [
            'timeout' => '10s',
            'idleTimeout' => Duration::seconds(20),
            'debug' => true,
            'followRedirects' => true,
            'maxRedirects' => 3,
            'version' => '1.1',
            'maxBodySize' => '4mib',
            'discardBodies' => true,
            'connectTimeout' => '1s',
            'tlsHandshakeTimeout' => '2s',
            'responseHeaderTimeout' => '3s',
        ], [
            'insecureSkipVerify' => true,
            'minVersion' => '1.3',
            'clientCert' => 'client.pem',
            'clientKey' => 'client-key.pem',
            'caCert' => 'ca.pem',
        ], ['p95 < 500ms']);

        $definition = $test->toArray();
        unset($definition['scenarios']);
        $this->assertSame([
            'schema_version' => '2.0',
            'name' => 'Buyer',
            'virtual_users' => 2,
            'http_timeout' => '10s',
            'http_debug' => true,
            'target' => ['url' => 'https://shop.example.com', 'idle_timeout' => '20s', 'base_url' => 'https://shop.example.com'],
            'thresholds' => ['p95 < 500ms', 'failed < 1'],
            'http' => [
                'follow_redirects' => true,
                'max_redirects' => 3,
                'version' => '1.1',
                'max_body_size' => '4mib',
                'discard_bodies' => true,
                'connect_timeout' => '1s',
                'tls_handshake_timeout' => '2s',
                'response_header_timeout' => '3s',
            ],
            'tls' => [
                'insecure_skip_verify' => true,
                'min_version' => '1.3',
                'client_cert' => 'client.pem',
                'client_key' => 'client-key.pem',
                'ca_cert' => 'ca.pem',
            ],
        ], $definition);
    }

    /**
     * The thresholds given to run(), and the ones the engine gets.
     *
     * @return array<string, array{list<string>, list<string>}>
     */
    public static function thresholdLists(): array
    {
        return [
            'none' => [[], ['failed < 1']],
            'an error limit' => [['error_rate < 5%'], ['error_rate < 5%']],
        ];
    }

    /**
     * @param list<string> $given
     * @param list<string> $written
     */
    #[DataProvider('thresholdLists')]
    public function testAnErrorLimitReplacesTheAddedOne(array $given, array $written): void
    {
        $test = VoltTest::forScenario(BuyerScenario::class, self::TARGET, Load::constant(1), [], [], $given);

        $this->assertSame($written, $test->toArray()['thresholds'] ?? null);
        $sent = json_decode(self::engineInput($test), true);
        $this->assertIsArray($sent);
        $this->assertSame($written, $sent['thresholds'] ?? null);
    }

    public function testNullMeansNotSet(): void
    {
        $nulls = static fn (string $method, string ...$without): array => array_fill_keys(
            array_diff(array_map(static fn (\ReflectionParameter $p): string => $p->getName(), self::options($method)), $without),
            null
        );

        // insecureSkipVerify takes no null.
        $test = self::forBuyer($nulls('http'), $nulls('tls', 'insecureSkipVerify'));

        $this->assertSame(self::forBuyer([], [])->toJson(), $test->toJson());
    }

    // --- run() itself ---

    public function testRunIsFinal(): void
    {
        $run = new \ReflectionMethod(Scenario::class, 'run');

        $this->assertTrue($run->isFinal(), 'A later argument would break a class that overrides run()');
        $this->assertTrue($run->isStatic());
        $this->assertTrue($run->isPublic());
        $this->assertSame(
            ['target', 'load', 'http', 'tls', 'thresholds', 'env', 'onProgress', 'printResult'],
            array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $run->getParameters())
        );
        $this->assertSame(1, $run->getNumberOfRequiredParameters());
    }

    public function testRunHasEveryHttpAndTlsOption(): void
    {
        foreach ([new \ReflectionMethod(Scenario::class, 'run'), new \ReflectionMethod(VoltTest::class, 'forScenario')] as $method) {
            $doc = (string) preg_replace('/\s+/', ' ', (string) $method->getDocComment());
            foreach (['http', 'tls'] as $argument) {
                $shape = implode(', ', array_map(
                    static fn (\ReflectionParameter $p): string => $p->getName() . '?: '
                        . str_replace(['?', 'VoltTest\\', '|null'], '', (string) $p->getType()),
                    self::options($argument)
                ));

                $this->assertNotSame('', $shape);
                $this->assertStringContainsString("@param array{{$shape}} \${$argument} ", $doc, $method->getName());
            }
        }
    }

    public function testRunTakesTheClassToTheEngineAndCreatesItOnce(): void
    {
        $this->assertStringStartsWith('VOLTTEST_BINARY is set to ', self::refusal(
            static fn () => RecordingScenario::run(self::TARGET, Load::constant(1), ['timeout' => '1s'], ['minVersion' => '1.3'], ['p95 < 1s'], ['TOKEN' => 'x'])
        ));

        $this->assertSame(['__construct', 'configure', 'steps'], RecordingScenario::$calls);
    }

    /**
     * Each argument reaches the part of the SDK that checks it.
     *
     * @return array<string, array{\Closure(): mixed, string}>
     */
    public static function refusedArguments(): array
    {
        $load = Load::constant(1);

        return [
            'target' => [static fn () => BuyerScenario::run('shop', $load), 'target.base_url must be an absolute http(s) URL'],
            'http' => [static fn () => BuyerScenario::run(self::TARGET, $load, http: ['maxRedirects' => 0]), 'http() maxRedirects must be 1 or more, got 0'],
            'tls' => [static fn () => BuyerScenario::run(self::TARGET, $load, tls: ['minVersion' => '1']), 'tls() minVersion must be'],
            'thresholds' => [static fn () => BuyerScenario::run(self::TARGET, $load, thresholds: ['p95']), 'thresholds[0]: '],
            'env' => [static fn () => BuyerScenario::run(self::TARGET, $load, env: ['A B' => 'x']), "run() env names may only hold letters, digits and '_', got 'A B'"],
        ];
    }

    /**
     * @param \Closure(): mixed $run
     */
    #[DataProvider('refusedArguments')]
    public function testEveryArgumentIsUsed(\Closure $run, string $message): void
    {
        $this->assertStringContainsString($message, self::refusal($run));
    }

    // --- the load ---

    public function testRunNeedsALoad(): void
    {
        $this->assertSame(
            'Tests\Scenarios\RecordingScenario::run() needs a load: pass load:, or call $c->load() in configure()',
            self::refusal(static fn () => RecordingScenario::run(self::TARGET))
        );
        $this->assertSame(['__construct', 'configure'], RecordingScenario::$calls);
    }

    public function testAnOwnLoadNeedsNoLoadArgument(): void
    {
        $test = VoltTest::forScenario(OwnLoadScenario::class, self::TARGET, null, [], [], []);

        $this->assertSame(['type' => 'constant', 'duration' => '1m', 'virtual_users' => 2], self::scenario($test)['load']);
        $this->assertSame('5s', self::scenario($test)['start_at']);
        $this->assertArrayNotHasKey('virtual_users', $test->toArray());
        $this->assertStringStartsWith('VOLTTEST_BINARY is set to ', self::refusal(static fn () => OwnLoadScenario::run(self::TARGET)));
    }

    public function testALoadNextToAnOwnLoadIsRefused(): void
    {
        $this->assertSame(
            'Tests\Scenarios\OwnLoadScenario::run(): the class sets its own load; leave out load:, or remove $c->load() from configure()',
            self::refusal(static fn () => OwnLoadScenario::run(self::TARGET, Load::constant(1)))
        );
    }

    /**
     * @return array<string, array{class-string<Scenario>, string}>
     */
    public static function classesOutsideTheLoad(): array
    {
        $ownLoad = new class () extends Scenario {
            public function configure(ScenarioConfig $c): void
            {
                $c->runOnce()->load(Load::constant(virtualUsers: 1, duration: '1m'));
            }

            public function steps(Steps $s): void
            {
            }
        };

        return [
            'runOnce()' => [SeedScenario::class, 'Tests\Scenarios\SeedScenario'],
            'teardown()' => [CleanupScenario::class, 'Tests\Scenarios\CleanupScenario'],
            'runOnce() with a load of its own' => [$ownLoad::class, self::ANONYMOUS],
        ];
    }

    /**
     * @param class-string<Scenario> $class
     */
    #[DataProvider('classesOutsideTheLoad')]
    public function testASetupOrTeardownClassCannotRunAlone(string $class, string $label): void
    {
        $message = $label . "::run(): a runOnce() or teardown() scenario can't run alone; "
            . 'pass it to scenarios() next to a scenario that runs under load';

        $this->assertSame($message, self::refusal(static fn () => $class::run(self::TARGET)), 'without load:');
        $this->assertSame($message, self::refusal(static fn () => $class::run(self::TARGET, Load::constant(1))), 'with load:');
    }

    // --- classes that can't be created ---

    public function testRunPointsToScenariosForConstructorArguments(): void
    {
        $this->assertSame(
            "Tests\Scenarios\RegionScenario::run(): Tests\Scenarios\RegionScenario can't be created from its name, "
                . 'because its constructor needs $region; use VoltTest::create() and scenarios([new RegionScenario(...)])',
            self::refusal(static fn () => RegionScenario::run(self::TARGET, Load::constant(1)))
        );
        $this->assertSame(
            "Tests\Scenarios\PrivateScenario::run(): Tests\Scenarios\PrivateScenario can't be created from its name, "
                . 'because its constructor is not public; use VoltTest::create() and scenarios([new PrivateScenario(...)])',
            self::refusal(static fn () => PrivateScenario::run(self::TARGET, Load::constant(1)))
        );
    }

    public function testAnAbstractClassIsRefused(): void
    {
        foreach ([Scenario::class, BaseScenario::class] as $class) {
            $this->assertSame(
                "{$class}::run(): {$class} is abstract; call run() on a class that extends it",
                self::refusal(static fn () => $class::run(self::TARGET, Load::constant(1)))
            );
        }
    }

    public function testAnExceptionFromAConstructorIsNotHidden(): void
    {
        $this->expectExceptionObject(new \DomainException('no shop is configured'));

        FailingScenario::run(self::TARGET, Load::constant(1));
    }

    // --- anonymous classes ---

    public function testAnAnonymousClassRunsUnderItsName(): void
    {
        $scenario = self::anonymous();

        $this->assertStringStartsWith('VOLTTEST_BINARY is set to ', self::refusal(static fn () => $scenario::run(self::TARGET, Load::constant(1))));
    }

    public function testMessagesForAnAnonymousClassHoldNoPath(): void
    {
        $unnamed = new class () extends Scenario {
            public function steps(Steps $s): void
            {
                throw new \LogicException('steps() ran before the name was checked');
            }
        };
        $withArgument = new class ('de') extends Scenario {
            public function __construct(public readonly string $region)
            {
            }

            public function steps(Steps $s): void
            {
            }
        };
        $load = Load::constant(1);

        $this->assertSame(
            self::ANONYMOUS . '::run(): an anonymous class has no name of its own; set one with $c->name() in configure()',
            self::refusal(static fn () => $unnamed::run(self::TARGET, $load))
        );
        $this->assertSame(
            self::ANONYMOUS . '::run() needs a load: pass load:, or call $c->load() in configure()',
            self::refusal(static fn () => $unnamed::run(self::TARGET))
        );
        $this->assertSame(
            self::ANONYMOUS . '::run(): ' . self::ANONYMOUS . " can't be created from its name, because its constructor needs \$region; "
                . 'use VoltTest::create() and pass the object to scenarios()',
            self::refusal(static fn () => $withArgument::run(self::TARGET, $load))
        );
    }

    // --- http: and tls: ---

    /**
     * @return array<string, array{array<array-key, mixed>, array<array-key, mixed>, string}>
     */
    public static function badOptions(): array
    {
        $http = "run() http has no option '%s'; it takes " . self::HTTP_OPTIONS;
        $tls = "run() tls has no option '%s'; it takes " . self::TLS_OPTIONS;
        $list = 'run() %s must map option names to values; entry %d has no name';

        return [
            'an unknown http option' => [['tiemout' => '10s'], [], sprintf($http, 'tiemout')],
            'an http option in another case' => [['Timeout' => '10s'], [], sprintf($http, 'Timeout')],
            'an http option by its definition key' => [['max_redirects' => 3], [], sprintf($http, 'max_redirects')],
            'a tls option in http' => [['minVersion' => '1.3'], [], sprintf($http, 'minVersion')],
            'an empty http option name' => [['' => '10s'], [], sprintf($http, '')],
            'an unknown http option after a good one' => [['timeout' => '10s', 'tiemout' => '10s'], [], sprintf($http, 'tiemout')],
            'an unknown tls option' => [[], ['insecure' => true], sprintf($tls, 'insecure')],
            'an http option in tls' => [[], ['timeout' => '10s'], sprintf($tls, 'timeout')],
            'an http list' => [['10s'], [], sprintf($list, 'http', 0)],
            'an http entry without a name after a good one' => [['timeout' => '10s', 5 => '20s'], [], sprintf($list, 'http', 5)],
            'a tls list, which PHP would read as insecureSkipVerify' => [[], [true], sprintf($list, 'tls', 0)],
            'http before tls' => [['tiemout' => '10s'], ['insecure' => true], sprintf($http, 'tiemout')],
        ];
    }

    /**
     * @param array<array-key, mixed> $http
     * @param array<array-key, mixed> $tls
     */
    #[DataProvider('badOptions')]
    public function testUnknownHttpAndTlsOptionsAreRefused(array $http, array $tls, string $message): void
    {
        $this->assertSame($message, self::refusal(static fn () => self::forBuyer($http, $tls)));
    }

    /**
     * Every option with each kind of value it doesn't take, "false" for a bool among them.
     *
     * @return iterable<string, array{string, string, mixed, string}>
     */
    public static function wrongTypes(): iterable
    {
        $duration = Duration::class . '|string';
        $types = [
            'http' => [
                'timeout' => $duration, 'idleTimeout' => $duration, 'debug' => 'bool', 'followRedirects' => 'bool', 'maxRedirects' => 'int',
                'version' => 'string', 'maxBodySize' => 'string', 'discardBodies' => 'bool', 'connectTimeout' => $duration,
                'tlsHandshakeTimeout' => $duration, 'responseHeaderTimeout' => $duration,
            ],
            'tls' => ['insecureSkipVerify' => 'bool', 'minVersion' => 'string', 'clientCert' => 'string', 'clientKey' => 'string', 'caCert' => 'string'],
        ];
        $stringable = new class () implements \Stringable {
            public function __toString(): string
            {
                return '10s';
            }
        };
        $values = [
            'string' => 'false', 'int' => 1, 'float' => 2.0, 'bool' => false, 'array' => ['x'], 'stdClass' => new \stdClass(),
            'Stringable@anonymous' => $stringable, Duration::class => Duration::seconds(1),
        ];
        foreach ($types as $argument => $options) {
            foreach ($options as $option => $type) {
                foreach ($values as $given => $value) {
                    if (! in_array($given, explode('|', $type), true)) {
                        yield "{$argument} {$option}, {$given}" => [$argument, $option, $value, "{$type}, got {$given}"];
                    }
                }
            }
        }
        yield 'tls insecureSkipVerify, null' => ['tls', 'insecureSkipVerify', null, 'bool, got null'];
    }

    #[DataProvider('wrongTypes')]
    public function testAnOptionOfAnotherTypeIsRefused(string $argument, string $option, mixed $value, string $types): void
    {
        $given = [$option => $value];

        $this->assertSame(
            "run() {$argument} option '{$option}' must be of type {$types}",
            self::refusal(static fn () => $argument === 'http' ? self::forBuyer($given, []) : self::forBuyer([], $given))
        );
    }

    // --- the order of the checks ---

    public function testABadArgumentIsReportedBeforeTheClassIsUsed(): void
    {
        $env = ['TOKEN' => 1];
        $http = ['tiemout' => '1s'];
        $tls = ['insecureSkipVerify' => 'false'];
        // No load and, for the first class, an exception in the constructor: both would be reported later.
        foreach ([FailingScenario::class, RecordingScenario::class, Scenario::class] as $class) {
            $this->assertSame("run() env 'TOKEN' must be a string, got int", self::refusal(static fn () => $class::run('shop', null, $http, $tls, env: $env)));
            $this->assertStringStartsWith("run() http has no option 'tiemout'", self::refusal(static fn () => $class::run('shop', null, $http, $tls)));
            $this->assertStringStartsWith("run() tls option 'insecureSkipVerify'", self::refusal(static fn () => $class::run('shop', tls: $tls)));
        }

        $this->assertSame([], RecordingScenario::$calls);
    }

    /**
     * In each row, everything after the argument it names is wrong too.
     *
     * @return array<string, array{class-string<Scenario>, string, Load, array{maxRedirects?: int}, array{minVersion?: string}, list<string>, string}>
     */
    public static function wrongValues(): array
    {
        $load = Load::constant(1);
        $noSteps = Load::stages();
        $http = ['maxRedirects' => 0];
        $tls = ['minVersion' => '1'];

        return [
            'the class first' => [SeedScenario::class, 'shop', $noSteps, $http, $tls, ['p95'], 'Tests\Scenarios\SeedScenario::run(): a runOnce() or teardown() scenario'],
            'then target' => [BuyerScenario::class, 'shop', $noSteps, $http, $tls, ['p95'], 'target.base_url must be an absolute http(s) URL'],
            'then load' => [BuyerScenario::class, self::TARGET, $noSteps, $http, $tls, ['p95'], 'Load::stages() needs at least one rampTo() or hold() step'],
            'then http' => [BuyerScenario::class, self::TARGET, $load, $http, $tls, ['p95'], 'http() maxRedirects must be 1 or more, got 0'],
            'then tls' => [BuyerScenario::class, self::TARGET, $load, [], $tls, ['p95'], 'tls() minVersion must be'],
            'then thresholds' => [BuyerScenario::class, self::TARGET, $load, [], [], ['p95'], 'thresholds[0]: '],
        ];
    }

    /**
     * @param class-string<Scenario> $class
     * @param array{maxRedirects?: int} $http
     * @param array{minVersion?: string} $tls
     * @param list<string> $thresholds
     */
    #[DataProvider('wrongValues')]
    public function testWrongValuesAreReportedInOrder(string $class, string $target, Load $load, array $http, array $tls, array $thresholds, string $message): void
    {
        $this->expectException(VoltTestException::class);
        $this->expectExceptionMessage($message);

        VoltTest::forScenario($class, $target, $load, $http, $tls, $thresholds);
    }

    // --- secrets ---

    /**
     * @param \Closure(): mixed $run
     * @param non-empty-string $message
     */
    #[DataProviderExternal(SecretRuns::class, 'all')]
    public function testTlsValuesStayOutOfTraces(\Closure $run, string $message): void
    {
        $thrown = $this->assertThrowsWithoutShowing(SecretRuns::SECRET, $run);

        $this->assertStringStartsWith($message, $thrown->getMessage());
    }

    public function testEnvValuesStayOutOfTracesWhenThereIsNoEngine(): void
    {
        $missing = $this->assertThrowsWithoutShowing(SecretRuns::SECRET, SecretRuns::withoutAnEngine(...));
        $this->assertStringStartsWith('VOLTTEST_BINARY is set to ', $missing->getMessage());

        // PHP answers --version with its own version, so the SDK refuses it after it has the env values.
        putenv('VOLTTEST_BINARY=' . PHP_BINARY);
        $php = $this->assertThrowsWithoutShowing(SecretRuns::SECRET, SecretRuns::withoutAnEngine(...));
        $this->assertSame(UnsupportedByEngineException::class, $php::class);
    }

    // --- helpers ---

    private static function anonymous(): Scenario
    {
        return new class () extends Scenario {
            public function configure(ScenarioConfig $c): void
            {
                $c->name('S');
            }

            public function steps(Steps $s): void
            {
                $s->step('Home')->get('/');
            }
        };
    }

    /**
     * The test BuyerScenario::run() runs with these options.
     *
     * @param array<array-key, mixed> $http
     * @param array<array-key, mixed> $tls
     */
    private static function forBuyer(array $http, array $tls): VoltTest
    {
        // @phpstan-ignore argument.type, argument.type
        return VoltTest::forScenario(BuyerScenario::class, self::TARGET, Load::constant(1), $http, $tls, []);
    }

    /**
     * @return list<\ReflectionParameter>
     */
    private static function options(string $method): array
    {
        return (new \ReflectionMethod(VoltTest::class, $method))->getParameters();
    }

    /**
     * What the engine reads on stdin for the test.
     */
    private static function engineInput(VoltTest $test): string
    {
        $manager = new TestableProcessManager();
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $manager);
        $test->run();
        self::assertNotSame('', $manager->getWrittenInput());

        return $manager->getWrittenInput();
    }

    /**
     * The only scenario of the test, as written.
     *
     * @return array<string, mixed>
     */
    private static function scenario(VoltTest $test): array
    {
        $scenarios = $test->toArray()['scenarios'];
        self::assertIsArray($scenarios);
        self::assertCount(1, $scenarios);
        self::assertIsArray($scenarios[0]);

        /** @var array<string, mixed> */
        return $scenarios[0];
    }

    /**
     * The message of the ConfigException $call throws.
     *
     * @param \Closure(): mixed $call
     */
    private static function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (ConfigException $e) {
            self::assertStringNotContainsString("\0", $e->getMessage());
            self::assertStringNotContainsString(basename(__FILE__), $e->getMessage());

            return $e->getMessage();
        }
        self::fail('Nothing was refused');
    }
}
