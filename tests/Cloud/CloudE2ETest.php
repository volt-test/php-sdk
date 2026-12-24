<?php

namespace Tests\Cloud;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Support\LocalApiUrl;
use Tests\Support\SavedEnv;
use VoltTest\Cloud\CloudClient;
use VoltTest\Cloud\CloudEngine;
use VoltTest\Cloud\CloudReceipt;
use VoltTest\Cloud\CloudRun;
use VoltTest\Engine;
use VoltTest\Exceptions\CloudException;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\File;
use VoltTest\Load\Load;
use VoltTest\OnFail;
use VoltTest\ProcessManager;
use VoltTest\Result\CheckResult;
use VoltTest\Result\Failure;
use VoltTest\Result\ScenarioResult;
use VoltTest\Result\StepResult;
use VoltTest\Result\ThresholdResult;
use VoltTest\VoltTest;

/**
 * Real cloud runs, through the engine's cloud modes, on a VoltTest API on this machine whose
 * load nodes reach the target at TARGET. Opt in with VOLTTEST_CLOUD_E2E=1, and set:
 *
 *   VOLTTEST_E2E_BASE_URL      the API: http://localhost or http://127.0.0.1, with an optional port
 *   VOLTTEST_E2E_API_KEY_FILE  a file holding an API key whose plan allows two regions
 *   VOLTTEST_BINARY            an engine with the cloud modes, unless the one the SDK finds has them
 *
 * Each test starts its runs one after another and prints the run ids to stderr. Run the group with
 * `vendor/bin/phpunit --group cloud-e2e --fail-on-skipped --fail-on-empty-test-suite`: a skipped
 * test (opt-in not exactly '1', or no ext-pcntl/ext-posix for the SIGTERM test) then fails the run
 * instead of exiting 0.
 */
#[Group('cloud-e2e')]
class CloudE2ETest extends TestCase
{
    private const TARGET = 'http://demo-target:8080';

    private const ENDED = ['completed', 'failed', 'aborted', 'stopped'];

    private SavedEnv $env;

    private string $baseUrl;

    private \SensitiveParameterValue $key;

    private string $stamp;

    /** @var list<string> */
    private array $files = [];

    // The directory to go back to when a test changed it.
    private ?string $cwd = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->env = new SavedEnv();
        if (getenv('VOLTTEST_CLOUD_E2E') !== '1') {
            $this->markTestSkipped('Starts real cloud runs on a local VoltTest API: set VOLTTEST_CLOUD_E2E=1 to run it');
        }

        $url = getenv('VOLTTEST_E2E_BASE_URL');
        self::log('base URL ' . (is_string($url) ? (string) json_encode($url, JSON_UNESCAPED_SLASHES) : '(not set)'));

        try {
            $this->baseUrl = LocalApiUrl::check($url);
        } catch (\InvalidArgumentException $e) {
            $this->fail('Refusing VOLTTEST_E2E_BASE_URL: ' . $e->getMessage());
        }

        $keyFile = getenv('VOLTTEST_E2E_API_KEY_FILE');
        $key = is_string($keyFile) && $keyFile !== '' && is_readable($keyFile) ? trim((string) file_get_contents($keyFile)) : '';
        if ($key === '') {
            $this->fail('VOLTTEST_E2E_API_KEY_FILE must name a readable file that holds an API key');
        }
        $this->key = new \SensitiveParameterValue($key);
        $this->stamp = date('Ymd-His') . '-' . bin2hex(random_bytes(3));

