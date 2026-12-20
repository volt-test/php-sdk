<?php

namespace VoltTest;

use VoltTest\Exceptions\AuthenticationException;
use VoltTest\Exceptions\CloudConnectionException;
use VoltTest\Exceptions\CloudException;
use VoltTest\Exceptions\CloudTimeoutException;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\EngineInstallException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Exceptions\PlanLimitException;
use VoltTest\Exceptions\RunFailedException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Result\Progress;
use VoltTest\Result\Result;

class VoltTest
{
    private Configuration $config;

    // Top-level keys fromJson() reads; any other key is refused.
    private const IMPORT_KEYS = [
        'schema_version', 'name', 'description', 'virtual_users', 'duration', 'ramp_up', 'stages',
        'initial_virtual_users', 'ramp_down_grace', 'stop_grace', 'http_timeout', 'http_debug', 'target',
        'expected_statuses', 'thresholds', 'scenarios',
    ];

    private const IMPORT_TARGET_KEYS = ['url', 'idle_timeout', 'base_url'];

    /** @var list<Scenario|ImportedScenario> In the order they were added; fromJson() scenarios come first. */
    private array $scenarios = [];

    // Created by the first run(), so building a test never looks up or downloads the engine.
    private ?ProcessManager $processManager = null;

    private ?Engine $engine = null;

    private ?string $cloudApiKey = null;

    private int $cloudTimeout = 1800;

    /** @var callable|null */
    private $onConflictPrompt = null;

    private function __construct(string $name, string $description)
    {
        ErrorHandler::register();
        $this->config = new Configuration($name, $description);
    }

    /**
     * Starts a test definition.
     *
     * Example: $test = VoltTest::create('Checkout', 'Peak traffic on the cart');
     *
     * @throws ConfigException when the name is blank
     */
    public static function create(string $name, string $description = ''): self
    {
        if (trim($name) === '') {
            throw new ConfigException('name must not be blank: pass the test name to VoltTest::create()');
        }

        return new self($name, $description);
    }

    /**
     * Reads a test definition written by toJson() or another schema_version "2.0" tool.
     *
     * Scenarios are kept exactly as written; only their names are checked here, and two
     * scenarios with the same name are refused. Extractors, and object or
     * string thresholds on a scenario or step, come back unchanged. A body_json object or array
     * is kept as its JSON text with only the white space outside strings removed, so numbers such
     * as 19.90 and 12345678901234567890, {} and [], and string escapes are written back as read.
     * A number that is a check's equals or contains value is kept as written too, such as 1.50,
     * -1e3 or -0.
     *
     * Top-level thresholds are checked like thresholds(); each is a string or an object with
     * expr, abort_on_fail and delay_abort. An object without abort_on_fail: true is written back
     * as its expr string.
     *
     * Not supported yet: the top-level load, http, tls, cookies, vars and region_config keys,
     * scenario-only load, zero http_timeout or target.idle_timeout, a body_json that is not an
     * object or array, and in scenarios any other non-integer number outside body_json. A number
     * beyond the range of a 64-bit float, such as 1e999, is refused.
     *
     * Example: $test = VoltTest::fromJson(file_get_contents('checkout.json'));
     *
     * @throws ConfigException naming the JSON key when the definition can't be read or isn't supported
     */
    public static function fromJson(string $json): self
    {
        try {
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ConfigException('fromJson(): not valid JSON: ' . $e->getMessage(), 0, $e);
        }
        if (! $decoded instanceof \stdClass) {
            throw new ConfigException('fromJson(): the definition must be a JSON object, got ' . get_debug_type($decoded));
        }

        $fields = get_object_vars($decoded);
        foreach (array_keys($fields) as $key) {
            if (! in_array($key, self::IMPORT_KEYS, true)) {
                throw new ConfigException(sprintf("fromJson() does not support the top-level key '%s' yet", $key));
            }
        }

        $version = $fields['schema_version'] ?? null;
        if ($version !== Configuration::SCHEMA_VERSION) {
            throw new ConfigException(sprintf(
                'fromJson(): schema_version must be the string "%s", got %s',
                Configuration::SCHEMA_VERSION,
                self::describe($version)
            ));
        }

        $name = $fields['name'] ?? null;
        if (! is_string($name) || trim($name) === '') {
            throw new ConfigException('fromJson(): name must be a non-blank string, got ' . self::describe($name));
        }
        $test = new self($name, self::importString($fields, 'description') ?? '');
        $test->config->setLoad(self::importLoad($fields));

        $httpTimeout = self::importString($fields, 'http_timeout');
        if ($httpTimeout !== null) {
            $test->config->setHttp(timeout: self::importDuration('http_timeout', $httpTimeout, positive: true));
        }
        if (array_key_exists('http_debug', $fields)) {
            if (! is_bool($fields['http_debug'])) {
                throw new ConfigException('fromJson(): http_debug must be true or false, got ' . self::describe($fields['http_debug']));
            }
            if ($fields['http_debug']) {
                $test->config->setHttp(debug: true);
            }
        }

        if (array_key_exists('target', $fields)) {
            self::importTarget($test->config, $fields['target']);
        }

        if (array_key_exists('expected_statuses', $fields)) {
            $statuses = $fields['expected_statuses'];
            if (! is_array($statuses)) {
                throw new ConfigException('fromJson(): expected_statuses must be a list of status codes, got ' . self::describe($statuses));
            }
            $test->config->setExpectedStatuses($statuses);
        }

        if (array_key_exists('thresholds', $fields)) {
            $test->config->setThresholds(self::importThresholds($fields['thresholds']));
        }

        if (array_key_exists('scenarios', $fields)) {
            $test->scenarios = self::importScenarios($fields['scenarios'], $json);
        }

        return $test;
    }

