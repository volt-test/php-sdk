<?php

namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Scenarios\BuyerScenario;
use Tests\Scenarios\ClosureScenario;
use Tests\Scenarios\MemberScenario;
use Tests\Scenarios\RegionScenario;
use Tests\Scenarios\SecretRuns;
use Tests\Scenarios\Shared\LoginSteps;
use Tests\Scenarios\ShopperScenario;
use Tests\Scenarios\UploadScenario;
use Tests\Scenarios\VisitorScenario;
use Tests\Support\ChecksTraces;
use Tests\Support\LocalServer;
use Tests\Support\SavedEnv;
use VoltTest\Data\Data;
use VoltTest\Engine;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Result\Progress;
use VoltTest\Result\Result;
use VoltTest\Result\StepResult;
use VoltTest\Result\ThresholdResult;
use VoltTest\Scenario;
use VoltTest\Steps;
use VoltTest\VoltTest;

/**
 * Real runs of the engine Composer installed in vendor/bin, against a local `php -S` server that logs
 * each request's target: scenario classes and an inline scenario in one test, and where data and
 * upload files come from.
 */
#[Group('engine-smoke')]
class EngineScenarioClassSmokeTest extends TestCase
{
    use ChecksTraces;

    private LocalServer $server;

    private SavedEnv $phpEnv;

    private string $cwd;

    private ?string $dir = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cwd = (string) getcwd();
        $this->phpEnv = new SavedEnv();

