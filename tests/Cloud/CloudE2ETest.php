<?php

namespace Tests\Cloud;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Scenarios\EchoUploadScenario;
use Tests\Support\LocalApiUrl;
use Tests\Support\SavedEnv;
use VoltTest\Cloud\CloudClient;
use VoltTest\Cloud\CloudEngine;
use VoltTest\Cloud\CloudReceipt;
use VoltTest\Cloud\CloudRun;
use VoltTest\Data\Data;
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
use VoltTest\Result\Result;
use VoltTest\Result\ScenarioResult;
use VoltTest\Result\StepResult;
use VoltTest\Result\ThresholdResult;
use VoltTest\ScenarioBuilder;
use VoltTest\Step;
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

    public function testAClassScenarioUploadsTheFileNextToItsClass(): void
    {
        // Looked up before the directory changes, so a relative VOLTTEST_BINARY still resolves.
        [$binary] = Engine::locate()->resolve();
        // The project, where only the class lookup finds the file.
        $this->cwd = (string) getcwd();
        $this->assertTrue(chdir(dirname(__DIR__, 2)));
        $this->assertFileDoesNotExist('avatar.txt');
        $name = sprintf('sdk cloud-e2e class upload %s', $this->stamp);
        $test = VoltTest::create($name)
            ->engine(Engine::at($binary))
            ->target(self::TARGET)
            ->load(Load::constant(virtualUsers: 2, duration: '10s'))
            ->thresholds(['error_rate < 1%', 'requests >= 2'])
            ->scenarios([EchoUploadScenario::class]);
        $this->assertSame('2.0', $test->toArray()['schema_version']);

        $run = $this->dispatch($test->cloud(apiKey: $this->key()));
        $result = $run->wait('15m')->result();

        $sent = $this->passedStep($result, 'EchoUpload');
        $jsonChecks = array_values(array_filter($result->checks, static fn (CheckResult $check): bool => $check->type === 'json'));
        $this->assertCount(1, $jsonChecks);
        $this->assertGreaterThan(0, $jsonChecks[0]->passes, 'No answer held the content of the file');
        $this->assertSame(0, $jsonChecks[0]->fails, 'An answer held something other than the content of the file');

        $definition = $this->storedDefinition($this->apiGet('/tests/lookup?name=' . rawurlencode($name)), $run->testId);
        $path = json_decode($definition, true, 512, JSON_THROW_ON_ERROR);
        foreach (['scenarios', 0, 'steps', 0, 'request', 'files', 'upload', 'path'] as $key) {
            $this->assertIsArray($path);
            $path = $path[$key] ?? null;
        }
        $this->assertSame('tests/Scenarios/avatar.txt', $path);
        $folder = trim(json_encode(dirname(__DIR__, 2), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), '"');
        $this->assertStringNotContainsString($folder, str_replace('\/', '/', $definition), 'The stored test holds a local folder');

        self::log(sprintf(
            'leg 10: run %s, final status completed, passed true, %d requests %d failed, %s %d/%d, test %s holds the path %s',
            $run->id,
            $sent->requests,
            $sent->failedRequests,
            $jsonChecks[0]->name,
            $jsonChecks[0]->passes,
            $jsonChecks[0]->passes + $jsonChecks[0]->fails,
            $run->testId,
            $path
        ));
    }

    public function testBuilderJsonDataFileReachesTheTarget(): void
    {
        $rows = [];
        for ($i = 0; $i < 3; $i++) {
            $rows[] = ['sku' => bin2hex(random_bytes(6)), 'qty' => random_int(1, 999)];
        }
        // The checks compare with these texts, never with ${sku} or ${qty}: if nothing were
        // substituted, both sides would be the same text.
        $items = array_map(static fn (array $row): string => $row['sku'] . '-' . $row['qty'], $rows);
        $test = VoltTest::create(sprintf('sdk cloud-e2e builder json data %s', $this->stamp))
            ->load(Load::constant(virtualUsers: 2, duration: '10s'))
            ->thresholds(['error_rate < 1%', 'requests >= 2']);
        $step = $test->scenario('Shop')->thinkTime('500ms')
            ->data(Data::json($this->file('items.json', json_encode($rows, JSON_THROW_ON_ERROR))))
            ->step('Get the item')->get(self::TARGET . '/get?item=${sku}-${qty}')
            ->checkStatus(200)
            ->checkJsonMatches('args.item', '^(' . implode('|', $items) . ')$', name: 'a row of the file', onFail: OnFail::Fail);
        // A request carries one row, so each of these fails on the requests with the other rows.
        foreach ($items as $i => $item) {
            $step->checkJson('args.item', $item, name: 'row ' . ($i + 1), onFail: OnFail::Record);
        }

        $run = $this->dispatch($test->cloud(apiKey: $this->key()));
        $result = $run->wait('15m')->result();

        $sent = $this->passedStep($result, 'Shop');
        $anyRow = $this->check($result, 'a row of the file');
        $this->assertGreaterThan(0, $anyRow->passes, 'No request carried a row of the file');
        $this->assertSame(0, $anyRow->fails, 'A request carried something other than a row of the file');
        $counts = [];
        foreach (array_keys($items) as $i) {
            $row = $this->check($result, 'row ' . ($i + 1));
            $this->assertGreaterThan(0, $row->passes, $row->name . ' of the file reached no request');
            $counts[] = $row->name . ' ' . $row->passes;
        }

        self::log(sprintf(
            'leg 8: run %s, final status completed, passed true, %d requests %d failed, %s %d/%d, requests by row: %s',
            $run->id,
            $sent->requests,
            $sent->failedRequests,
            $anyRow->name,
            $anyRow->passes,
            $anyRow->passes + $anyRow->fails,
            implode(', ', $counts)
        ));
    }

    public function testBuilderEnvValueReachesTheTargetAndIsNotStored(): void
    {
        $token = 'e2e-' . bin2hex(random_bytes(16));
        $name = sprintf('sdk cloud-e2e builder env %s', $this->stamp);
        $test = VoltTest::create($name)
            ->load(Load::constant(virtualUsers: 2, duration: '10s'))
            ->thresholds(['error_rate < 1%', 'requests >= 2']);
        $test->scenario('Send')->thinkTime('500ms')->step('Post the token')->post(self::TARGET . '/post')
            // Not in an Authorization header or a cookie: the API masks those when it returns a
            // stored test, so a stored value would not show. It never masks a JSON body.
            ->json(['token' => '${env.API_TOKEN}'])
            ->checkStatus(200)
            // The definition must not hold the token, so this has only its shape and its last 12
            // characters, which are new in each run.
            ->checkJsonMatches('json.token', '^e2e-[0-9a-f]{20}' . substr($token, -12) . '$', name: 'env value', onFail: OnFail::Fail);

        $run = $this->dispatch($test->cloud(apiKey: $this->key(), env: ['API_TOKEN' => $token]));
        $result = $run->wait('15m')->result();

        $sent = $this->passedStep($result, 'Send');
        $check = $this->check($result, 'env value');
        $this->assertGreaterThan(0, $check->passes, 'No request carried the env value');
        $this->assertSame(0, $check->fails, 'A request carried something other than the env value');

        $lookup = $this->apiGet('/tests/lookup?name=' . rawurlencode($name));
        $definition = $this->storedDefinition($lookup, $run->testId);
        // The API returns a JSON body as stored, so the reference here means the value was not
        // written in its place. assertTrue and assertFalse, since a failed string assertion prints
        // the text.
        $this->assertTrue(str_contains($definition, '${env.API_TOKEN}'), 'The stored test does not hold the reference as written');
        $this->assertFalse(str_contains(json_encode($lookup, JSON_THROW_ON_ERROR), $token), 'The stored test holds the env value');

        self::log(sprintf(
            'leg 9: run %s, final status completed, passed true, %d requests %d failed, %s %d/%d, test %s holds the reference and not the value',
            $run->id,
            $sent->requests,
            $sent->failedRequests,
            $check->name,
            $check->passes,
            $check->passes + $check->fails,
            $run->testId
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

    /**
     * The regions given; without any, a run has one load node.
     *
     * @return array<string, array{list<string>}>
     */
    public static function loadNodes(): array
    {
        return [
            'one node' => [[]],
            'two nodes' => [['eu-west-1', 'us-east-1']],
        ];
    }

    /**
     * @param list<string> $regions
     */
    #[DataProvider('loadNodes')]
    public function testATestWithoutAnErrorLimitGetsOne(array $regions): void
    {
        $load = Load::constant(virtualUsers: 4, duration: '10s');
        $healthyName = sprintf('sdk cloud-e2e no limit healthy %s', $this->stamp);
        $healthy = VoltTest::create($healthyName)->target(self::TARGET)->load($load);
        $healthy->scenario('Buyer')->thinkTime('500ms')->step('Products')->get('/api/products?page=1');

        $result = $this->resultWithAddedLimit($healthy, $healthyName, $regions);

        $this->assertTrue($result->passed(), 'Failures: ' . self::describe($result->failures()));
        $this->assertSame('completed', $result->status);
        $this->assertGreaterThan(0, $result->summary->requests);
        $this->assertCount(1, $result->thresholds);
        $limit = $result->thresholds[0];
        $this->assertSame(['test', 'failed < 1', true, 0.0], [$limit->scope, $limit->expr, $limit->passed, $limit->actual]);

        $brokenName = sprintf('sdk cloud-e2e no limit broken %s', $this->stamp);
        $broken = VoltTest::create($brokenName)->target(self::TARGET)->load($load);
        $buyer = $broken->scenario('Buyer')->thinkTime('500ms');
        $buyer->step('Products')->get('/api/products?page=1');
        $buyer->step('Pay')->get('/status/500');

        $result = $this->resultWithAddedLimit($broken, $brokenName, $regions);

        $this->assertSame('completed', $result->status);
        $this->assertFalse($result->passed());
        $failures = $result->failures();
        $this->assertCount(1, $failures, self::describe($failures));
        $limit = $failures[0];
        $this->assertInstanceOf(ThresholdResult::class, $limit);
        $this->assertSame(['test', 'failed < 1', false], [$limit->scope, $limit->expr, $limit->passed]);
        $failed = $result->summary->failedRequests;
        $this->assertGreaterThan(0, $failed);
        $this->assertLessThan($result->summary->requests, $failed, 'No request succeeded, so the limit may have counted every request');
        $this->assertSame((float) $failed, $limit->actual);
        $this->assertSame(sprintf('failed < 1 (actual %d failed requests)', $failed), $limit->describe());
    }

    /**
     * The engine on the load node decides what an iteration keeps, not the engine the SDK starts. A
     * check that passed more often than there are virtual users saw one of them come back.
     *
     * @param list<string> $regions
     */
    #[DataProvider('loadNodes')]
    public function testEveryIterationIsANewVisitorAndAOncePerVuLoginStays(array $regions): void
    {
        $virtualUsers = 4;
        $test = VoltTest::create(sprintf('sdk cloud-e2e new visitor %s', $this->stamp))->target(self::TARGET)
            ->load(Load::constant(virtualUsers: $virtualUsers, duration: '10s'));
        $buyer = $test->scenario('Buyer')->thinkTime('100ms');
        // In assert() a variable that is not set reads as "".
        $buyer->step('Arrive')->get('/cookies')
            ->assert('len(json("cookies")) == 0', name: 'no cookies')
            ->assert('buyer_session == "" && member_session == ""', name: 'no saved session');
        $this->formLogin($buyer, 'buyer_session');
        // With one name for both sessions, the member's check would also pass when scenarios share values.
        $member = $test->scenario('Member')->thinkTime('100ms');
        foreach ($this->formLogin($member, 'member_session') as $step) {
            $step->oncePerVu();
        }

        $result = $this->runOnNodes('leg 12', $test, $regions)->result();

        $buyer = $result->scenario('Buyer');
        $member = $result->scenario('Member');
        $buyerLogins = $buyer->step('Login')->requests;
        $memberLogins = $member->step('Login')->requests;
        // assert() only records a failure by default, so failures() does not have it.
        $failed = array_values(array_filter($result->checks, static fn (CheckResult $check): bool => $check->fails > 0));
        self::log(sprintf(
            'leg 12: Buyer %d iterations %d logins, Member %d iterations %d logins, failed checks: %s',
            $buyer->iterations,
            $buyerLogins,
            $member->iterations,
            $memberLogins,
            self::describe($failed)
        ));

        $this->assertSame('(none)', self::describe($failed));
        $this->assertTrue($result->passed(), 'Failures: ' . self::describe($result->failures()));
        $this->assertSame('completed', $result->status);
        $passes = [];
        foreach ($result->checks as $check) {
            $passes["{$check->scenario} {$check->step}: {$check->name}"] = $check->passes;
        }
        foreach (['Buyer Arrive: no cookies', 'Buyer Arrive: no saved session', 'Buyer Account: own session', 'Member Account: own session'] as $name) {
            $this->assertGreaterThan($virtualUsers, $passes[$name] ?? 0, $name . ': no virtual user ran it twice');
        }
        // An iteration cut off at the end can have sent its login without being counted.
        $this->assertGreaterThanOrEqual($buyer->iterations, $buyerLogins);
        $this->assertLessThanOrEqual($buyer->iterations + $virtualUsers, $buyerLogins);
        $this->assertGreaterThan(0, $memberLogins);
        $this->assertLessThanOrEqual($virtualUsers, $memberLogins, 'A member logged in more than once');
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

    /**
     * Adds the steps of a form login, which checks a CSRF cookie, and a page that must see the
     * session of that login. Returns the login's two steps.
     *
     * @return array{Step, Step}
     */
    private function formLogin(ScenarioBuilder $scenario, string $session): array
    {
        $form = $scenario->step('Form')->get('/forms/login')
            ->extractHtml('csrf', 'input[name=_token]', attribute: 'value', required: true);
        $login = $scenario->step('Login')->post('/forms/login')->form(['_token' => '${csrf}', 'username' => 'u'])
            ->checkStatus(200)->extractJson($session, 'session', required: true);
        // Logged out, both sides of the == read as "", so the variable must hold a session.
        $scenario->step('Account')->get('/cookies')
            ->assert($session . ' != "" && json("cookies.session") == ' . $session, name: 'own session');

        return [$form, $login];
    }

    /**
     * Runs a test that sets no error limit, asserts that the stored test has the added one, and
     * returns the result.
     *
     * @param list<string> $regions in alphabetical order
     */
    private function resultWithAddedLimit(VoltTest $test, string $name, array $regions): Result
    {
        $run = $this->runOnNodes('leg 11', $test, $regions);
        $definition = $this->storedDefinition($this->apiGet('/tests/lookup?name=' . rawurlencode($name)), $run->testId);
        $stored = json_decode($definition, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($stored);
        $this->assertSame(['failed < 1'], $stored['thresholds'] ?? null);

        return $run->result();
    }

    /**
     * Runs a test to its end and asserts that the run had one load node, or one in each of $regions.
     *
     * @param list<string> $regions in alphabetical order
     */
    private function runOnNodes(string $leg, VoltTest $test, array $regions): CloudRun
    {
        $run = $this->dispatch($test->cloud(apiKey: $this->key(), regions: $regions));
        $result = $run->wait('15m')->result();

        $nodes = $this->apiGet('/runs/' . $run->id . '/nodes');
        $this->assertIsArray($nodes);
        $seen = array_map(static fn (mixed $node): mixed => is_array($node) ? $node['region'] ?? null : null, $nodes);
        sort($seen);
        // Before the assertions, so a wrong verdict leaves its run id and numbers behind.
        self::log(sprintf(
            '%s: run %s, final status %s, passed %s, %d requests %d failed, thresholds: %s, %d node(s) in %s',
            $leg,
            $run->id,
            $result->status,
            $result->passed() ? 'true' : 'false',
            $result->summary->requests,
            $result->summary->failedRequests,
            self::describe($result->thresholds),
            count($nodes),
            json_encode($seen, JSON_THROW_ON_ERROR)
        ));

        $this->assertCount(max(1, count($regions)), $nodes);
        if ($regions !== []) {
            $this->assertSame($regions, $seen);
        }

        return $run;
    }

    /**
     * Asserts that the run passed and that the first step of $scenario sent requests with none
     * failed, and returns that step.
     */
    private function passedStep(Result $result, string $scenario): StepResult
    {
        $this->assertTrue($result->passed(), 'Failures: ' . self::describe($result->failures()));
        $this->assertSame('completed', $result->status);
        $step = $result->scenario($scenario)->steps[0] ?? null;
        $this->assertNotNull($step);
        $this->assertGreaterThan(0, $step->requests, $step->name . ' sent no request');
        $this->assertSame(0, $step->failedRequests, $step->name . ' had failed requests');

        return $step;
    }

    private function check(Result $result, string $name): CheckResult
    {
        $checks = array_values(array_filter($result->checks, static fn (CheckResult $check): bool => $check->name === $name));
        $this->assertCount(1, $checks, sprintf('The result must have one check named "%s"', $name));

        return $checks[0];
    }

    /**
     * The definition in the API's answer to a lookup that must find only the test $testId.
     */
    private function storedDefinition(mixed $lookup, string $testId): string
    {
        $this->assertIsArray($lookup);
        $tests = $lookup['tests'] ?? null;
        $this->assertIsArray($tests);
        $this->assertCount(1, $tests);
        $stored = $tests[0] ?? null;
        $this->assertIsArray($stored);
        $this->assertSame($testId, $stored['id'] ?? null);
        $config = $stored['test_config'] ?? null;
        $this->assertIsArray($config);
        $definition = $config['String'] ?? null;
        $this->assertIsString($definition);

        return $definition;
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