        // phpunit.xml points the engine at a closed port; this test's engines get the local API.
        // Holding it already means an earlier test's tearDown did not put the value back.
        $this->assertNotSame($this->baseUrl, getenv('VOLTTEST_CLOUD_BASE_URL'), 'VOLTTEST_CLOUD_BASE_URL was not restored');
        $this->env->set('VOLTTEST_CLOUD_BASE_URL', $this->baseUrl);
        $binary = getenv('VOLTTEST_BINARY');
        self::log('engine ' . (is_string($binary) && $binary !== '' ? $binary : '(the one the SDK finds)'));
    }

    protected function tearDown(): void
    {
        if ($this->cwd !== null) {
            chdir($this->cwd);
        }
        $this->env->restore();
        foreach ($this->files as $file) {
            @unlink($file);
        }
        // VoltTest registers it.
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testRunOnTwoRegionsWithAnEnvValueAndAFilePasses(): void
    {
        $token = 'e2e-' . bin2hex(random_bytes(8));
        $upload = $this->file('upload.txt', 'VTHEAD' . str_repeat('a', 65536) . 'VTTAIL');
        // Out of alphabetical order, scenarios and steps both: the cloud sorts them by name.
        $test = VoltTest::fromJson($this->definition('target api', [
            'virtual_users' => 4,
            'duration' => '10s',
            'thresholds' => ['error_rate < 1%', 'requests >= 2'],
            'scenarios' => [
                [
                    'name' => 'Zeta upload',
                    'think_time' => '500ms',
                    'steps' => [
                        [
                            'name' => 'Post the file',
                            'request' => [
                                'method' => 'POST',
                                'url' => self::TARGET . '/post',
                                'body_type' => 'multipart',
                                'files' => ['upload' => ['path' => $upload]],
                            ],
                            'checks' => [
                                ['type' => 'status', 'in' => [200], 'on_fail' => 'fail'],
                                ['type' => 'json', 'selector' => '$.files.upload', 'matches' => '(?s)^VTHEAD.*VTTAIL$', 'on_fail' => 'fail'],
                            ],
                        ],
                        [
                            'name' => 'Bearer',
                            'request' => [
                                'method' => 'GET',
                                'url' => self::TARGET . '/bearer',
                                'headers' => ['Authorization' => 'Bearer ${env.API_TOKEN}'],
                            ],
                            // The target echoes the token, so this proves the value reached the node.
                            'checks' => [
                                ['type' => 'status', 'in' => [200], 'on_fail' => 'fail'],
                                ['type' => 'json', 'selector' => '$.token', 'equals' => $token, 'on_fail' => 'fail'],
                            ],
                        ],
                    ],
                ],
                [
                    'name' => 'Alpha browse',
                    'think_time' => '500ms',
                    'steps' => [
                        ['name' => 'Products', 'request' => ['method' => 'GET', 'url' => self::TARGET . '/api/products?page=1']],
                    ],
                ],
            ],
        ]));

        $run = $this->dispatch($test->cloud(apiKey: $this->key(), regions: ['us-east-1', 'eu-west-1'], env: ['API_TOKEN' => $token]));
        $statusAfterDispatch = $run->status();
        $this->assertNotContains($statusAfterDispatch, ['failed', 'aborted', 'stopped']);
        $this->assertStringContainsString($run->id, $run->dashboardUrl());

        $result = $run->wait('15m')->result();

        $this->assertTrue($result->passed(), 'Failures: ' . self::describe($result->failures()));
        $this->assertSame('completed', $result->status);
        $this->assertNotNull($result->summary->p95);
        $names = array_map(static fn (ScenarioResult $scenario): string => $scenario->name, $result->scenarios);
        $this->assertSame(['Zeta upload', 'Alpha browse'], $names);
        $steps = $result->scenario('Zeta upload')->steps;
        $this->assertSame(['Post the file', 'Bearer'], array_map(static fn (StepResult $step): string => $step->name, $steps));
        foreach ($steps as $step) {
            $this->assertGreaterThan(0, $step->requests, $step->name . ' sent no request');
            $this->assertSame(0, $step->failedRequests, $step->name . ' had failed requests');
        }
        $jsonChecks = array_values(array_filter(
            $result->checks,
            static fn (CheckResult $check): bool => $check->scenario === 'Zeta upload' && $check->type === 'json'
        ));
        $this->assertCount(2, $jsonChecks);
        foreach ($jsonChecks as $check) {
            $this->assertGreaterThan(0, $check->passes, $check->step . ': json check never passed');
            $this->assertSame(0, $check->fails, $check->step . ': json check failed');
        }

        $nodes = $this->apiGet('/runs/' . $run->id . '/nodes');
        $this->assertIsArray($nodes);
        $regions = array_map(static fn (mixed $node): mixed => is_array($node) ? $node['region'] ?? null : null, $nodes);
        sort($regions);
        $this->assertSame(['eu-west-1', 'us-east-1'], $regions);
        $this->assertSame('completed', $run->status());

        self::log(sprintf(
            'leg 1: run %s, status after dispatch %s, final status completed, passed true, p95 %s, nodes %s, scenarios %s, steps %s, json checks %s',
            $run->id,
            $statusAfterDispatch,
            $result->summary->p95,
            implode('+', $regions),
            implode(' > ', $names),
            implode(', ', array_map(static fn (StepResult $s): string => sprintf('%s %d req %d failed', $s->name, $s->requests, $s->failedRequests), $steps)),
            implode(', ', array_map(static fn (CheckResult $c): string => sprintf('%s %d/%d', $c->step, $c->passes, $c->passes + $c->fails), $jsonChecks))
        ));
    }

    public function testBuilderMultipartUploadsARelativePathFile(): void
    {
        $title = 'e2e ' . $this->stamp;
        $upload = $this->file('note.txt', 'VTHEAD' . str_repeat('b', 32768) . 'VTTAIL');
        // Looked up before the directory changes, so a relative VOLTTEST_BINARY still resolves.
        [$binary] = Engine::locate()->resolve();
        // A relative path: the stored test holds it as written, and the engine reads it from
        // PHP's current directory when dispatch() uploads it.
        $this->cwd = (string) getcwd();
        $this->assertTrue(chdir(dirname($upload)));
        $relative = basename($upload);
        $test = VoltTest::create(sprintf('sdk cloud-e2e builder multipart %s', $this->stamp))
            ->engine(Engine::at($binary))
            ->load(Load::constant(virtualUsers: 2, duration: '10s'))
            ->thresholds(['error_rate < 1%', 'requests >= 2']);
        $test->scenario('Upload')->thinkTime('500ms')->step('Post the form')->post(self::TARGET . '/post')
            ->multipart(
                fields: ['title' => $title],
                files: ['upload' => File::path($relative, filename: 'note.txt', contentType: 'text/plain')],
            )
            ->checkStatus(200)
            // The target echoes each field value and file content, so these prove both parts reached it.
            ->checkJson('form.title', $title, onFail: OnFail::Fail)
            ->checkJsonMatches('files.upload', '(?s)^VTHEAD.*VTTAIL$', onFail: OnFail::Fail);
        $this->assertSame('2.0', $test->toArray()['schema_version']);
        $this->assertStringContainsString('"path": "' . $relative . '"', $test->toJson());

        $run = $this->dispatch($test->cloud(apiKey: $this->key()));
        $result = $run->wait('15m')->result();

        $this->assertTrue($result->passed(), 'Failures: ' . self::describe($result->failures()));
        $this->assertSame('completed', $result->status);
        $step = $result->scenario('Upload')->steps[0] ?? null;
        $this->assertNotNull($step);
        $this->assertGreaterThan(0, $step->requests, 'Post the form sent no request');
        $this->assertSame(0, $step->failedRequests, 'Post the form had failed requests');
        $jsonChecks = array_values(array_filter($result->checks, static fn (CheckResult $check): bool => $check->type === 'json'));
        $this->assertCount(2, $jsonChecks);
        foreach ($jsonChecks as $check) {
            $this->assertGreaterThan(0, $check->passes, $check->name . ': json check never passed');
            $this->assertSame(0, $check->fails, $check->name . ': json check failed');
        }

        self::log(sprintf(
            'leg 7: run %s, final status completed, passed true, %d requests %d failed, json checks %s',
            $run->id,
            $step->requests,
            $step->failedRequests,
            implode(', ', array_map(static fn (CheckResult $c): string => sprintf('%s %d/%d', $c->name, $c->passes, $c->passes + $c->fails), $jsonChecks))
        ));
    }

    public function testFailedThresholdReadsCompletedAndNotPassed(): void
    {
        $test = VoltTest::fromJson($this->definition('threshold', [
            'virtual_users' => 1,
            'duration' => '5s',
            'thresholds' => ['p95 < 1ms'],
            'scenarios' => [[
                'name' => 'Slow',
                'steps' => [['name' => 'Delay', 'request' => ['method' => 'GET', 'url' => self::TARGET . '/delay/1']]],
            ]],
        ]));

        $run = $this->dispatch($test->cloud(apiKey: $this->key()));
        $result = $run->wait('15m')->result();

        $this->assertSame('completed', $result->status);
        $this->assertFalse($result->passed());
        $failed = array_map(
            static fn (Failure $failure): ?string => $failure instanceof ThresholdResult ? $failure->expr : null,
            $result->failures()
        );
        $this->assertSame(['p95 < 1ms'], $failed);
        $status = $run->status();
        $this->assertSame('completed', $status);

        self::log(sprintf('leg 2: run %s, status() %s, passed false, failures: %s', $run->id, $status, self::describe($result->failures())));
    }

    public function testAbortOnFailThresholdAbortsTheRun(): void
    {
        $test = VoltTest::fromJson($this->definition('abort', [
            'virtual_users' => 2,
            'duration' => '120s',
            'thresholds' => [['expr' => 'error_rate < 10%', 'abort_on_fail' => true, 'delay_abort' => '5s']],
            'scenarios' => [[
                'name' => 'Failing',
                'think_time' => '200ms',
                'steps' => [['name' => 'Status 500', 'request' => ['method' => 'GET', 'url' => self::TARGET . '/status/500']]],
            ]],
        ]));

        $run = $this->dispatch($test->cloud(apiKey: $this->key()));
        $result = $run->wait('15m')->result();

        $this->assertSame('aborted', $result->status);
        $this->assertSame('threshold', $result->abortReason);
        $this->assertFalse($result->passed());
        $status = $run->status();
        $this->assertSame('aborted', $status);

        self::log(sprintf(
            'leg 3: run %s, result status %s, abortReason %s, status() %s, abort thresholds: %s',
            $run->id,
            $result->status,
            $result->abortReason,
            $status,
            self::describe($result->abortThresholds)
        ));
    }

    public function testSigtermDuringWaitStopsTheRun(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('pcntl_alarm') || ! function_exists('posix_kill')) {
            $this->markTestSkipped('Needs ext-pcntl and ext-posix');
        }
        $pid = getmypid();
        $this->assertIsInt($pid);

        $run = $this->dispatch($this->longTest('stop')->cloud(apiKey: $this->key()));
        // A signal before the engine has reached the run sends no stop request.
        $this->waitUntilRunning($run);

        $previous = pcntl_signal_get_handler(SIGALRM);
        $signalledAt = null;
        pcntl_signal(SIGALRM, static function () use ($pid, &$signalledAt): void {
            $signalledAt = microtime(true);
            posix_kill($pid, SIGTERM);
        });
        pcntl_alarm(5);
        $stopped = null;

        try {
            $run->wait('5m');
        } catch (RunStoppedException $e) {
            $stopped = $e;
        } finally {
            // Cancelled first: a SIGALRM after the default handler is back would end PHPUnit.
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previous);
        }

        $this->assertNotNull($stopped, 'wait() returned instead of throwing RunStoppedException');
        $this->assertNotNull($signalledAt);
        $this->assertSame(130, $stopped->exitCode(), $stopped->getMessage());
        $this->assertSame($run->id, $stopped->runId());
        $this->assertSame('stopped', $stopped->result()?->status, $stopped->getMessage());
        $status = $run->status();
        $this->assertSame('stopped', $status);

        self::log(sprintf(
            'leg 4: run %s, RunStoppedException %.1f s after SIGTERM, exit code %d, result status %s, status() %s',
            $run->id,
            microtime(true) - $signalledAt,
            $stopped->exitCode(),
            $stopped->result()->status,
            $status
        ));
    }

    public function testRunGoesOnAfterPhpExitsWithoutWaiting(): void
    {
        $definition = $this->definition('detached', [
            'virtual_users' => 2,
            'duration' => '15s',
            'scenarios' => [[
                'name' => 'Browse',
                'think_time' => '500ms',
                'steps' => [['name' => 'Products', 'request' => ['method' => 'GET', 'url' => self::TARGET . '/api/products?page=1']]],
            ]],
        ]);
        $child = new Process(
            [PHP_BINARY, __DIR__ . '/../fixtures/cloud-dispatch.php', dirname(__DIR__, 2) . '/vendor/autoload.php', $this->file('detached.json', $definition)],
            null,
            // In full, since Symfony's default drops variables set with putenv().
            getenv()
        );
        $child->setTimeout(300);
        $child->run();

        $this->assertSame(0, $child->getExitCode(), $child->getOutput() . $child->getErrorOutput());
        $receipt = CloudReceipt::fromLine(self::object($child->getOutput()));
        $this->assertNotNull($receipt, 'The child printed no receipt: ' . $child->getOutput());

        // No public API reaches a run by its id, so the run is built as dispatch() builds it.
        [$binary, $foundIn] = Engine::locate()->resolve();
        $manager = new ProcessManager($binary, $foundIn);
        $run = new CloudRun(new CloudEngine(static fn (): ProcessManager => $manager), $receipt, $definition, ['VOLTTEST_API_KEY' => $this->key()]);

        $status = $run->status();
        $this->assertNotContains($status, ['failed', 'aborted', 'stopped'], 'The run did not go on after its PHP process exited');
        $result = $run->wait('15m')->result();
        $this->assertSame('completed', $result->status);
        $this->assertTrue($result->passed(), 'Failures: ' . self::describe($result->failures()));
        $this->assertGreaterThan(0, $result->summary->requests);

        self::log(sprintf(
            'leg 5: run %s, child exit %d, status() after it exited %s, final status %s, %d requests',
            $run->id,
            $child->getExitCode(),
            $status,
            $result->status,
            $result->summary->requests
        ));
    }

    public function testMissingEnvValueIsRefusedBeforeTheTestIsStored(): void
    {
        // A name no environment holds: the engine passes on every VOLT_TEST_ENV_ variable.
        $variable = 'E2E_MISSING_' . strtoupper(bin2hex(random_bytes(4)));
        $this->assertFalse(getenv('VOLT_TEST_ENV_' . $variable));
        $definition = $this->definition('missing env', [
            'virtual_users' => 1,
            'duration' => '5s',
            'scenarios' => [[
                'name' => 'Bearer',
                'steps' => [[
                    'name' => 'Bearer',
                    'request' => [
                        'method' => 'GET',
                        'url' => self::TARGET . '/bearer',
                        'headers' => ['Authorization' => 'Bearer ${env.' . $variable . '}'],
                    ],
                ]],
            ]],
        ]);
        $name = self::object($definition)?->name;
        $this->assertIsString($name);

        $refused = null;

        try {
            VoltTest::fromJson($definition)->cloud(apiKey: $this->key())->dispatch();
        } catch (ConfigException $e) {
            $refused = $e;
        }
        $this->assertNotNull($refused, 'dispatch() started a run without the env value');
        $this->assertStringContainsString($variable, $refused->getMessage());

        $lookup = $this->apiGet('/tests/lookup?name=' . rawurlencode($name));
        $this->assertIsArray($lookup);
        $this->assertSame([], $lookup['tests'] ?? null, 'A test was stored for the refused submit');

        self::log(sprintf('leg 6: ConfigException "%s"; no test named "%s"', $refused->getMessage(), $name));
    }

    /**
     * dispatch(), again while another run of the organization is starting: then none was started.
     */
    private function dispatch(CloudClient $client): CloudRun
    {
        for ($try = 1; ; $try++) {
            try {
                return $client->dispatch();
            } catch (CloudException $e) {
                if ($e->errorCode() !== 'START_IN_PROGRESS' || $try === 5) {
                    throw $e;
                }
                sleep(2);
            }
        }
    }

    private function waitUntilRunning(CloudRun $run): void
    {
        $deadline = microtime(true) + 120;
        do {
            $status = $run->status();
            if ($status === 'running') {
                return;
            }
            $this->assertNotContains($status, self::ENDED, 'The run ended before it was seen running');
            sleep(3);
        } while (microtime(true) < $deadline);

        $this->fail(sprintf('Run %s is still %s after 120 s', $run->id, $status));
    }

    private function longTest(string $leg): VoltTest
    {
        return VoltTest::fromJson($this->definition($leg, [
            'virtual_users' => 2,
            'duration' => '120s',
            'scenarios' => [[
                'name' => 'Browse',
                'think_time' => '500ms',
                'steps' => [['name' => 'Products', 'request' => ['method' => 'GET', 'url' => self::TARGET . '/api/products?page=1']]],
            ]],
        ]));
    }

    /**
     * A 2.0 definition with a name no earlier run used.
     *
     * @param array<string, mixed> $fields
     */
    private function definition(string $leg, array $fields): string
    {
        return (string) json_encode(
            ['schema_version' => '2.0', 'name' => sprintf('sdk cloud-e2e %s %s', $leg, $this->stamp)] + $fields,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * A read-only request to the local API, retried while it is rate limited.
     */
    private function apiGet(string $path): mixed
    {
        for ($try = 1; ; $try++) {
            $curl = curl_init($this->baseUrl . '/api/v1' . $path);
            $this->assertNotFalse($curl);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->key()],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_NOPROXY => '*',
                CURLOPT_TIMEOUT => 10,
            ]);
            $body = curl_exec($curl);
            $code = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($code === 429 && $try < 7) {
                sleep(10);

                continue;
            }
            $this->assertIsString($body, sprintf('GET %s: %s', $path, curl_error($curl)));
            $this->assertSame(200, $code, sprintf('GET %s: HTTP %s: %s', $path, $code, $body));

            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        }
    }

    private function file(string $name, string $content): string
    {
        $path = sys_get_temp_dir() . '/volt-test-e2e-' . bin2hex(random_bytes(6)) . '-' . $name;
        $this->assertNotFalse(file_put_contents($path, $content));
        $this->files[] = $path;

        return $path;
    }

    private function key(): string
    {
        $key = $this->key->getValue();
        $this->assertIsString($key);

        return $key;
    }

    private static function object(string $json): ?\stdClass
    {
        $decoded = json_decode($json);

        return $decoded instanceof \stdClass ? $decoded : null;
    }

    /**
     * @param list<Failure> $failures
     */
    private static function describe(array $failures): string
    {
        return $failures === [] ? '(none)' : implode('; ', array_map(static fn (Failure $f): string => $f->describe(), $failures));
    }

    private static function log(string $line): void
    {
        fwrite(STDERR, 'cloud-e2e: ' . $line . "\n");
    }
}