    /**
     * Sets the load model; a later call replaces an earlier one.
     *
     * Example: $test->load(Load::constant(virtualUsers: 100, duration: '5m'))
     *
     * @throws VoltTestException when a Load::stages() has no rampTo() or hold() step
     */
    public function load(Load $load): self
    {
        $this->config->setLoad($load);

        return $this;
    }

    /**
     * Sets the base URL that step URLs starting with "/" are appended to; a later call replaces it.
     *
     * Example: $test->target('https://api.example.com') or $test->target('${BASE_URL}')
     *
     * @param string $baseUrl An absolute http(s) URL, or a value starting with ${, without a query
     *                        string or fragment. An absolute URL is also the target URL shown in reports.
     *
     * @throws ConfigException naming target.base_url when the value is not accepted
     */
    public function target(string $baseUrl): self
    {
        $this->config->setBaseUrl($baseUrl);

        return $this;
    }

    /**
     * Sets HTTP options. Only the arguments given change anything.
     *
     * Example: $test->http(timeout: '10s', idleTimeout: Duration::seconds(30), debug: true)
     *
     * @param Duration|string|null $timeout Timeout of each request, greater than zero (engine default '30s').
     * @param Duration|string|null $idleTimeout How long an idle keep-alive connection stays open, greater
     *                                          than zero (engine default '30s').
     * @param bool|null $debug Log request and response details.
     *
     * @throws ConfigException when a timeout is not a duration greater than zero
     */
    public function http(
        Duration|string|null $timeout = null,
        Duration|string|null $idleTimeout = null,
        ?bool $debug = null,
    ): self {
        $this->config->setHttp($timeout, $idleTimeout, $debug);

        return $this;
    }

    /**
     * Sets the HTTP status codes that count as a successful request for steps without a status
     * check. An empty list clears it; a later call replaces it.
     *
     * Example: $test->expectedStatuses([200, 201, 302])
     *
     * @param array<array-key, mixed> $statuses A list of ints from 100 to 599.
     *
     * @throws ConfigException naming expected_statuses[i] when an entry is not a status code
     */
    public function expectedStatuses(array $statuses): self
    {
        $this->config->setExpectedStatuses($statuses);

        return $this;
    }

    /**
     * Sets pass/fail rules for the whole test. An empty list clears them; a later call replaces them.
     *
     * Example: $test->thresholds(['p95 < 500ms', 'error_rate < 1%'])
     * Example: $test->thresholds([Threshold::p95(below: '500ms'), Threshold::errorRate(below: '1%')->abortOnFail()])
     *
     * @param array<array-key, mixed> $thresholds A list of threshold strings and Threshold rules.
     *
     * @throws ConfigException naming thresholds[i] when an entry is not a non-blank string or a
     *                         Threshold, is not a valid expression for a known metric (with the engine's
     *                         message), or uses bytes_sent or bytes_received, which the 2.0 engine doesn't
     *                         measure yet
     */
    public function thresholds(array $thresholds): self
    {
        $this->config->setThresholds($thresholds);

        return $this;
    }

    /**
     * Sets the engine binary run() starts; a later call replaces it. Without it, run() uses
     * Engine::locate(), looked up when the test first runs: VOLTTEST_BINARY when set, else the first
     * `volt-test` on PATH outside Composer's bin directory, else the engine the SDK installs there.
     * See Engine::locate() for the details.
     *
     * Example: $test->engine(Engine::at('/usr/local/bin/volt-test'))
     */
    public function engine(Engine $engine): self
    {
        $this->engine = $engine;
        $this->processManager = null;

        return $this;
    }