        $this->server = new LocalServer();
        $this->server->start();
    }

    protected function tearDown(): void
    {
        $this->phpEnv->restore();
        chdir($this->cwd);
        if ($this->dir !== null) {
            rmdir($this->dir);
        }
        $this->server->stop();
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testClassAndInlineScenariosShareTheLoad(): void
    {
        $test = VoltTest::create('Scenario classes')->engine(self::engine())->target($this->server->url());
        // The engine picks a scenario by weight for each iteration. With more than a hundred
        // iterations and near-equal weights, none is left out by chance.
        $test->load(Load::constant(virtualUsers: 3, duration: '2s'));
        $test->scenarios([BuyerScenario::class => 34, VisitorScenario::class => 33]);
        $test->scenario('Admin', weight: 33)->thinkTime('10ms')->step('Dashboard')->get('/admin')->checkStatus(200);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertTrue($result->passed());
        $this->assertCount(3, $result->scenarios);
        foreach (['Buyer' => ['Home', 'Cart'], 'Visitor' => ['Home'], 'Admin' => ['Dashboard']] as $scenario => $steps) {
            foreach ($steps as $step) {
                $this->assertGreaterThan(0, $result->scenario($scenario)->step($step)->requests, "{$scenario}, {$step}");
            }
        }
    }

    /**
     * @return array<string, array{class-string<Scenario>|Scenario, string}>
     */
    public static function dataFiles(): array
    {
        return [
            'CSV' => [ShopperScenario::class, 'csv-user@example.com'],
            'JSON' => [new ShopperScenario(Data::json('users.json')), 'json-user@example.com'],
        ];
    }

    /**
     * @param class-string<Scenario>|Scenario $scenario
     */
    #[DataProvider('dataFiles')]
    public function testADataFileIsReadFromTheClassFolder(string|Scenario $scenario, string $email): void
    {
        $this->inEmptyDir();
        $test = VoltTest::create('Data next to the class')->engine(self::engine())->target($this->server->url());
        $test->load(Load::constant(virtualUsers: 1, duration: '1s'))->scenarios([$scenario]);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertTrue($result->passed());
        $this->assertSame([$email], $this->emails());
        $this->assertStringNotContainsString('users.', $result->toJson(), 'The result names the data file');
    }

    public function testUploadsAreReadFromTheClassFolder(): void
    {
        $this->inEmptyDir();
        $test = VoltTest::create('Uploads next to the class')->engine(self::engine())->target($this->server->url());
        $test->load(Load::constant(virtualUsers: 1, duration: '1s'))->scenarios([UploadScenario::class]);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertTrue($result->passed());
        $this->assertSame(0, $result->summary->failedRequests);
        $file = __DIR__ . '/Scenarios/avatar.txt';
        $sent = ['size' => filesize($file), 'sha256' => hash_file('sha256', $file)];
        $this->assertSame([
            'step' => ['doc' => ['filename' => 'avatar.txt', 'content_type' => 'application/octet-stream'] + $sent],
            'group' => [1 => ['filename' => 'copy.txt', 'content_type' => 'text/plain'] + $sent],
        ], $this->uploads());
        $this->assertStringNotContainsString('avatar.txt', $result->toJson(), 'The result names the upload file');
    }

    public function testIncludedStepNamesAreInTheResult(): void
    {
        $this->inEmptyDir();
        $include = static fn (Steps $s) => $s->include(LoginSteps::class, prefix: 'Auth');
        $test = VoltTest::create('Shared steps')->engine(self::engine())->target($this->server->url());
        $test->load(Load::constant(virtualUsers: 2, duration: '2s'))->scenarios([new ClosureScenario($include, 'Class')]);
        $test->scenario('Inline')->thinkTime('10ms')->steps($include);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertTrue($result->passed());
        $this->assertSame(0, $result->summary->failedRequests);
        foreach (['Class', 'Inline'] as $scenario) {
            $steps = $result->scenario($scenario)->steps;
            $this->assertSame(['Auth: Login', 'Auth: Poll'], array_map(static fn (StepResult $step): string => $step->name, $steps), $scenario);
            foreach ($steps as $step) {
                $this->assertGreaterThan(0, $step->requests, "{$scenario}, {$step->name}");
            }
        }
        $file = __DIR__ . '/Scenarios/Shared/proof.txt';
        $this->assertSame(['shared' => ['proof' => [
            'filename' => 'proof.txt',
            'content_type' => 'application/octet-stream',
            'size' => filesize($file),
            'sha256' => hash_file('sha256', $file),
        ]]], $this->uploads());
        $this->assertStringNotContainsString('proof.txt', $result->toJson(), 'The result names the upload file');
    }

    public function testAResultIsFoundByClassOnTheRealEngine(): void
    {
        $test = VoltTest::create('Results by class')->engine(self::engine())->target($this->server->url());
        $test->load(Load::constant(virtualUsers: 3, duration: '2s'));
        $test->scenarios([BuyerScenario::class, new RegionScenario('de'), new RegionScenario('fr')]);

        $result = $test->run();

        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertSame('completed', $result->status);
        $this->assertSame($result->scenario('Buyer'), $result->scenario(BuyerScenario::class));
        $this->assertGreaterThan(0, $result->scenario(BuyerScenario::class)->iterations);
        $this->assertStringNotContainsString('Scenario', $result->toJson(), 'The result document names a class');
        $this->expectExceptionObject(new VoltTestException(
            "Tests\Scenarios\RegionScenario was used for 2 scenarios; pass the name of one: 'Region de', 'Region fr'."
        ));
        $result->scenario(RegionScenario::class);
    }

    public function testRunOneClassAgainstTheRealEngine(): void
    {
        $this->useInstalledEngine();
        $this->inEmptyDir();
        $windows = [];
        $run = static function (string $target) use (&$windows): Result {
            return MemberScenario::run(
                target: $target,
                // Long enough for an OS that takes a second or two to refuse a connection.
                load: Load::constant(virtualUsers: 1, duration: '3s'),
                http: ['timeout' => '5s'],
                thresholds: ['error_rate < 1%'],
                env: ['TOKEN' => 'SENTINELTOKEN'],
                onProgress: static function (Progress $p) use (&$windows): void {
                    $windows[] = $p;
                }
            );
        };

        $result = $run($this->server->url());

        $this->assertTrue($result->passed());
        $this->assertCount(1, $result->scenarios);
        $this->assertSame('Member of the shop', $result->scenario(MemberScenario::class)->name);
        $this->assertGreaterThan(0, $result->scenario(MemberScenario::class)->step('Buy')->requests);
        $this->assertSame(0, $result->summary->failedRequests);
        $this->assertNotEmpty($windows);
        $this->assertSame(['csv-user@example.com&token=SENTINELTOKEN'], $this->emails());
        $this->assertStringNotContainsString('SENTINEL', $result->toJson());
        $this->assertStringNotContainsString('users.csv', $result->toJson(), 'The result names the data file');

        // Nothing listens on port 1.
        $broken = $run('http://127.0.0.1:1');

        $this->assertFalse($broken->passed());
        $this->assertGreaterThan(0, $broken->summary->failedRequests);
        $this->assertStringNotContainsString('SENTINEL', $broken->toJson());
    }

    public function testRunWithoutThresholdsGetsTheAddedErrorLimit(): void
    {
        $this->useInstalledEngine();

        $result = BuyerScenario::run($this->server->url(), Load::constant(virtualUsers: 1));

        $this->assertTrue($result->passed());
        $this->assertGreaterThan(0, $result->summary->requests);
        $this->assertSame([['failed < 1', true, 0.0]], array_map(
            static fn (ThresholdResult $threshold): array => [$threshold->expr, $threshold->passed, $threshold->actual],
            $result->thresholds
        ));
    }

    public function testRunPrintsItsResultUnderTheNameOfTheScenario(): void
    {
        $process = new Process(
            [PHP_BINARY, __DIR__ . '/fixtures/class-runs.php', dirname(__DIR__) . '/vendor/autoload.php', $this->server->url()],
            env: ['VOLTTEST_BINARY' => self::engine()->binaryPath()]
        );
        $process->setTimeout(60);
        $process->run();

        $this->assertSame('', $process->getErrorOutput());
        $this->assertSame(0, $process->getExitCode());
        // No namespace, and not the file path that PHP puts in the name of an anonymous class. The
        // fourth run has printResult: false.
        preg_match_all('/^\S.*$/m', $process->getOutput(), $lines);
        $this->assertSame(['Buyer: Passed', 'Visitor: Passed', 'Night shift: Passed'], $lines[0], $process->getOutput());
    }

    public function testTheTlsOptionsOfRunReachTheRealEngine(): void
    {
        $this->useInstalledEngine();

        // The SDK leaves PEM checks to the engine, so this certificate reaches it.
        $this->expectException(EngineException::class);
        $this->expectExceptionMessage('tls.ca_cert');

        BuyerScenario::run(
            $this->server->url(),
            Load::constant(virtualUsers: 1, duration: '1s'),
            tls: ['caCert' => "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n"]
        );
    }

    public function testAnExceptionFromOnProgressShowsNoEnvValue(): void
    {
        $this->useInstalledEngine();
        $url = $this->server->url();

        $thrown = $this->assertThrowsWithoutShowing(SecretRuns::SECRET, static fn () => SecretRuns::throwInOnProgress($url));

        $this->assertSame('from onProgress', $thrown->getMessage());
    }

    public function testAnImportedTestRunsFromItsDataContent(): void
    {
        $this->inEmptyDir();
        $test = VoltTest::fromJson(json_encode([
            'schema_version' => '2.0',
            'name' => 'Imported with its data',
            'virtual_users' => 1,
            'duration' => '1s',
            'scenarios' => [[
                'name' => 'Buyer',
                'data_config' => [
                    'data_source' => 'users.csv',
                    'data_format' => 'csv',
                    'has_header' => true,
                    'mode' => 'sequential',
                    'data_content' => base64_encode("email\nstored-user@example.com\n"),
                ],
                'think_time' => '10ms',
                'steps' => [['name' => 'Buy', 'request' => ['method' => 'GET', 'url' => $this->server->url() . '/buy?email=${email}']]],
            ]],
        ], JSON_THROW_ON_ERROR))->engine(self::engine());

        $this->assertTrue($test->run()->passed());
        $this->assertSame(['stored-user@example.com'], $this->emails());
    }

    /**
     * Makes Scenario::run(), which takes no engine, use the one Composer installed.
     */
    private function useInstalledEngine(): void
    {
        $this->phpEnv->set('VOLTTEST_BINARY', self::engine()->binaryPath());
    }

    /**
     * Makes a new, empty directory the current one.
     */
    private function inEmptyDir(): void
    {
        $dir = sys_get_temp_dir() . '/volt-test-no-data-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir));
        $this->dir = (string) realpath($dir);
        $this->assertTrue(chdir($this->dir));
        $this->assertFileDoesNotExist('users.csv');
        $this->assertFileDoesNotExist('users.json');
        $this->assertFileDoesNotExist('avatar.txt');
        $this->assertFileDoesNotExist('proof.txt');
    }

    /**
     * The files of the requests to /multipart as the server got them, by their form field 'from'. All
     * requests with the same 'from' must have the same files.
     *
     * @return array<string, mixed>
     */
    private function uploads(): array
    {
        $log = $this->server->logFile();
        $this->assertNotNull($log);
        clearstatcache(true, $log);
        preg_match_all('/^multipart: (.*?)\r?$/m', (string) file_get_contents($log), $matches);
        $uploads = [];
        foreach ($matches[1] as $json) {
            $request = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $this->assertIsArray($request);
            $this->assertIsArray($request['fields'] ?? null);
            $from = $request['fields']['from'] ?? null;
            $this->assertIsString($from);
            $files = $request['files'] ?? null;
            $this->assertSame($uploads[$from] ?? $files, $files);
            $uploads[$from] = $files;
        }

        return $uploads;
    }

    /**
     * The different e-mails in the requests to /buy.
     *
     * @return list<string>
     */
    private function emails(): array
    {
        $log = $this->server->logFile();
        $this->assertNotNull($log);
        clearstatcache(true, $log);
        preg_match_all('/^request: GET \/buy\?email=(\S*?)\r?$/m', (string) file_get_contents($log), $matches);

        return array_values(array_unique(array_map(rawurldecode(...), $matches[1])));
    }

    /**
     * The engine Composer installed. Fails rather than skips, so a CI job without it can't pass.
     */
    private static function engine(): Engine
    {
        $path = dirname(__DIR__) . '/vendor/bin/' . (PHP_OS_FAMILY === 'Windows' ? 'volt-test.exe' : 'volt-test');
        if (! is_file($path)) {
            self::fail("No engine at {$path}: run composer install to download the engine");
        }

        return Engine::at($path);
    }
}