    /**
     * Renames the test; a later call replaces an earlier one.
     *
     * @throws ConfigException when the name is blank
     */
    public function setName(string $name): self
    {
        if (trim($name) === '') {
            throw new ConfigException('name must not be blank: pass the test name to setName()');
        }
        $this->config->setName($name);

        return $this;
    }

    public function setDescription(string $description): self
    {
        $this->config->setDescription($description);

        return $this;
    }

    /**
     * Enable cloud execution mode.
     *
     * @param string $apiKey Your VoltTest API key (starts with "vt_")
     * @return $this
     * @throws VoltTestException
     */
    public function cloud(string $apiKey): self
    {
        if (empty($apiKey)) {
            throw new VoltTestException('API key is required. Create one at https://app.volt-test.com/settings');
        }

        if (! str_starts_with($apiKey, 'vt_')) {
            throw new VoltTestException('API key must start with "vt_"');
        }

        $this->cloudApiKey = $apiKey;

        return $this;
    }

    /**
     * Set the cloud execution timeout in seconds (default: 1800 = 30 minutes).
     *
     * @return $this
     */
    public function setCloudTimeout(int $seconds): self
    {
        $this->cloudTimeout = max(60, $seconds);

        return $this;
    }

    public function setOnConflictPrompt(callable $callback): self
    {
        $this->onConflictPrompt = $callback;

        return $this;
    }

    /**
     * Adds a scenario. Give every scenario a weight, or none: with no weights, each scenario
     * is equally likely. Names must be unique within the test.
     *
     * Example: $test->scenario('Browse', weight: 70); $test->scenario('Buy', weight: 30);
     *
     * @param int|null $weight Relative chance that a virtual user runs this scenario, at least 1.
     *
     * @throws ConfigException when the name is blank or already used, or the weight is below 1
     */
    public function scenario(string $name, ?int $weight = null, string $description = ''): Scenario
    {
        if (trim($name) === '') {
            throw new ConfigException('name must not be blank: pass the scenario name to scenario()');
        }
        foreach ($this->scenarios as $existing) {
            if ($existing->getName() === $name) {
                throw new ConfigException(sprintf(
                    "scenario name '%s' is already used; scenario names must be unique",
                    $name
                ));
            }
        }
        if ($weight !== null && $weight < 1) {
            throw new ConfigException(sprintf(
                "scenario('%s') weight must be 1 or more, got %d; leave it out for no weight",
                $name,
                $weight
            ));
        }
        $scenario = new Scenario($name, $description, $weight);
        $this->scenarios[] = $scenario;

        return $scenario;
    }

    /**
     * The test definition, schema_version "2.0". Keys that are not set are left out.
     * Scenarios read by fromJson() are their decoded stdClass trees, so empty JSON objects stay objects.
     * Each body_json, and each check's equals or contains number other than a plain integer, in them
     * is an internal object holding the JSON text: toJson() and run() write that text as read, while your own
     * json_encode() writes the decoded value, so 19.90 becomes 19.9.
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when some scenarios have a weight and others don't, or a step URL is
     *                         a path and target() was not called
     * @throws VoltTestException when a scenario or the load can't be written
     */
    public function toArray(): array
    {
        return $this->withScenarios($this->config->toArray(), forRun: false);
    }

    /**
     * The test definition as pretty-printed JSON.
     *
     * @throws ConfigException when some scenarios have a weight and others don't, a step URL is a
     *                         path and target() was not called, or the definition can't be encoded
     *                         (e.g. invalid UTF-8)
     * @throws VoltTestException when a scenario or the load can't be written
     */
    public function toJson(): string
    {
        try {
            return DefinitionJson::encode($this->toArray(), pretty: true);
        } catch (\JsonException $e) {
            throw new ConfigException('The test definition cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Runs the test on the engine and returns its result. Prints nothing.
     *
     * A run that ends without passing, e.g. a failed threshold, still returns its Result: check
     * $result->passed(). onProgress gets a Progress for each window of about a second while the
     * engine runs. It runs on the loop that reads the engine's output, so a slow callback holds
     * the engine up. An exception or exit() in it while the engine runs stops the engine without
     * a result, and run() rethrows the exception.
     *
     * Stopping (Linux and macOS, with ext-pcntl): while run() waits, SIGINT or SIGTERM to PHP
     * doesn't end PHP. The engine gets exactly one stop signal: a Ctrl-C in a terminal reaches it
     * directly, and a signal sent to PHP alone is forwarded as one SIGTERM about 2 s later, unless
     * the engine has already said it is stopping. The engine then winds down for up to 10 s and
     * writes its result, and run() throws RunStoppedException with it, even when the run had
     * ended or a threshold had aborted it. If the engine still runs 15 s after PHP's signal or the
     * SDK's SIGTERM, the SDK sends one SIGTERM if it has sent none, and otherwise kills it: an
     * engine that doesn't stop is killed at most about 30 s after the signal, and leaves no
     * result. The previous SIGINT and SIGTERM handlers and the async signals setting are restored
     * when run() ends; a previous handler that is a callable (a queue worker's or a console
     * command's) is then called once with each of its signals that arrived during run(). That
     * call comes before run() returns or throws: a handler that exits ends PHP there, without
     * RunStoppedException (by default, a Symfony console command's does when the application has
     * an event dispatcher), and a handler that throws replaces it, with the RunStoppedException as the
     * last exception in its getPrevious() chain.
     * Without ext-pcntl, PHP keeps its default handling: a Ctrl-C ends PHP and the engine stops
     * by itself, without a result to read; a SIGTERM to PHP alone ends PHP and leaves the engine
     * running until the test's end. On Windows no handler is installed.
     *
     * Without engine(), or with Engine::locate(), the first run() looks the engine up in this
     * order: VOLTTEST_BINARY, then the first `volt-test` on PATH outside Composer's bin directory,
     * then Composer's bin directory, where run() first installs the engine when it is missing or
     * another version: it downloads it, checks its SHA-256 and prints nothing. An engine from
     * VOLTTEST_BINARY or PATH that can't run 2.0 definitions fails the run, naming where it was found.
     *
     * Cloud runs aren't available in SDK 2.x yet: after cloud(), run() throws. When the engine
     * comes from Composer's bin directory and none is installed, it is still downloaded before that.
     *
     * Example: $result = $test->run(fn (Progress $p) => printf("%s  users: %d\n", $p->elapsed, $p->activeVirtualUsers));
     *
     * @param (callable(Progress): void)|null $onProgress
     *
     * @throws ConfigException when the test is invalid, VOLTTEST_BINARY is not an executable file,
     *                         the engine is missing, can't be started or can't run 2.0 definitions,
     *                         or cloud() was called
     * @throws EngineException when the engine could not run the test, e.g. it refused the
     *                         definition; the message is the engine's
     * @throws RunStoppedException when a signal stopped the run, or PHP got one during it; result()
     *                             holds what the engine wrote, null when it was killed
     * @throws EngineInstallException when the engine has to be installed and the platform is
     *                                 unsupported, the download or its SHA-256 check fails, or the
     *                                 binary can't be written
     */
    public function run(?callable $onProgress = null): Result|CloudRun|null
    {
        // Built first, so an invalid test fails before the engine is looked up or started.
        $config = $this->runPayload();
        if ($this->processManager === null) {
            [$binaryPath, $foundIn] = ($this->engine ?? Engine::locate())->resolve();
            $this->processManager = new ProcessManager($binaryPath, $foundIn);
        }
        $processManager = $this->processManager;

        if ($this->cloudApiKey !== null) {
            $output = $processManager->executeCloud($config);

            $data = json_decode($output, true);
            if (is_array($data) && isset($data['conflict']) && $data['conflict'] === true) {
                $existingTests = $data['existing_tests'] ?? [];
                $decision = $this->promptForConflict($existingTests);

                if ($decision === 'cancel') {
                    return null;
                }

                if ($decision !== null) {
                    $config['existing_test_id'] = $decision;
                } else {
                    $config['skip_lookup'] = true;
                }

                $output = $processManager->executeCloud($config);
            }

            return $this->parseCloudResult($output);
        }

        return $processManager->execute($config, $onProgress);
    }

    /**
     * @param array[] $existingTests
     * @return string|null Test ID to update, or null to create new
     */
    private function promptForConflict(array $existingTests): ?string
    {
        if (empty($existingTests)) {
            return null;
        }

        if ($this->onConflictPrompt !== null) {
            return ($this->onConflictPrompt)($existingTests);
        }

        if (function_exists('posix_isatty') && posix_isatty(STDIN)) {
            $count = count($existingTests);
            $name = $existingTests[0]['name'] ?? 'Unknown';
            echo "\n{$count} test(s) named '{$name}' already exist:\n";

            foreach ($existingTests as $i => $test) {
                $num = $i + 1;
                $id = substr($test['id'] ?? '', 0, 8);
                $url = $test['target_url'] ?? 'N/A';
                $vus = $test['virtual_users'] ?? '?';
                $updated = $test['updated_at'] ?? '';
                echo "  [{$num}] ID: {$id}...  Target: {$url}  VUs: {$vus}  Updated: {$updated}\n";
            }

            $createOption = $count + 1;
            $cancelOption = $count + 2;
            echo "  [{$createOption}] Create new test\n";
            echo "  [{$cancelOption}] Cancel\n";

            while (true) {
                echo "Choice [1]: ";
                $input = trim((string) fgets(STDIN));

                if ($input === '') {
                    return $existingTests[0]['id'] ?? null;
                }

                $choice = (int) $input;
                if ($choice >= 1 && $choice <= $count) {
                    return $existingTests[$choice - 1]['id'] ?? null;
                }
                if ($choice === $createOption) {
                    return null;
                }
                if ($choice === $cancelOption) {
                    return 'cancel';
                }

                echo "  Invalid choice. Please enter a number between 1 and {$cancelOption}.\n";
            }
        }

        // Non-interactive: default to updating the most recent
        return $existingTests[0]['id'] ?? null;
    }

    private function parseCloudResult(string $output): CloudRun
    {
        $data = json_decode($output, true);

        if (! is_array($data)) {
            throw new CloudException('Failed to parse cloud result: ' . $output);
        }

        if (isset($data['error']) && $data['error'] === true) {
            $this->throwCloudError($data['error_type'] ?? 'cloud_error', $data['message'] ?? 'Unknown error');
        }

        $status = $data['status'] ?? 'unknown';
        $runId = $data['run_id'] ?? '';
        $testId = $data['test_id'] ?? '';
        $errorMessage = $data['error_message'] ?? '';

        if ($status === 'failed') {
            $msg = 'Cloud run failed';
            if ($errorMessage !== '') {
                $msg .= ": {$errorMessage}";
            }

            throw new RunFailedException("{$msg}. Run ID: {$runId}");
        }

        if ($status === 'stopped') {
            throw new RunFailedException("Cloud run was stopped. Run ID: {$runId}");
        }

        return new CloudRun($runId, $testId, $status);
    }

    private function throwCloudError(string $errorType, string $message): void
    {
        match ($errorType) {
            'authentication' => throw new AuthenticationException($message),
            'plan_limit' => throw new PlanLimitException($message),
            'connection' => throw new CloudConnectionException($message),
            'timeout' => throw new CloudTimeoutException($message),
            default => throw new CloudException($message),
        };
    }

    /**
     * The stdin payload of a run: the definition with the target defaults the engine needs,
     * plus the cloud keys of a cloud run.
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when some scenarios have a weight and others don't, or a data file is missing
     * @throws VoltTestException when a scenario or the load can't be written
     */
    private function runPayload(): array
    {
        $payload = $this->withScenarios($this->config->toRunArray(), forRun: true);

        if ($this->cloudApiKey !== null) {
            $payload['cloud'] = true;
            $payload['api_key'] = $this->cloudApiKey;
            $payload['cloud_timeout'] = $this->cloudTimeout;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $testLevel
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when some scenarios have a weight and others don't, or, for a run,
     *                         a data file is missing
     * @throws VoltTestException when a scenario can't be written
     */
    private function withScenarios(array $testLevel, bool $forRun): array
    {
        $this->checkWeights();
        $this->checkRelativeUrls();
        $testLevel['scenarios'] = array_map(
            static fn (Scenario|ImportedScenario $scenario): array|\stdClass => match (true) {
                $scenario instanceof ImportedScenario => $scenario->definition(),
                $forRun => $scenario->toRunArray(),
                default => $scenario->toArray(),
            },
            $this->scenarios
        );

        return $testLevel;
    }

    /**
     * Checks only scenarios added with scenario(); fromJson() scenarios are kept as written.
     *
     * @throws ConfigException when a step URL is a path and target() was not called
     */
    private function checkRelativeUrls(): void
    {
        if ($this->config->hasBaseUrl()) {
            return;
        }
        foreach ($this->scenarios as $scenario) {
            $relative = $scenario instanceof Scenario ? $scenario->firstRelativeUrl() : null;
            if ($relative !== null) {
                throw new ConfigException(sprintf(
                    "scenario '%s', step '%s': the URL '%s' is a path, so set the base URL with target() first, "
                        . "such as \$test->target('https://api.example.com'), or use an absolute URL",
                    $scenario->getName(),
                    $relative[0],
                    $relative[1]
                ));
            }
        }
    }

    /**
     * Counts only scenarios added with scenario(); fromJson() scenarios are kept as written.
     *
     * @throws ConfigException when some scenarios have a weight and others don't
     */
    private function checkWeights(): void
    {
        $built = array_filter($this->scenarios, static fn (Scenario|ImportedScenario $s): bool => $s instanceof Scenario);
        $unweighted = [];
        foreach ($built as $scenario) {
            if ($scenario->getWeight() === null) {
                $unweighted[] = "'" . $scenario->getName() . "'";
            }
        }

        if ($unweighted !== [] && count($unweighted) < count($built)) {
            throw new ConfigException(sprintf(
                'Give every scenario a weight, or none. These scenarios have no weight: %s',
                implode(', ', $unweighted)
            ));
        }
    }

    /**
     * @param array<array-key, mixed> $fields
     *
     * @throws ConfigException when the load keys don't form one constant or staged load
     */
    private static function importLoad(array $fields): Load
    {
        $virtualUsers = $fields['virtual_users'] ?? 0;
        if (! is_int($virtualUsers) || $virtualUsers < 0) {
            throw new ConfigException('fromJson(): virtual_users must be an integer of 0 or more, got ' . self::describe($virtualUsers));
        }
        $stages = $fields['stages'] ?? [];
        if (! is_array($stages) || ! array_is_list($stages)) {
            throw new ConfigException('fromJson(): stages must be a list, got ' . self::describe($stages));
        }
        $duration = self::importString($fields, 'duration');
        $rampUp = self::importString($fields, 'ramp_up');
        $stopGrace = self::importString($fields, 'stop_grace');
        $rampDownGrace = self::importString($fields, 'ramp_down_grace');
        $hasInitial = array_key_exists('initial_virtual_users', $fields);
        $initial = $fields['initial_virtual_users'] ?? null;
        if ($hasInitial && (! is_int($initial) || $initial < 0)) {
            throw new ConfigException('fromJson(): initial_virtual_users must be an integer of 0 or more, got ' . self::describe($initial));
        }

        if ($stages !== []) {
            foreach (['virtual_users' => $virtualUsers > 0, 'duration' => $duration !== null, 'ramp_up' => $rampUp !== null] as $key => $set) {
                if ($set) {
                    throw new ConfigException(sprintf('fromJson(): %s can\'t be used with stages; leave it out or use a constant load without stages', $key));
                }
            }
            $load = Load::stages(
                is_int($initial) ? $initial : null,
                $rampDownGrace === null ? null : self::importDuration('ramp_down_grace', $rampDownGrace, positive: false),
                $stopGrace === null ? null : self::importDuration('stop_grace', $stopGrace, positive: false),
            );
            foreach ($stages as $i => $stage) {
                [$stageDuration, $target] = self::importStage($i, $stage);
                $load = $load->rampTo($target, over: $stageDuration);
            }

            return $load;
        }

        if ($virtualUsers > 0) {
            if ($hasInitial) {
                throw new ConfigException('fromJson(): initial_virtual_users needs stages; leave it out of a constant load');
            }
            if ($rampDownGrace !== null) {
                throw new ConfigException('fromJson(): ramp_down_grace needs stages; leave it out of a constant load');
            }

            return Load::constant(
                $virtualUsers,
                $duration === null ? null : self::importDuration('duration', $duration, positive: true),
                $rampUp === null ? null : self::importDuration('ramp_up', $rampUp, positive: false),
                $stopGrace === null ? null : self::importDuration('stop_grace', $stopGrace, positive: false),
            );
        }

        throw new ConfigException(
            'fromJson(): virtual_users or stages is needed; fromJson() does not support load set only per scenario yet'
        );
    }

    /**
     * @return array{string, int}
     *
     * @throws ConfigException naming stages[i] or its key when the stage can't be read
     */
    private static function importStage(int $i, mixed $stage): array
    {
        if (! $stage instanceof \stdClass) {
            throw new ConfigException(sprintf('fromJson(): stages[%d] must be an object, got %s', $i, self::describe($stage)));
        }
        $keys = get_object_vars($stage);
        foreach (array_keys($keys) as $key) {
            if ($key !== 'duration' && $key !== 'target') {
                throw new ConfigException(sprintf("fromJson() does not support stages[%d].%s yet", $i, $key));
            }
        }
        $duration = $keys['duration'] ?? null;
        if (! is_string($duration)) {
            throw new ConfigException(sprintf('fromJson(): stages[%d].duration must be a string, got %s', $i, self::describe($duration)));
        }
        $target = $keys['target'] ?? null;
        if (! is_int($target) || $target < 0) {
            throw new ConfigException(sprintf('fromJson(): stages[%d].target must be an integer of 0 or more, got %s', $i, self::describe($target)));
        }

        return [self::importDuration(sprintf('stages[%d].duration', $i), $duration, positive: true), $target];
    }

    /**
     * @throws ConfigException when target is not an object of url, idle_timeout and base_url strings
     */
    private static function importTarget(Configuration $config, mixed $target): void
    {
        if (! $target instanceof \stdClass) {
            throw new ConfigException('fromJson(): target must be an object, got ' . self::describe($target));
        }
        $keys = get_object_vars($target);
        foreach (array_keys($keys) as $key) {
            if (! in_array($key, self::IMPORT_TARGET_KEYS, true)) {
                throw new ConfigException(sprintf("fromJson() does not support target.%s yet", $key));
            }
        }
        $url = self::importString($keys, 'url', 'target.');
        if ($url !== null) {
            $config->restoreTargetUrl($url);
        }
        $idleTimeout = self::importString($keys, 'idle_timeout', 'target.');
        if ($idleTimeout !== null) {
            $config->restoreIdleTimeout(self::importDuration('target.idle_timeout', $idleTimeout, positive: true));
        }
        $baseUrl = self::importString($keys, 'base_url', 'target.');
        if ($baseUrl !== null) {
            $config->restoreBaseUrl($baseUrl);
        }
    }

    /**
     * @return list<ImportedScenario>
     *
     * @throws ConfigException naming the path of the first value fromJson() can't keep
     */
    private static function importScenarios(mixed $scenarios, string $json): array
    {
        if (! is_array($scenarios) || ! array_is_list($scenarios)) {
            throw new ConfigException('fromJson(): scenarios must be a list, got ' . self::describe($scenarios));
        }
        // json_decode() loses number literals (19.90, -0, big integers) and string escapes, so bodies and check numbers are taken from the text.
        if (BodyJsonScanner::needsScan($scenarios, $json)) {
            $tree = BodyJsonScanner::scan($json)['scenarios'] ?? [];
            BodyJsonScanner::restore($scenarios, is_array($tree) ? $tree : [], 'scenarios');
        }
        $imported = [];
        $seen = [];
        foreach ($scenarios as $i => $scenario) {
            $path = sprintf('scenarios[%d]', $i);
            if (! $scenario instanceof \stdClass) {
                throw new ConfigException(sprintf('fromJson(): %s must be an object, got %s', $path, self::describe($scenario)));
            }
            $name = $scenario->name ?? null;
            if (! is_string($name) || trim($name) === '') {
                throw new ConfigException(sprintf('fromJson(): %s.name must be a non-blank string, got %s', $path, self::describe($name)));
            }
            if (isset($seen[$name])) {
                throw new ConfigException(sprintf(
                    "fromJson(): %s.name '%s' is already used; scenario names must be unique",
                    $path,
                    $name
                ));
            }
            $seen[$name] = true;
            self::checkKeepable($scenario, $path);
            $imported[] = new ImportedScenario($name, $scenario);
        }

        return $imported;
    }

    /**
     * Refuses what json_encode() would not write back as read: floats (number literals such as 1.50
     * or 1e3 would change) not kept as text, and a body_json that is not an object or array.
     *
     * @throws ConfigException naming the full path
     */
    private static function checkKeepable(mixed $value, string $path): void
    {
        if (is_float($value)) {
            throw new ConfigException(sprintf(
                is_finite($value)
                    ? 'fromJson() can\'t keep the number at %s yet; in scenarios, only integers within 64 bits, numbers in body_json, and a check\'s equals or contains number are supported'
                    : 'fromJson(): the number at %s is out of range: the definition format reads numbers as 64-bit floats',
                $path
            ));
        }
        if ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $key => $child) {
                $childPath = $path . '.' . $key;
                if ($key === 'body_json' && ! $child instanceof RawJson) {
                    throw new ConfigException(sprintf(
                        $child instanceof \stdClass || is_array($child)
                            ? 'fromJson(): %s could not be kept exactly as written (got %s); please report this with the definition'
                            : 'fromJson(): %s must be a JSON object or array, got %s',
                        $childPath,
                        self::describe($child)
                    ));
                }
                self::checkKeepable($child, $childPath);
            }

            return;
        }
        if (is_array($value)) {
            foreach ($value as $i => $child) {
                self::checkKeepable($child, sprintf('%s[%d]', $path, $i));
            }
        }
    }

    /**
     * A string field, or null when it is absent or "" (the zero value means not set).
     *
     * @param array<array-key, mixed> $fields
     *
     * @throws ConfigException when the value is not a string
     */
    private static function importString(array $fields, string $key, string $prefix = ''): ?string
    {
        if (! array_key_exists($key, $fields)) {
            return null;
        }
        $value = $fields[$key];
        if (! is_string($value)) {
            throw new ConfigException(sprintf('fromJson(): %s%s must be a string, got %s', $prefix, $key, self::describe($value)));
        }

        return $value === '' ? null : $value;
    }

    /**
     * The top-level thresholds as setThresholds() takes them. Every entry is checked here, in
     * order, so each message starts with "fromJson(): " and setThresholds() can't throw.
     *
     * @return list<string|Threshold>
     *
     * @throws ConfigException naming thresholds[i] when an entry is not a valid threshold string or object
     */
    private static function importThresholds(mixed $thresholds): array
    {
        if (! is_array($thresholds)) {
            throw new ConfigException('fromJson(): thresholds must be a list of strings and threshold objects, got ' . self::describe($thresholds));
        }
        $out = [];
        foreach (array_values($thresholds) as $i => $threshold) {
            if ($threshold instanceof \stdClass) {
                $out[] = self::importThresholdObject($i, $threshold);

                continue;
            }
            if (! is_string($threshold) || trim($threshold) === '') {
                throw new ConfigException(sprintf(
                    "fromJson(): thresholds[%d] must be a non-blank string such as 'p95 < 500ms' or a threshold object, got %s",
                    $i,
                    self::describe($threshold)
                ));
            }
            $problem = ThresholdExpression::problem($threshold);
            if ($problem !== null) {
                throw new ConfigException(sprintf('fromJson(): thresholds[%d]: %s', $i, $problem));
            }
            $out[] = $threshold;
        }

        return $out;
    }

    /**
     * A threshold object: {expr, abort_on_fail?, delay_abort?}, keys compared exactly. Without
     * abort_on_fail: true it is written back as the plain string, as the contract writes it.
     *
     * @throws ConfigException naming thresholds[i] or its key when the object is not valid
     */
    private static function importThresholdObject(int $i, \stdClass $object): Threshold
    {
        $fields = get_object_vars($object);
        foreach (array_keys($fields) as $key) {
            if (! in_array($key, ['expr', 'abort_on_fail', 'delay_abort'], true)) {
                throw new ConfigException(sprintf(
                    "fromJson(): thresholds[%d] has the unknown key '%s'; a threshold object takes expr, abort_on_fail and delay_abort",
                    $i,
                    $key
                ));
            }
        }

        if (! array_key_exists('expr', $fields)) {
            throw new ConfigException(sprintf('fromJson(): thresholds[%d].expr is required', $i));
        }
        $expr = $fields['expr'];
        if (! is_string($expr)) {
            throw new ConfigException(sprintf('fromJson(): thresholds[%d].expr must be a string, got %s', $i, self::describe($expr)));
        }
        if (trim($expr) === '') {
            throw new ConfigException(sprintf('fromJson(): thresholds[%d].expr is required', $i));
        }

        $abort = $fields['abort_on_fail'] ?? false;
        if (array_key_exists('abort_on_fail', $fields) && ! is_bool($fields['abort_on_fail'])) {
            throw new ConfigException(sprintf(
                'fromJson(): thresholds[%d].abort_on_fail must be true or false, got %s',
                $i,
                self::describe($fields['abort_on_fail'])
            ));
        }
        // '' counts as not set; '0' is a valid delay.
        $delay = self::importString($fields, 'delay_abort', sprintf('thresholds[%d].', $i));

        $problem = ThresholdExpression::problem($expr);
        if ($problem !== null) {
            throw new ConfigException(sprintf('fromJson(): thresholds[%d].expr: %s', $i, $problem));
        }
        if ($delay !== null) {
            if ($abort !== true) {
                throw new ConfigException(sprintf('fromJson(): thresholds[%d].delay_abort only applies with abort_on_fail: true', $i));
            }
            self::importDuration(sprintf('thresholds[%d].delay_abort', $i), $delay, positive: false);
        }

        $rule = Threshold::make($expr);

        return $abort === true ? $rule->abortOnFail($delay) : $rule;
    }

    /**
     * @throws ConfigException naming the key when the value is not a valid duration
     */
    private static function importDuration(string $key, string $value, bool $positive): string
    {
        try {
            return $positive ? DurationArgument::positive($key, $value) : DurationArgument::nonNegative($key, $value);
        } catch (VoltTestException $e) {
            throw new ConfigException('fromJson(): ' . $e->getMessage(), 0, $e);
        }
    }

    private static function describe(mixed $value): string
    {
        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }
}
