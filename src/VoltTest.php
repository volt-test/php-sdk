<?php

namespace VoltTest;

use VoltTest\Checks\Check;
use VoltTest\Checks\Size;
use VoltTest\Cloud\CloudArguments;
use VoltTest\Cloud\CloudClient;
use VoltTest\Cloud\CloudEngine;
use VoltTest\Cloud\DispatchMark;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\EngineException;
use VoltTest\Exceptions\EngineInstallException;
use VoltTest\Exceptions\RunStoppedException;
use VoltTest\Exceptions\UnsupportedByEngineException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Result\Progress;
use VoltTest\Result\Result;
use VoltTest\Result\ResultPrinter;

/**
 * A load test: its settings and its scenarios. Start one with create() or fromJson().
 *
 * `clone $test` gives an independent test: a method you call on one of the two never changes the
 * other. A scenario or step you kept in a variable still belongs to the test it was made on. Only
 * objects are shared: a change to an object you passed to json(), or to one that toArray() returns
 * for a test read by fromJson(), shows in both.
 */
final class VoltTest
{
    private Configuration $config;

    // Top-level keys fromJson() reads; any other key is refused.
    private const IMPORT_KEYS = [
        'schema_version', 'name', 'description', 'virtual_users', 'duration', 'ramp_up', 'stages',
        'initial_virtual_users', 'ramp_down_grace', 'stop_grace', 'http_timeout', 'http_debug', 'target',
        'expected_statuses', 'thresholds', 'http', 'tls', 'cookies', 'vars', 'load', 'scenarios',
    ];

    private const IMPORT_TARGET_KEYS = ['url', 'idle_timeout', 'base_url'];

    private const IMPORT_HTTP_KEYS = [
        'follow_redirects', 'max_redirects', 'version', 'max_body_size', 'discard_bodies', 'connect_timeout',
        'tls_handshake_timeout', 'response_header_timeout',
    ];

    private const IMPORT_TLS_KEYS = ['insecure_skip_verify', 'min_version', 'client_cert', 'client_key', 'ca_cert'];

    // The keys of a test-level load; stop_grace is read flat instead.
    private const IMPORT_LOAD_KEYS = ['type', 'rate', 'time_unit', 'duration', 'stages', 'preallocated_virtual_users', 'max_virtual_users'];

    // The keys of a scenario's load, and the ones each type takes besides type and stop_grace.
    private const SCENARIO_LOAD_KEYS = [
        'type', 'rate', 'time_unit', 'duration', 'stages', 'virtual_users', 'preallocated_virtual_users',
        'max_virtual_users', 'initial_virtual_users', 'stop_grace', 'ramp_down_grace',
    ];

    private const SCENARIO_LOAD_TYPE_KEYS = [
        'constant' => ['virtual_users', 'duration'],
        'stages' => ['stages', 'initial_virtual_users', 'ramp_down_grace'],
        'rate' => ['rate', 'time_unit', 'duration', 'preallocated_virtual_users', 'max_virtual_users'],
        'ramping_rate' => ['time_unit', 'stages', 'preallocated_virtual_users', 'max_virtual_users'],
    ];

    /** @var list<ScenarioBuilder|ImportedScenario> In the order they were added; fromJson() scenarios come first. */
    private array $scenarios = [];

    // Created by the first run(), so building a test never looks up or downloads the engine.
    private ?ProcessManager $processManager = null;

    private ?Engine $engine = null;

    private bool $histograms = false;

    // Null until cloud() has returned a client.
    private ?DispatchMark $dispatchMark = null;

    private function __construct(string $name, string $description, bool $addErrorLimit = true)
    {
        // Here, not in cloud(): an app's shutdown function that throws or exits skips every later one.
        ShutdownStop::register();
        $this->config = new Configuration($name, $description, $addErrorLimit);
    }

    public function __clone()
    {
        $this->config = clone $this->config;
        foreach ($this->scenarios as $i => $scenario) {
            $this->scenarios[$i] = clone $scenario;
        }
        // cloud() was never called on the copy.
        $this->dispatchMark = null;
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
     * The test Scenario::run() runs: the class as its only scenario, without its weight, and named
     * after it. The class is used only once $http and $tls are checked.
     *
     * @internal
     *
     * @param class-string<Scenario> $class
     * @param array{timeout?: Duration|string, idleTimeout?: Duration|string, debug?: bool, followRedirects?: bool, maxRedirects?: int, version?: string, maxBodySize?: string, discardBodies?: bool, connectTimeout?: Duration|string, tlsHandshakeTimeout?: Duration|string, responseHeaderTimeout?: Duration|string} $http
     * @param array{insecureSkipVerify?: bool, minVersion?: string, clientCert?: string, clientKey?: string, caCert?: string} $tls
     * @param array<array-key, mixed> $thresholds
     *
     * @throws ConfigException as Scenario::run() describes
     * @throws VoltTestException when the load can't be written
     */
    public static function forScenario(
        string $class,
        #[\SensitiveParameter]
        string $target,
        ?Load $load,
        array $http,
        #[\SensitiveParameter]
        array $tls,
        array $thresholds,
    ): self {
        OptionsArgument::check('http', $http);
        OptionsArgument::check('tls', $tls);

        $label = UserClass::label($class);
        $test = new self($label, '');
        $test->addScenarios([$class => null], $label . '::run()', alone: true, loadGiven: $load !== null);
        $test->target($target);
        if ($load !== null) {
            $test->load($load);
        }

        return $test->http(...$http)->tls(...$tls)->thresholds($thresholds);
    }

    /**
     * Reads a test definition written by toJson() or another schema_version "2.0" tool.
     *
     * Scenarios are kept exactly as written; only their names, run_once, teardown, load and start_at are checked here, and two
     * scenarios with the same name are refused, as are a null and a key repeated in one object
     * anywhere in scenarios outside a body_json (a repeated body_json keeps the last). Extractors,
     * and object or string thresholds on a scenario or step, come back unchanged. A body_json object or array
     * is kept as its JSON text with only the white space outside strings removed, so numbers such
     * as 19.90 and 12345678901234567890, {} and [], and string escapes are written back as read.
     * A number that is a check's equals or contains value is kept as written too, such as 1.50,
     * -1e3 or -0.
     *
     * Top-level thresholds are checked like thresholds(); each is a string or an object with
     * expr, abort_on_fail and delay_abort. An object without abort_on_fail: true is written back
     * as its expr string. The test keeps the thresholds its JSON has: "failed < 1" is never added, also
     * not after thresholds(). The http object is read as http() takes it, with its eight keys, where 0,
     * "" and discard_bodies: false mean not set; a repeated top-level http key is refused, and its
     * messages never repeat a value. The tls
     * object is read and checked as tls() takes it, where "" and insecure_skip_verify: false mean
     * not set; its messages never repeat a value. The top-level load object, of type rate or
     * ramping_rate, is read as Load::rate() and Load::rampingRate() take it, with stop_grace read
     * from the top level; 0 and "" mean not set, except that rate (for type rate) and
     * preallocated_virtual_users are required, and a repeated top-level load key, or a repeated stages
     * key inside it, is refused. Its messages, and those for stop_grace beside it, never repeat a value
     * either. A scenario's load and start_at are checked as strictly, by the rules for the load's
     * type, and written back as read; start_at needs a load. When every load scenario has its own
     * load, the test-level load keys apply to none and each that holds a value is refused.
     *
     * The top-level cookies and vars objects are read and checked as cookies() and vars() take
     * them, where {} means not set; null and a repeated top-level cookies or vars key are refused,
     * and their messages never repeat a value.
     *
     * Not supported yet: the region_config key, zero http_timeout or target.idle_timeout, a
     * body_json that is not an object or array, and in scenarios any other non-integer number
     * outside body_json. A number beyond the range of a 64-bit float, such as 1e999, is refused.
     *
     * Example: $test = VoltTest::fromJson(file_get_contents('checkout.json'));
     *
     * @throws ConfigException naming the JSON key when the definition can't be read or isn't supported
     */
    public static function fromJson(#[\SensitiveParameter] string $json): self
    {
        try {
            $decoded = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // Not passed on: json_decode()'s exception has the text, which may hold a tls key, in its trace.
            throw new ConfigException('fromJson(): not valid JSON: ' . $e->getMessage(), 0, new \JsonException($e->getMessage(), $e->getCode()));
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
        // The definition format merges repeated load objects key by key; json_decode() keeps the last.
        if (array_key_exists('load', $fields) && BodyJsonScanner::topLevelKeyCount($json, 'load') > 1) {
            throw new ConfigException("fromJson(): the top-level key 'load' appears more than once; keep one load object");
        }
        // The definition format decodes a repeated stages list into the same stages, element by element.
        if (($fields['load'] ?? null) instanceof \stdClass && property_exists($fields['load'], 'stages')
            && BodyJsonScanner::keyCountIn($json, 'load', 'stages') > 1) {
            throw new ConfigException("fromJson(): the load key 'stages' appears more than once; keep one stages list");
        }
        // The definition format merges repeated scenarios lists element by element.
        if (array_key_exists('scenarios', $fields) && BodyJsonScanner::topLevelKeyCount($json, 'scenarios') > 1) {
            throw new ConfigException("fromJson(): the top-level key 'scenarios' appears more than once; keep one scenarios list");
        }
        // The definition format merges repeated http objects key by key.
        if (array_key_exists('http', $fields) && BodyJsonScanner::topLevelKeyCount($json, 'http') > 1) {
            throw new ConfigException("fromJson(): the top-level key 'http' appears more than once; keep one http object");
        }
        // The definition format merges repeated cookies objects key by key.
        if (array_key_exists('cookies', $fields) && BodyJsonScanner::topLevelKeyCount($json, 'cookies') > 1) {
            throw new ConfigException("fromJson(): the top-level key 'cookies' appears more than once; keep one cookies object");
        }
        // The definition format merges repeated vars objects key by key.
        if (array_key_exists('vars', $fields) && BodyJsonScanner::topLevelKeyCount($json, 'vars') > 1) {
            throw new ConfigException("fromJson(): the top-level key 'vars' appears more than once; keep one vars object");
        }
        // Taken out first, so the frames of the helpers below that get $fields never hold a tls key, a cookie or a var.
        $hasTls = array_key_exists('tls', $fields);
        $tls = $fields['tls'] ?? null;
        $hasCookies = array_key_exists('cookies', $fields);
        $cookies = $fields['cookies'] ?? null;
        $hasVars = array_key_exists('vars', $fields);
        $vars = $fields['vars'] ?? null;
        unset($fields['tls'], $fields['cookies'], $fields['vars']);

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
        $test = new self($name, self::importString($fields, 'description') ?? '', addErrorLimit: false);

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

        if (array_key_exists('http', $fields)) {
            self::importHttp($test->config, $fields['http']);
        }

        if ($hasTls) {
            $test->config->setTls(self::importTls($tls));
        }
        if ($hasCookies) {
            $test->config->setCookies(self::importCookies($cookies));
        }
        if ($hasVars) {
            $test->config->setVars(self::importVars($vars));
        }

        if (array_key_exists('scenarios', $fields)) {
            $test->scenarios = self::importScenarios($fields['scenarios'], $json);
        }
        // After the scenarios: when every load scenario has its own load, the flat load keys apply to none.
        $load = self::importLoad($fields, self::ownLoadOnly($test->scenarios));
        if ($load !== null) {
            $test->config->setLoad($load);
        }

        return $test;
    }

    /**
     * Sets the load model; a later call replaces an earlier one. It runs the scenarios without a
     * load() of their own. When every load scenario has its own load(), toArray(), run() and
     * cloud() throw if this is set, so leave it out. Without any load, one virtual user runs one
     * iteration.
     *
     * Example: $test->load(Load::constant(virtualUsers: 100, duration: '5m'))
     * Example: $test->load(Load::rate(rps: 50, duration: '5m', preallocatedVirtualUsers: 30, maxVirtualUsers: 100))
     *
     * @throws VoltTestException when a Load::stages() or Load::rampingRate() has no rampTo() or hold()
     *                           step, or a Load::rampingRate() never goes above a rate of 0
     */
    public function load(Load $load): self
    {
        $this->config->setLoad($load);

        return $this;
    }

    /**
     * Sets the base URL that step URLs starting with "/" are appended to; a later call replaces it.
     *
     * Example: $test->target('https://api.example.com')
     * Example: $test->target('${BASE_URL}')
     *
     * @param string $baseUrl An absolute http(s) URL, or a value starting with ${, without a query
     *                        string or fragment. An absolute URL is also the target URL shown in reports.
     *
     * @throws ConfigException naming target.base_url when the value is not accepted
     */
    public function target(#[\SensitiveParameter] string $baseUrl): self
    {
        $this->config->setBaseUrl($baseUrl);

        return $this;
    }

    /**
     * Sets HTTP options. Only the arguments given change anything.
     *
     * Example: $test->http(timeout: '10s', idleTimeout: Duration::seconds(30), debug: true)
     * Example: $test->http(followRedirects: false)
     * Example: $test->http(maxRedirects: 3, version: '1.1')
     * Example: $test->http(maxBodySize: '4mib')
     * Example: $test->http(discardBodies: true)
     * Example: $test->http(connectTimeout: '5s', tlsHandshakeTimeout: '5s', responseHeaderTimeout: Duration::seconds(20))
     *
     * @param Duration|string|null $timeout Timeout of each request, greater than zero (engine default '30s').
     * @param Duration|string|null $idleTimeout How long an idle keep-alive connection stays open, greater
     *                                          than zero (engine default '30s').
     * @param bool|null $debug Log request and response details.
     * @param bool|null $followRedirects Follow redirects (engine default true). With false, checks and
     *                                   extractors see the 3xx response. Step::followRedirects() overrides it.
     * @param int|null $maxRedirects Most redirects one request follows, 1 or more (engine default 10); a
     *                               request that needs more fails with too_many_redirects. There is no
     *                               0: use followRedirects: false.
     * @param string|null $version '1.1' forces HTTP/1.1, the only value. Leave it out to use HTTP/2 when
     *                             the server offers it over TLS, else HTTP/1.1.
     * @param string|null $maxBodySize Most bytes of a response body kept for checks and extractors, from 1
     *                                 byte to '1gib' (engine default '1mib'): a number of bytes, or a number
     *                                 and a unit (b, kb, mb, gb, kib, mib or gib; kb is 1000 bytes, kib
     *                                 1024), any case. The rest of a longer body is read and dropped.
     * @param bool|null $discardBodies Read and drop every response body without keeping it (engine default
     *                                 false). A step with an assert(), or a body check or extractor that
     *                                 reads the body, keeps its body, and Step::discardBody() overrides it
     *                                 for one step.
     * @param Duration|string|null $connectTimeout Most time to open a TCP connection, greater than zero
     *                                             (engine default '10s').
     * @param Duration|string|null $tlsHandshakeTimeout Most time for the TLS handshake, greater than zero
     *                                                  (engine default '10s').
     * @param Duration|string|null $responseHeaderTimeout Most time to wait for the response headers once
     *                                                    the request is sent, greater than zero (by default
     *                                                    only timeout applies).
     *
     * @throws ConfigException when a timeout is not a duration greater than zero, maxRedirects is
     *                         below 1, version is not '1.1', or maxBodySize is not a size from 1 byte
     *                         to '1gib'; nothing is changed then
     */
    public function http(
        Duration|string|null $timeout = null,
        Duration|string|null $idleTimeout = null,
        ?bool $debug = null,
        ?bool $followRedirects = null,
        ?int $maxRedirects = null,
        ?string $version = null,
        ?string $maxBodySize = null,
        ?bool $discardBodies = null,
        Duration|string|null $connectTimeout = null,
        Duration|string|null $tlsHandshakeTimeout = null,
        Duration|string|null $responseHeaderTimeout = null,
    ): self {
        $this->config->setHttp(
            $timeout,
            $idleTimeout,
            $debug,
            $followRedirects,
            $maxRedirects,
            $version,
            $maxBodySize,
            $discardBodies,
            $connectTimeout,
            $tlsHandshakeTimeout,
            $responseHeaderTimeout,
        );

        return $this;
    }

    /**
     * Sets TLS options for requests to https URLs. A later call replaces all of them, and a call
     * that sets nothing removes them.
     *
     * clientCert, clientKey and caCert each take a file path or inline PEM, a value with a
     * -----BEGIN line. For run(), a relative path is resolved against the current directory and
     * each file must exist. cloud() needs inline PEM, e.g. file_get_contents('certs/client.pem'):
     * the cloud refuses file paths. An inline client key is a private key stored with the test as
     * written: toArray(), toJson() and the stored cloud test hold it, so prefer a path for local
     * and CI runs. The engine checks the PEM itself when the test runs.
     *
     * Example: $test->tls(insecureSkipVerify: true)
     * Example: $test->tls(clientCert: 'certs/client.pem', clientKey: 'certs/client-key.pem', caCert: 'certs/ca.pem')
     *
     * @param bool $insecureSkipVerify Skip verification of the server's certificate, e.g. for a staging server
     *                                 with a self-signed one; caCert then has no effect.
     * @param string|null $minVersion Lowest TLS version to accept: '1.0', '1.1', '1.2' or '1.3' (engine default '1.2').
     * @param string|null $clientCert Client certificate for mutual TLS; needs clientKey.
     * @param string|null $clientKey Unencrypted private key of clientCert; needs clientCert.
     * @param string|null $caCert Certificates trusted for the server, besides the system ones.
     *
     * @throws ConfigException naming the argument, never its value, when minVersion is not one of
     *                         the four versions, a value is blank, a value without a -----BEGIN line
     *                         has a line break, or only one of clientCert and clientKey is given;
     *                         nothing is changed then
     */
    public function tls(
        bool $insecureSkipVerify = false,
        #[\SensitiveParameter]
        ?string $minVersion = null,
        #[\SensitiveParameter]
        ?string $clientCert = null,
        #[\SensitiveParameter]
        ?string $clientKey = null,
        #[\SensitiveParameter]
        ?string $caCert = null,
    ): self {
        $this->config->setTls(Tls::fromArguments($insecureSkipVerify, $minVersion, $clientCert, $clientKey, $caCert));

        return $this;
    }

    /**
     * Sets cookies every request sends, by name. A scenario's or a step's cookies() of the same
     * name replaces one, and so does a cookie a response set, for as long as the scenario keeps it
     * (see ScenarioBuilder::cookies()). They are not kept with the cookies responses set, so
     * Step::clearCookies() leaves them. A later call replaces them all, and an empty array removes
     * them. The values are part of the test: toArray(), toJson() and the stored cloud test hold
     * them, so use ${env.NAME} for a secret.
     *
     * Example: $test->cookies(['locale' => 'en-GB', 'session' => '${env.SESSION_ID}'])
     *
     * @param array<array-key, mixed> $cookies Values by cookie name. A name is an HTTP token: letters, digits
     *                                         and !#$%&'*+-.^_`|~. A value is a string, which may hold ${...}
     *                                         references. Outside them it can't hold a space, '"', ',', ';',
     *                                         '\', a control character or non-ASCII: the engine refuses such a
     *                                         test before it starts, and fails a request whose ${...} value
     *                                         resolves to one.
     *
     * @throws ConfigException naming the cookie, never its value, when a name is not a cookie name, or
     *                         a value is not a string, is not valid UTF-8 or holds a CR, LF or NUL;
     *                         nothing is changed then
     */
    public function cookies(#[\SensitiveParameter] array $cookies): self
    {
        $this->config->setCookies(Cookies::check($cookies, 'cookies()'));

        return $this;
    }

    /**
     * Sets variables every iteration starts with, read as ${name} in the steps. They have the
     * lowest precedence: a CSV column or JSON key, an extracted value or a built-in of the same
     * name wins, and a scenario's vars() of the same name replaces one. A ${name} with no value
     * anywhere is sent as written, but encoded in a URL path ($%7Bname%7D) and in a form() field
     * (%24%7Bname%7D). A variable whose extractor found nothing is sent empty. A later call replaces
     * them all, and an empty array removes them. The values are part of the test: toArray(), toJson()
     * and the stored cloud test hold them, so use ${env.NAME} for a secret.
     *
     * Example: $test->vars(['currency' => 'EUR', 'api-version' => '2'])
     *
     * @param array<array-key, mixed> $vars Values by name. A name is ASCII letters, digits, '_' and '-',
     *                                      and not 'env' or 'fake'. A value is a string, written as
     *                                      given; it may hold ${...} references, but not to another var.
     *
     * @throws ConfigException naming the var, never its value, when a name is not a variable name or
     *                         is reserved, or a value is not a string; nothing is changed then
     */
    public function vars(#[\SensitiveParameter] array $vars): self
    {
        $this->config->setVars(Vars::check($vars, 'vars()'));

        return $this;
    }

    /**
     * Asks the engine for each step's response time histogram in run()'s result, read with
     * StepResult::histogram(). Off by default; cloud() refuses a test with it on.
     *
     * Example: $result = $test->histograms()->run(); $result->scenario('Shop')->step('Home')->histogram();
     */
    public function histograms(bool $on = true): self
    {
        $this->histograms = $on;

        return $this;
    }

    /**
     * Sets the HTTP status codes that count as a successful request for steps without a status
     * check. The list replaces the default, 200 to 399, so name every status that is right. An empty
     * list clears it; a later call replaces it.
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
     * Sets pass/fail limits (thresholds) for the whole test. An empty list clears yours; a later call
     * replaces them.
     *
     * Without a limit on error_rate or failed here, "failed < 1" is added, except to a test read by
     * fromJson(): one failed request makes the result Failed. A limit on a scenario or a step does not
     * replace it. For a stress test that accepts failed requests, 'error_rate <= 100%' allows all of
     * them. The result is still Failed when no request got any answer, or when a `checkStatus()` without
     * `onFail: OnFail::Record` fails.
     *
     * Example: $test->thresholds(['p95 < 500ms', 'error_rate < 1%'])
     * Example: $test->thresholds([Threshold::p95(below: '500ms'), Threshold::errorRate(below: '1%')->abortOnFail()])
     * Example: $test->thresholds(['error_rate <= 100%'])
     *
     * @param array<array-key, mixed> $thresholds A list of limits, each a string or a `Threshold`.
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
     * Sets the engine binary run() and cloud() start; a later call replaces it. Without it, run() uses
     * Engine::locate(), looked up when the test first runs: VOLTTEST_BINARY when set, else the first
     * `volt-test` on PATH outside `vendor/bin`, else the engine the SDK installs there.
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
     * Renames the test; a later call replaces an earlier one. The text that `run()` prints starts
     * with the name.
     *
     * Example: $test->setName('Checkout at peak')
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

    /**
     * Sets a note about the test, such as what it is for. `toArray()` and `toJson()` have it; the text
     * that `run()` prints doesn't. A later call replaces it, and an empty string removes it.
     *
     * Example: $test->setDescription('Peak traffic on the cart')
     */
    public function setDescription(string $description): self
    {
        $this->config->setDescription($description);

        return $this;
    }

    /**
     * Adds a scenario. Give every scenario a weight, or none: with no weights, each scenario
     * is equally likely. A runOnce() or teardown() scenario, or one with its own load(), takes no
     * weight and is not counted. Names must be unique within the test.
     *
     * Example: $test->scenario('Browse', weight: 70); $test->scenario('Buy', weight: 30);
     *
     * @param int|null $weight Relative chance that an iteration runs this scenario, at least 1.
     *
     * @throws ConfigException when the name is blank or already used, or the weight is below 1
     */
    public function scenario(string $name, ?int $weight = null, string $description = ''): ScenarioBuilder
    {
        if (trim($name) === '') {
            throw new ConfigException('name must not be blank: pass the scenario name to scenario()');
        }
        if ($this->isNameUsed($name)) {
            throw new ConfigException(sprintf(
                "scenario name '%s' is already used; scenario names must be unique",
                $name
            ));
        }
        if ($weight !== null && $weight < 1) {
            throw new ConfigException(sprintf(
                "scenario('%s') weight must be 1 or more, got %d; leave it out for no weight",
                $name,
                $weight
            ));
        }
        $scenario = new ScenarioBuilder($name, $description, $weight);
        $this->scenarios[] = $scenario;

        return $scenario;
    }

    /**
     * Adds scenario classes after the scenarios already added. Each entry is a class name, an object,
     * or a class name => weight. Pass an object when the constructor needs arguments; its weight
     * comes from its configure(). To use one class twice, pass two objects that set different names:
     * PHP keeps only the last entry when an array has the same class name twice as a key.
     * Entries without a class name as key must be a list, with the keys 0, 1, 2 and so on: pass a
     * filtered list through array_values().
     *
     * After a run, Result::scenario() finds the result of a scenario by its class or its name.
     *
     * A weight given here wins over the one configure() sets, and null removes that one. The rules of
     * scenario() apply to the names and weights. When this throws, none of its scenarios is added.
     *
     * Example: $test->scenarios([BuyerScenario::class => 70, VisitorScenario::class => 30])
     * Example: $test->scenarios([new BuyerScenario('de'), VisitorScenario::class])
     *
     * @param array<int|class-string<Scenario>, class-string<Scenario>|Scenario|int|null> $items
     *
     * @throws ConfigException when an entry is not one of these, an integer key is not the next list
     *                         position, a class can't be created from its name, a weight is below 1,
     *                         a scenario name is already used, or configure() or steps() sets
     *                         something that is not accepted
     */
    public function scenarios(#[\SensitiveParameter] array $items): self
    {
        $this->addScenarios($items, 'scenarios()');

        return $this;
    }

    /**
     * Adds the entries of scenarios(), or the one class Scenario::run() runs, which also names the test.
     *
     * @param array<int|class-string<Scenario>, class-string<Scenario>|Scenario|int|null> $items
     * @param string $caller how a message about a class starts: "scenarios()"
     * @param bool $alone whether run() runs the class; $items is then its name => null
     * @param bool $loadGiven with $alone, whether run() got a load
     *
     * @throws ConfigException as scenarios() describes, or, with $alone, when the class can't run alone
     */
    private function addScenarios(#[\SensitiveParameter] array $items, string $caller, bool $alone = false, bool $loadGiven = false): void
    {
        $added = [];
        $entry = 0;
        $position = 0;
        foreach ($items as $key => $item) {
            // Otherwise weight => class name would be read as a list, and its weights lost.
            if (is_int($key) && $key !== $position++) {
                throw new ConfigException(sprintf(
                    'scenarios(): the key %d is neither a class name nor the next list position, %d; '
                        . 'to set a weight, use class name => weight or configure(); if this is a filtered list, pass it through array_values()',
                    $key,
                    $position - 1
                ));
            }
            $weight = is_string($key) ? self::itemWeight($key, $item) : null;
            $scenario = $alone && is_string($key)
                ? self::aloneScenario($key, $caller)
                : self::itemScenario(is_string($key) ? $key : $item, $entry++);
            $class = UserClass::label($scenario::class);
            // Only the name of an anonymous class has more than its label.
            $anonymous = $class !== $scenario::class;
            $folder = UserClass::folder($scenario);
            $builder = new ScenarioBuilder(
                $anonymous ? $class : UserClass::shortName($class),
                folder: $folder,
                class: UserClass::key($scenario::class)
            );
            $config = new ScenarioConfig($builder);

            // Called from here, not from a helper: no frame takes the object or the builder as an argument.
            try {
                $scenario->configure($config);
            } finally {
                $config->close();
            }
            if ($alone) {
                self::checkAlone($caller, $builder->isLoad(), $builder->hasOwnLoad(), $loadGiven);
            }
            if (is_string($key)) {
                $builder->weigh($weight);
            }
            $name = $builder->getName();
            if ($anonymous && $name === $class) {
                throw new ConfigException($caller . ': an anonymous class has no name of its own; set one with $c->name() in configure()');
            }
            if ($this->isNameUsed($name, $added)) {
                throw new ConfigException(sprintf(
                    "scenario name '%s' is already used; scenario names must be unique. "
                        . 'It is the name of %s; set another with $c->name() in configure()',
                    $name,
                    $class
                ));
            }
            $scenario->steps(new Steps($builder, origin: new StepsOrigin($folder)));
            $added[] = $builder;
            if ($alone) {
                $this->config->setName($name);
            }
        }
        array_push($this->scenarios, ...$added);
    }

    /**
     * The scenario object of the class Scenario::run() runs. A static call can't take an object, so
     * the messages point to scenarios().
     *
     * @param class-string<Scenario> $class
     *
     * @throws ConfigException when the class can't be created from its name
     */
    private static function aloneScenario(string $class, string $caller): Scenario
    {
        $label = UserClass::label($class);
        if ((new \ReflectionClass($class))->isAbstract()) {
            throw new ConfigException(sprintf('%s: %s is abstract; call run() on a class that extends it', $caller, $label));
        }
        // 'new Scenario@anonymous(...)' is not PHP.
        $instead = $label === $class ? 'use VoltTest::create() and scenarios([new %s(...)])' : 'use VoltTest::create() and pass the object to scenarios()';

        return UserClass::create($class, Scenario::class, $caller, $instead);
    }

    /**
     * @param string $caller as addScenarios() takes it
     *
     * @throws ConfigException when a scenario can't run alone as its configure() left it
     */
    private static function checkAlone(string $caller, bool $isLoad, bool $hasOwnLoad, bool $loadGiven): void
    {
        $problem = match (true) {
            ! $isLoad => ": a runOnce() or teardown() scenario can't run alone; pass it to scenarios() next to a scenario that runs under load",
            ! $hasOwnLoad && ! $loadGiven => ' needs a load: pass load:, or call $c->load() in configure()',
            $hasOwnLoad && $loadGiven => ': the class sets its own load; leave out load:, or remove $c->load() from configure()',
            default => null,
        };
        if ($problem !== null) {
            throw new ConfigException($caller . $problem);
        }
    }

    /**
     * The weight of a class name => weight entry of scenarios().
     *
     * @throws ConfigException when it is neither null nor a whole number of 1 or more
     */
    private static function itemWeight(string $class, #[\SensitiveParameter] mixed $weight): ?int
    {
        if ($weight === null || (is_int($weight) && $weight >= 1)) {
            return $weight;
        }
        // A scenario as the value, so the key was meant as its name.
        if (($weight instanceof Scenario || (is_string($weight) && class_exists($weight))) && ! class_exists($class)) {
            throw new ConfigException(sprintf(
                "scenarios(): '%s' is not a class, so it can't be a key; to name a scenario, call \$c->name() in its configure()",
                UserClass::label($class)
            ));
        }

        throw new ConfigException(sprintf(
            "scenarios(): the weight of '%s' must be a whole number of 1 or more, or null for none, got %s",
            UserClass::label($class),
            is_int($weight) ? $weight : get_debug_type($weight)
        ));
    }

    /**
     * The scenario object of an entry of scenarios(), created when the entry is a class name.
     *
     * @param int $entry the entry's position, from 0
     *
     * @throws ConfigException when the entry is not a scenario class or object, or the class can't
     *                         be created from its name
     */
    private static function itemScenario(#[\SensitiveParameter] mixed $item, int $entry): Scenario
    {
        if (is_string($item)) {
            return UserClass::create($item, Scenario::class, 'scenarios()');
        }
        if (! is_object($item)) {
            throw new ConfigException(sprintf(
                'scenarios() entry %d must be a class name, an object or a class name => weight, got %s',
                $entry,
                get_debug_type($item)
            ));
        }
        if (! $item instanceof Scenario) {
            throw new ConfigException(sprintf('scenarios(): %s must extend %s', UserClass::label($item::class), Scenario::class));
        }

        return $item;
    }

    /**
     * Whether a scenario of the test, or one of $added, has the name.
     *
     * @param list<ScenarioBuilder> $added
     */
    private function isNameUsed(string $name, #[\SensitiveParameter] array $added = []): bool
    {
        foreach ([...$this->scenarios, ...$added] as $scenario) {
            if ($scenario->getName() === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * The test definition, schema_version "2.0". Keys that are not set are left out.
     * thresholds includes an added "failed < 1" (see thresholds()), as run() and cloud() send it. A test
     * read by fromJson() never gets one.
     * Scenarios read by fromJson() are their decoded stdClass trees, so empty JSON objects stay objects.
     * Each body_json, and each check's equals or contains number other than a plain integer, in them
     * is an internal object holding the JSON text: toJson() and run() write that text as read, while your own
     * json_encode() writes the decoded value, so 19.90 becomes 19.9.
     *
     * Example: print_r($test->toArray()['thresholds']);
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when some scenarios have a weight and others don't, a step URL is a
     *                         path and target() was not called, a test-level load is set while
     *                         every load scenario has its own load(), or the scenarios break a runOnce(),
     *                         teardown(), load(), oncePerVu(), repeat(), forEach() or step group rule
     * @throws VoltTestException when a scenario or the load can't be written
     */
    public function toArray(): array
    {
        return $this->withScenarios($this->config->toArray(), forRun: false);
    }

    /**
     * The test definition as pretty-printed JSON, for example to keep it in a file. `fromJson()` reads it
     * back.
     *
     * Example: file_put_contents('checkout.json', $test->toJson());
     *
     * @throws ConfigException when some scenarios have a weight and others don't, a step URL is a
     *                         path and target() was not called, the scenarios break a runOnce(),
     *                         teardown(), oncePerVu(), repeat(), forEach() or step group rule, or the
     *                         definition can't be encoded (e.g. invalid UTF-8)
     * @throws VoltTestException when a scenario or the load can't be written
     */
    public function toJson(): string
    {
        return self::encode($this->toArray());
    }

    /**
     * @param array<string, mixed> $definition
     *
     * @throws ConfigException when the definition can't be encoded
     */
    private static function encode(#[\SensitiveParameter] array $definition): string
    {
        try {
            return DefinitionJson::encode($definition, pretty: true);
        } catch (\JsonException $e) {
            throw new ConfigException('The test definition cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Runs the test on this machine, also after cloud(), and returns its result. When the test ends,
     * it prints a short result to stdout: Passed or Failed, why, and the main numbers. Use
     * $printResult: false in a script whose output another program reads, such as JSON, in a cron job,
     * because cron mails what is printed, and in a long-running worker that writes messages of its own
     * to stdout.
     *
     * After a cloud() whose client was dropped before dispatch(), run() throws: in 1.x these two calls
     * started a cloud run.
     *
     * The printed text is for people, and its words can change in any version: read the Result in a
     * script. Addresses in it have no user name, password, query or fragment, and are only
     * "https://..." when it isn't clear where a password ends. A secret in the path of an address does
     * show, and a check without a name can show the value it expects; ${env.NAME} is printed as
     * written, never its value, except that a connection error can show the real host. After a stop
     * signal the text comes before the exception or the call of your own signal handler. Nothing is
     * printed when the engine could not run the test or had to be killed, in a web request, or when the
     * script has closed STDOUT.
     *
     * A run that ends without passing, e.g. a failed threshold, still returns its Result: check
     * $result->passed(). onProgress gets a Progress for each window of about a second while the
     * engine runs. It runs on the loop that reads the engine's output, so a slow callback holds
     * the engine up. An exception in it while the engine runs stops the engine at once, without a
     * result, and run() rethrows the exception.
     *
     * When PHP ends during run(), after exit() or a fatal error such as reaching the memory limit,
     * the engine is stopped too, without a result: it gets a SIGTERM, and is killed when it still
     * runs 2 s later (on Windows it is killed at once). PHP keeps its own exit code.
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
     * order: VOLTTEST_BINARY, then the first `volt-test` on PATH outside `vendor/bin`, then
     * `vendor/bin`, where run() first installs the engine when it is missing or another version: it
     * downloads it, checks its SHA-256 and prints nothing. With an engine from VOLTTEST_BINARY or PATH
     * that can't run 2.0 definitions, or is a 2.0 preview too old for this SDK, run() throws and names
     * where it was found.
     *
     * Example: $result = $test->run(fn (Progress $p) => printf("%s  users: %d\n", $p->elapsed, $p->activeVirtualUsers));
     * Example: $result = $test->run(env: ['TOKEN' => $token]);
     * Example: $result = $test->run(printResult: false); echo $result->toJson();
     *
     * @param (callable(Progress): void)|null $onProgress
     * @param array<array-key, mixed> $env Values for ${env.NAME} in the test, by NAME. They go to the
     *                                     engine as environment variables and are not part of the
     *                                     test. A name missing here is read from the
     *                                     VOLT_TEST_ENV_<NAME> environment variable.
     * @param bool $printResult False prints nothing when the test ends.
     *
     * @throws ConfigException when cloud() was called and its client dropped before dispatch(), the test
     *                         is invalid, env is not valid, a data file, a tls() file
     *                         path or a multipart file given by path is not an existing file (a
     *                         relative multipart path is read from the current directory, or, in a
     *                         scenario or SharedSteps class, from the folder of the class file, which
     *                         can't be in a .phar), VOLTTEST_BINARY is not an executable file, or the
     *                         engine is missing, can't be started or doesn't report its version in time
     * @throws UnsupportedByEngineException when the engine can't run 2.0 definitions, or is a 2.0
     *                                      preview too old for this SDK
     * @throws EngineException when the engine could not run the test, e.g. it refused the
     *                         definition; the message is the engine's
     * @throws RunStoppedException when a signal stopped the run, or PHP got one during it; result()
     *                             holds what the engine wrote, null when it was killed
     * @throws EngineInstallException when the engine has to be installed and the platform is
     *                                 unsupported, the download or its SHA-256 check fails, or the
     *                                 binary can't be written
     */
    public function run(?callable $onProgress = null, #[\SensitiveParameter] array $env = [], bool $printResult = true): Result
    {
        if ($this->dispatchMark !== null && ! $this->dispatchMark->dispatched && $this->dispatchMark->clients === 0) {
            throw new ConfigException('cloud() was called, but no cloud run was started, and run() always runs the test on this machine. '
                . 'For a cloud run, replace run() with cloud(...)->dispatch()->wait()->result(). To run the test here, remove cloud().');
        }
        $variables = EnvArgument::variables($env, 'run()');
        // Built before the engine is looked up or started, so an invalid test fails first.
        $config = $this->runPayload();

        $name = $this->config->getName();
        $onResult = $printResult ? static fn (Result $result) => ResultPrinter::print($name, $result) : null;

        return $this->processManager()->execute($config, $onProgress, $this->histograms, $this->scenarioClasses(), $variables, $onResult);
    }

    /**
     * A client that runs this test in VoltTest Cloud instead of on this machine. It holds the test
     * as it is now. Nothing is sent before CloudClient::dispatch(), which runs the engine that
     * engine() sets, looked up as run() describes. dispatch() throws UnsupportedByEngineException when
     * that engine can't run 2.0 definitions, is a 2.0 preview too old for this SDK, or can't run cloud
     * tests, which need protocol_version 3 or higher.
     *
     * cloud() starts nothing and doesn't make run() a cloud run. When you drop the client before
     * dispatch() and then call run() on the same test, run() throws a ConfigException.
     *
     * The API key and the env values are never part of the test: toArray(), toJson() and the
     * stored cloud test don't hold them. Everything set on the test is, including an inline
     * tls() client key. tls() values must be inline PEM: the cloud refuses file paths. The test's
     * URLs must be public: the cloud refuses localhost and private addresses.
     *
     * Multipart files given by File::path() are uploaded with the test when dispatch() runs; the
     * stored test holds each path as written, so a relative path stays relative. For a relative path
     * in a scenario or SharedSteps class it holds the path from the current directory to the file,
     * such as tests/Load/avatar.png, so start PHP in your project's folder. Don't call chdir() between
     * cloud() and dispatch(), which reads relative paths from the directory PHP is in then.
     * dispatch() fails before anything is sent when the test has a binaryBody() or a File::bytes(),
     * which the cloud does not take, more than 10 multipart file parts across its steps, or a file
     * that is empty or over the cloud's size limits.
     *
     * CloudRun::wait() prints the result as run() does, with the test's name as it is now.
     *
     * Example: $result = $test->cloud(regions: ['us-east-1' => 70, 'eu-west-1' => 30])->dispatch()->wait()->result();
     *
     * @param string|null $apiKey Your VoltTest Cloud API key, which starts with 'vt_'. Null reads the
     *                            VOLTTEST_API_KEY environment variable.
     * @param array<array-key, mixed> $regions Where the load comes from: a list of region codes such
     *                                         as ['us-east-1', 'eu-west-1'], which share the virtual
     *                                         users evenly with the remainder on the first, or a map
     *                                         of region code to percent, adding up to 100. Empty runs in the
     *                                         default region; a stored test that has regions needs
     *                                         them named.
     * @param array<array-key, mixed> $env Values for ${env.NAME} in the test, by NAME. They are sent
     *                                     with each run and not stored with the test. A name missing here
     *                                     is read from the VOLT_TEST_ENV_<NAME> environment variable.
     *
     * @throws ConfigException when the key is missing or malformed, regions or env is not valid,
     *                         histograms() is on, the test is invalid as run() describes, or, when a
     *                         scenario or SharedSteps class has a relative multipart path, its class
     *                         file is not in or below the current directory or PHP runs in the root
     *                         folder of the disk
     * @throws VoltTestException when a scenario or the load can't be written
     */
    public function cloud(
        #[\SensitiveParameter]
        ?string $apiKey = null,
        array $regions = [],
        #[\SensitiveParameter]
        array $env = [],
    ): CloudClient {
        if ($this->histograms) {
            throw new ConfigException('cloud() runs have no histograms: call histograms(false) before cloud()');
        }
        $variables = CloudArguments::environment($apiKey, $env);
        $regionConfig = CloudArguments::regionConfig($regions);

        // A new array encoded here, so neither the test nor a scenario from fromJson() is changed.
        $definition = $this->withScenarios($this->config->toCloudArray(), forRun: true, forCloud: true);
        if ($regionConfig !== []) {
            $definition['region_config'] = $regionConfig;
        }

        $engine = new CloudEngine(
            fn (): ProcessManager => $this->processManager(),
            classes: $this->scenarioClasses(),
            name: $this->config->getName()
        );

        $json = self::encode($definition);
        // Last, so a cloud() that throws leaves nothing behind.
        $this->dispatchMark ??= new DispatchMark();

        return new CloudClient($engine, $json, $variables, $this->dispatchMark);
    }

    /**
     * The names of the scenarios made from each scenario class, in the order of the test.
     *
     * @return array<string, list<string>> by UserClass::key()
     */
    private function scenarioClasses(): array
    {
        $classes = [];
        foreach ($this->scenarios as $scenario) {
            $class = $scenario instanceof ScenarioBuilder ? $scenario->getClass() : null;
            if ($class !== null) {
                $classes[$class][] = $scenario->getName();
            }
        }

        return $classes;
    }

    private function processManager(): ProcessManager
    {
        if ($this->processManager === null) {
            [$binaryPath, $foundIn] = ($this->engine ?? Engine::locate())->resolve();
            $this->processManager = new ProcessManager($binaryPath, $foundIn);
        }

        return $this->processManager;
    }

    /**
     * The stdin payload of a run: the definition with the target defaults the engine needs.
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when some scenarios have a weight and others don't, or a data, multipart or tls file is missing
     * @throws VoltTestException when a scenario or the load can't be written
     */
    private function runPayload(): array
    {
        return $this->withScenarios($this->config->toRunArray(), forRun: true);
    }

    /**
     * @param array<string, mixed> $testLevel
     * @param bool $forRun whether to check the files and write the paths the engine reads
     * @param bool $forCloud with $forRun, whether the cloud stores those paths
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException when some scenarios have a weight and others don't, a test-level load
     *                         is set while every load scenario has its own load(), the scenarios break a
     *                         runOnce(), teardown(), load(), oncePerVu(), repeat(), forEach() or step
     *                         group rule, or, for a run, a data file or a multipart file is missing or
     *                         has no path the engine can read or the cloud can store
     * @throws VoltTestException when a scenario can't be written
     */
    private function withScenarios(#[\SensitiveParameter] array $testLevel, bool $forRun, bool $forCloud = false): array
    {
        $this->checkWeights();
        $this->checkLoadScenario();
        $this->checkRelativeUrls();
        // Decided here, not when scenarios are added, so a plain scenario added later brings the test load back.
        if (self::ownLoadOnly($this->scenarios)) {
            if ($this->config->hasLoad()) {
                throw new ConfigException('the test-level load (load(), or virtual_users, stages or load read by fromJson()) '
                    . 'applies to no scenario: every load scenario has its own load; leave it out');
            }
            // Without load(), the default of one virtual user is the only flat load key.
            unset($testLevel['virtual_users']);
        }
        // A loop, not array_map: no frame takes a scenario, with its cookies and steps, as an argument.
        $testLevel['scenarios'] = [];
        foreach ($this->scenarios as $scenario) {
            if ($forRun && $scenario instanceof ImportedScenario) {
                $scenario->checkFiles();
            }
            $testLevel['scenarios'][] = match (true) {
                $scenario instanceof ImportedScenario => $scenario->definition(),
                $forRun => $scenario->toRunArray($forCloud),
                default => $scenario->toArray(),
            };
        }
        $this->checkForEachVars();

        return $testLevel;
    }

    /**
     * Checks only scenarios added with scenario() or scenarios(); fromJson() scenarios are kept as written.
     *
     * @throws ConfigException when a forEach() sets a variable that vars() has
     */
    private function checkForEachVars(): void
    {
        foreach ($this->scenarios as $scenario) {
            if (! $scenario instanceof ScenarioBuilder) {
                continue;
            }
            foreach ($scenario->forEachVars() as $step => $var) {
                if ($this->config->hasVar($var)) {
                    throw new ConfigException(sprintf(
                        "scenario '%s', step '%s': forEach() var %s is in the test's vars(); use another name",
                        $scenario->getName(),
                        $step,
                        Check::quoteShort($var)
                    ));
                }
            }
        }
    }

    /**
     * Checks only scenarios added with scenario() or scenarios(); fromJson() scenarios are kept as written.
     *
     * @throws ConfigException when a step URL is a path and target() was not called
     */
    private function checkRelativeUrls(): void
    {
        if ($this->config->hasBaseUrl()) {
            return;
        }
        foreach ($this->scenarios as $scenario) {
            $relative = $scenario instanceof ScenarioBuilder ? $scenario->firstRelativeUrl() : null;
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
     * Counts only load scenarios added with scenario() or scenarios(); fromJson() scenarios are kept
     * as written, and runOnce(), teardown() and own load() scenarios take no weight.
     *
     * @throws ConfigException when some scenarios have a weight and others don't
     */
    private function checkWeights(): void
    {
        $built = array_filter(
            $this->scenarios,
            static fn (ScenarioBuilder|ImportedScenario $s): bool => $s instanceof ScenarioBuilder && $s->isLoad() && ! $s->hasOwnLoad()
        );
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
     * Counts fromJson() scenarios too: one is a load scenario unless its run_once or teardown is true.
     *
     * @throws ConfigException when there are scenarios and every one is a runOnce() or teardown() scenario
     */
    private function checkLoadScenario(): void
    {
        if ($this->scenarios === []) {
            return;
        }
        foreach ($this->scenarios as $scenario) {
            $load = $scenario instanceof ScenarioBuilder
                ? $scenario->isLoad()
                : ($scenario->definition()->run_once ?? null) !== true && ($scenario->definition()->teardown ?? null) !== true;
            if ($load) {
                return;
            }
        }

        throw new ConfigException(
            'scenarios must have at least one load scenario, one without run_once or teardown; '
                . 'add a scenario without runOnce() or teardown() for the virtual users to run'
        );
    }

    /**
     * The flat load keys and the top-level load as one Load, or null when every load scenario has
     * its own load. Then each of these keys that holds a value is refused, where 0, "" and []
     * read as not set, except initial_virtual_users, where 0 is a value.
     *
     * @param array<array-key, mixed> $fields
     *
     * @throws ConfigException when the load keys don't form one constant or staged load, or, with
     *                         $ownLoadOnly, a load key holds a value
     */
    private static function importLoad(#[\SensitiveParameter] array $fields, bool $ownLoadOnly): ?Load
    {
        // array_key_exists(), not ??, so a null is refused like the definition format does.
        $virtualUsers = array_key_exists('virtual_users', $fields) ? $fields['virtual_users'] : 0;
        if (! is_int($virtualUsers) || $virtualUsers < 0) {
            throw new ConfigException('fromJson(): virtual_users must be an integer of 0 or more, got ' . self::describe($virtualUsers));
        }
        $stages = array_key_exists('stages', $fields) ? $fields['stages'] : [];
        if (! is_array($stages) || ! array_is_list($stages)) {
            throw new ConfigException('fromJson(): stages must be a list, got ' . self::describe($stages));
        }
        $duration = self::importString($fields, 'duration');
        $rampUp = self::importString($fields, 'ramp_up');
        $hasLoad = array_key_exists('load', $fields);
        // Beside a load, stop_grace is read below without repeating its value.
        $stopGrace = $hasLoad ? null : self::importString($fields, 'stop_grace');
        $rampDownGrace = self::importString($fields, 'ramp_down_grace');
        $hasInitial = array_key_exists('initial_virtual_users', $fields);
        $initial = $fields['initial_virtual_users'] ?? null;
        if ($hasInitial && (! is_int($initial) || $initial < 0)) {
            throw new ConfigException('fromJson(): initial_virtual_users must be an integer of 0 or more, got ' . self::describe($initial));
        }

        if ($ownLoadOnly) {
            // Beside a load, stop_grace was not read above; its type is named, never its value.
            $graceSet = $stopGrace !== null;
            if ($hasLoad && array_key_exists('stop_grace', $fields)) {
                if (! is_string($fields['stop_grace'])) {
                    throw new ConfigException('fromJson(): stop_grace must be a string, got ' . get_debug_type($fields['stop_grace']));
                }
                $graceSet = $fields['stop_grace'] !== '';
            }
            $set = [
                'virtual_users' => $virtualUsers !== 0,
                'duration' => $duration !== null,
                'ramp_up' => $rampUp !== null,
                'stages' => $stages !== [],
                'load' => $hasLoad,
                'initial_virtual_users' => $hasInitial,
                'ramp_down_grace' => $rampDownGrace !== null,
                'stop_grace' => $graceSet,
            ];
            foreach ($set as $key => $isSet) {
                if ($isSet) {
                    throw new ConfigException(sprintf(
                        'fromJson(): %s applies to no scenario: every load scenario has its own load; leave the top-level %s out',
                        $key,
                        $key
                    ));
                }
            }

            return null;
        }

        if ($hasLoad) {
            // Zero values read as not set, as the definition format reads them.
            foreach (['virtual_users' => $virtualUsers > 0, 'duration' => $duration !== null, 'ramp_up' => $rampUp !== null, 'stages' => $stages !== []] as $key => $set) {
                if ($set) {
                    throw new ConfigException(sprintf(
                        "fromJson(): load can't be used with %s; the top-level load replaces virtual_users, duration, ramp_up and stages",
                        $key
                    ));
                }
            }
            foreach (['initial_virtual_users' => $hasInitial, 'ramp_down_grace' => $rampDownGrace !== null] as $key => $set) {
                if ($set) {
                    throw new ConfigException(sprintf('fromJson(): %s needs stages; leave it out with a top-level load', $key));
                }
            }

            return self::importRateLoad($fields['load'], self::importLoadDuration($fields, 'stop_grace', '', positive: false));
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

        throw new ConfigException('fromJson(): virtual_users is required (at least 1) unless stages or load are set');
    }

    /**
     * Reads the top-level load object, of type rate or ramping_rate. Keys are compared exactly,
     * 0 and "" read as not set, and messages name the key and the value's type, never the value.
     *
     * @throws ConfigException naming the first key fromJson() doesn't read, or the key whose value is not valid
     */
    private static function importRateLoad(#[\SensitiveParameter] mixed $load, ?string $stopGrace): Load
    {
        if (! $load instanceof \stdClass) {
            throw new ConfigException('fromJson(): load must be an object, got ' . get_debug_type($load));
        }
        // json_decode() keeps the last of duplicate keys; the definition format agrees for the scalar
        // keys, and fromJson() refuses a repeated stages.
        $keys = get_object_vars($load);
        foreach (array_keys($keys) as $key) {
            if ($key === 'stop_grace') {
                throw new ConfigException('fromJson(): load.stop_grace does not apply to the test-level load; use the top-level stop_grace');
            }
            if (! in_array($key, self::IMPORT_LOAD_KEYS, true)) {
                throw new ConfigException(sprintf(
                    "fromJson() does not support the load key '%s'; the top-level load takes type, rate, time_unit, duration, "
                        . 'stages, preallocated_virtual_users and max_virtual_users',
                    $key
                ));
            }
        }

        $type = array_key_exists('type', $keys) ? $keys['type'] : null;
        if (! is_string($type)) {
            throw new ConfigException('fromJson(): load.type must be the string "rate" or "ramping_rate", got ' . get_debug_type($type));
        }
        if ($type !== 'rate' && $type !== 'ramping_rate') {
            throw new ConfigException(
                'fromJson(): load.type must be "rate" or "ramping_rate" at the top level; for a constant or staged load, '
                    . 'use virtual_users and duration, or stages'
            );
        }

        return self::importRateFields($keys, $type, 'load', $stopGrace);
    }

    /**
     * The keys of a load of type rate or ramping_rate at $lp, such as "load" or "scenarios[1].load".
     *
     * @param array<array-key, mixed> $keys
     *
     * @throws ConfigException naming the key whose value is not valid, never the value
     */
    private static function importRateFields(array $keys, string $type, string $lp, ?string $stopGrace): Load
    {
        $prefix = $lp . '.';
        $rate = self::importLoadInt($keys, 'rate', $prefix);
        $preallocated = self::importLoadInt($keys, 'preallocated_virtual_users', $prefix);
        $max = self::importLoadInt($keys, 'max_virtual_users', $prefix);
        $duration = self::importLoadDuration($keys, 'duration', $prefix);
        $timeUnit = self::importLoadDuration($keys, 'time_unit', $prefix);
        $stages = self::importLoadStages($keys, $lp);

        if ($preallocated === 0) {
            throw new ConfigException(sprintf('fromJson(): %s.preallocated_virtual_users is required (at least 1)', $lp));
        }
        if ($max !== 0 && $max < $preallocated) {
            throw new ConfigException(sprintf('fromJson(): %s.max_virtual_users must be at least preallocated_virtual_users, or left out', $lp));
        }
        $max = $max === 0 ? null : $max;

        if ($type === 'rate') {
            if ($rate === 0) {
                throw new ConfigException(sprintf('fromJson(): %s.rate is required (at least 1) for type rate', $lp));
            }
            if ($duration === null) {
                throw new ConfigException(sprintf('fromJson(): %s.duration is required for type rate', $lp));
            }
            if ($stages !== []) {
                throw new ConfigException(sprintf('fromJson(): %s.stages does not apply to type rate; use type ramping_rate', $lp));
            }

            return Load::rate(
                rate: $rate,
                duration: $duration,
                preallocatedVirtualUsers: $preallocated,
                maxVirtualUsers: $max,
                timeUnit: $timeUnit,
                stopGrace: $stopGrace,
            );
        }

        if ($rate !== 0) {
            throw new ConfigException(sprintf("fromJson(): %s.rate does not apply to type ramping_rate; set each stage's target", $lp));
        }
        if ($duration !== null) {
            throw new ConfigException(sprintf('fromJson(): %s.duration does not apply to type ramping_rate; the stages set the length', $lp));
        }
        if ($stages === []) {
            throw new ConfigException(sprintf('fromJson(): %s.stages is required for type ramping_rate (at least one stage)', $lp));
        }
        $ramping = Load::rampingRate($preallocated, $max, $timeUnit, $stopGrace);
        $above = false;
        foreach ($stages as $i => $stage) {
            [$stageDuration, $target] = self::importRateStage($i, $stage, $lp);
            $above = $above || $target > 0;
            $ramping = $ramping->rampTo($target, over: $stageDuration);
        }
        if (! $above) {
            throw new ConfigException(sprintf('fromJson(): %s never goes above a rate of 0, so the run would do nothing; set a stage target above 0', $lp));
        }

        return $ramping;
    }

    /**
     * The stages list of the load at $lp, [] when absent.
     *
     * @param array<array-key, mixed> $keys
     *
     * @return list<mixed>
     *
     * @throws ConfigException when stages is not a list
     */
    private static function importLoadStages(array $keys, string $lp): array
    {
        $stages = array_key_exists('stages', $keys) ? $keys['stages'] : [];
        if (! is_array($stages) || ! array_is_list($stages)) {
            throw new ConfigException(sprintf('fromJson(): %s.stages must be a list, got %s', $lp, get_debug_type($stages)));
        }

        return $stages;
    }

    /**
     * A stages entry of the load at $lp: {duration, target}, keys compared exactly; a missing target is 0.
     *
     * @return array{string, int}
     *
     * @throws ConfigException naming the stage or its key, never the value
     */
    private static function importRateStage(int $i, #[\SensitiveParameter] mixed $stage, string $lp = 'load'): array
    {
        $path = sprintf('%s.stages[%d]', $lp, $i);
        if (! $stage instanceof \stdClass) {
            throw new ConfigException(sprintf('fromJson(): %s must be an object, got %s', $path, get_debug_type($stage)));
        }
        $keys = get_object_vars($stage);
        foreach (array_keys($keys) as $key) {
            if ($key !== 'duration' && $key !== 'target') {
                throw new ConfigException(sprintf("fromJson() does not support the %s key '%s'; a stage takes duration and target", $path, $key));
            }
        }
        $duration = self::importLoadDuration($keys, 'duration', $path . '.');
        if ($duration === null) {
            throw new ConfigException(sprintf('fromJson(): %s.duration is required', $path));
        }

        return [$duration, self::importLoadInt($keys, 'target', $path . '.')];
    }

    /**
     * An integer key of the load, 0 when absent.
     *
     * @param array<array-key, mixed> $keys
     *
     * @throws ConfigException when the value is not an integer of 0 or more
     */
    private static function importLoadInt(array $keys, string $key, string $prefix = 'load.'): int
    {
        if (! array_key_exists($key, $keys)) {
            return 0;
        }
        $value = $keys[$key];
        if (! is_int($value)) {
            throw new ConfigException(sprintf('fromJson(): %s%s must be an integer, got %s', $prefix, $key, get_debug_type($value)));
        }
        if ($value < 0) {
            throw new ConfigException(sprintf('fromJson(): %s%s must not be negative', $prefix, $key));
        }

        return $value;
    }

    /**
     * A duration key of the load or of http, null when absent or "". Messages never repeat the value.
     *
     * @param array<array-key, mixed> $keys
     * @param bool $positive whether zero is refused
     *
     * @throws ConfigException when the value is not a string holding a duration greater than zero, or of zero or more
     */
    private static function importLoadDuration(#[\SensitiveParameter] array $keys, string $key, string $prefix = 'load.', bool $positive = true): ?string
    {
        if (! array_key_exists($key, $keys)) {
            return null;
        }
        $value = $keys[$key];
        if (! is_string($value)) {
            throw new ConfigException(sprintf('fromJson(): %s%s must be a string, got %s', $prefix, $key, get_debug_type($value)));
        }
        if ($value === '') {
            return null;
        }

        try {
            return $positive ? DurationArgument::positive($key, $value) : DurationArgument::nonNegative($key, $value);
        } catch (VoltTestException) {
            throw new ConfigException($positive
                ? sprintf("fromJson(): %s%s must be a positive duration such as '30s' or '5m'", $prefix, $key)
                : sprintf("fromJson(): %s%s must be a duration of zero or more such as '30s'", $prefix, $key));
        }
    }

    /**
     * Whether there is a load scenario and every one has its own load, so the test-level load
     * applies to none. Built and fromJson() scenarios both count.
     *
     * @param list<ScenarioBuilder|ImportedScenario> $scenarios
     */
    private static function ownLoadOnly(array $scenarios): bool
    {
        $loadScenarios = 0;
        foreach ($scenarios as $scenario) {
            if ($scenario instanceof ScenarioBuilder) {
                [$load, $ownLoad] = [$scenario->isLoad(), $scenario->hasOwnLoad()];
            } else {
                $definition = $scenario->definition();
                $load = ($definition->run_once ?? null) !== true && ($definition->teardown ?? null) !== true;
                $ownLoad = ($definition->load ?? null) !== null;
            }
            if (! $load) {
                continue;
            }
            if (! $ownLoad) {
                return false;
            }
            $loadScenarios++;
        }

        return $loadScenarios > 0;
    }

    /**
     * @return array{string, int}
     *
     * @throws ConfigException naming stages[i] or its key when the stage can't be read
     */
    private static function importStage(int $i, #[\SensitiveParameter] mixed $stage): array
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
    private static function importTarget(#[\SensitiveParameter] Configuration $config, #[\SensitiveParameter] mixed $target): void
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
     * Reads the top-level http object. Keys are compared exactly, and messages name the key and
     * the value's type, never the value.
     *
     * @throws ConfigException naming the first key fromJson() doesn't read, or the key whose value is not valid
     */
    private static function importHttp(#[\SensitiveParameter] Configuration $config, #[\SensitiveParameter] mixed $http): void
    {
        if (! $http instanceof \stdClass) {
            throw new ConfigException('fromJson(): http must be an object, got ' . get_debug_type($http));
        }
        // json_decode() keeps the last of duplicate keys, as the definition format does.
        $keys = get_object_vars($http);
        foreach (array_keys($keys) as $key) {
            if (! in_array($key, self::IMPORT_HTTP_KEYS, true)) {
                throw new ConfigException(sprintf(
                    "fromJson() does not support the http key '%s' yet; http takes follow_redirects, max_redirects, version, "
                        . 'max_body_size, discard_bodies, connect_timeout, tls_handshake_timeout and response_header_timeout',
                    $key
                ));
            }
        }

        $follow = null;
        if (array_key_exists('follow_redirects', $keys)) {
            $follow = $keys['follow_redirects'];
            if (! is_bool($follow)) {
                throw new ConfigException('fromJson(): http.follow_redirects must be true or false, got ' . get_debug_type($follow));
            }
        }

        // array_key_exists(), not ??, so a null is refused like the definition format does.
        $max = array_key_exists('max_redirects', $keys) ? $keys['max_redirects'] : 0;
        if (! is_int($max)) {
            throw new ConfigException('fromJson(): http.max_redirects must be an integer, got ' . get_debug_type($max));
        }
        if ($max < 0) {
            throw new ConfigException('fromJson(): http.max_redirects must not be negative; to stop following redirects, set follow_redirects: false');
        }

        $version = array_key_exists('version', $keys) ? $keys['version'] : '';
        if (! is_string($version)) {
            throw new ConfigException('fromJson(): http.version must be a string, got ' . get_debug_type($version));
        }
        if ($version !== '' && $version !== Configuration::HTTP_VERSION) {
            throw new ConfigException('fromJson(): http.version must be "1.1" or left out; leave it out to use HTTP/2 when the server offers it');
        }

        $maxBodySize = array_key_exists('max_body_size', $keys) ? $keys['max_body_size'] : '';
        if (! is_string($maxBodySize)) {
            throw new ConfigException('fromJson(): http.max_body_size must be a string, got ' . get_debug_type($maxBodySize));
        }
        $maxBodySize = $maxBodySize === '' ? null : $maxBodySize;
        $sizeProblem = $maxBodySize === null ? null : Size::maxBodySizeProblem($maxBodySize, 'discard_bodies: true');
        if ($sizeProblem !== null) {
            throw new ConfigException('fromJson(): http.max_body_size ' . $sizeProblem);
        }

        $discard = array_key_exists('discard_bodies', $keys) ? $keys['discard_bodies'] : false;
        if (! is_bool($discard)) {
            throw new ConfigException('fromJson(): http.discard_bodies must be true or false, got ' . get_debug_type($discard));
        }

        // 0, "" and false are the definition's "not set".
        $config->setHttp(
            followRedirects: $follow,
            maxRedirects: $max === 0 ? null : $max,
            version: $version === '' ? null : $version,
            maxBodySize: $maxBodySize,
            discardBodies: $discard,
            connectTimeout: self::importLoadDuration($keys, 'connect_timeout', 'http.'),
            tlsHandshakeTimeout: self::importLoadDuration($keys, 'tls_handshake_timeout', 'http.'),
            responseHeaderTimeout: self::importLoadDuration($keys, 'response_header_timeout', 'http.'),
        );
    }

    /**
     * Reads the top-level tls object: keys compared exactly, "" and insecure_skip_verify: false
     * as not set, then the checks of tls(). Messages name the key and the value's type, never the
     * value: it can be a private key.
     *
     * @throws ConfigException naming the first key fromJson() doesn't read, or the key whose value is not valid
     */
    private static function importTls(#[\SensitiveParameter] mixed $tls): ?Tls
    {
        if (! $tls instanceof \stdClass) {
            throw new ConfigException('fromJson(): tls must be an object, got ' . get_debug_type($tls));
        }
        // json_decode() keeps the last of duplicate keys, as the definition format does.
        $keys = get_object_vars($tls);
        foreach (array_keys($keys) as $key) {
            if (! in_array($key, self::IMPORT_TLS_KEYS, true)) {
                throw new ConfigException(sprintf(
                    "fromJson() does not support the tls key '%s'; tls takes insecure_skip_verify, min_version, client_cert, client_key and ca_cert",
                    $key
                ));
            }
        }

        $skip = array_key_exists('insecure_skip_verify', $keys) ? $keys['insecure_skip_verify'] : false;
        if (! is_bool($skip)) {
            throw new ConfigException('fromJson(): tls.insecure_skip_verify must be true or false, got ' . get_debug_type($skip));
        }
        $values = [];
        foreach (['min_version', 'client_cert', 'client_key', 'ca_cert'] as $key) {
            if (! array_key_exists($key, $keys)) {
                continue;
            }
            if (! is_string($keys[$key])) {
                throw new ConfigException(sprintf('fromJson(): tls.%s must be a string, got %s', $key, get_debug_type($keys[$key])));
            }
            $values[$key] = $keys[$key];
        }

        return Tls::fromDefinition($skip, $values);
    }

    /**
     * Reads the top-level cookies object with the checks of cookies(); {} is not set. Messages
     * name the cookie and the value's type, never the value.
     *
     * @return array<string, string>
     *
     * @throws ConfigException when cookies is not an object, or a name or value is not accepted
     */
    private static function importCookies(#[\SensitiveParameter] mixed $cookies): array
    {
        if (! $cookies instanceof \stdClass) {
            throw new ConfigException('fromJson(): cookies must be an object of cookie names to values, got ' . get_debug_type($cookies));
        }

        return Cookies::check(get_object_vars($cookies), 'fromJson(): cookies');
    }

    /**
     * Reads the top-level vars object with the checks of vars(); {} is not set. Messages name the
     * var and the value's type, never the value.
     *
     * @return array<string, string>
     *
     * @throws ConfigException when vars is not an object, or a name or value is not accepted
     */
    private static function importVars(#[\SensitiveParameter] mixed $vars): array
    {
        if (! $vars instanceof \stdClass) {
            throw new ConfigException('fromJson(): vars must be an object of variable names to values, got ' . get_debug_type($vars));
        }

        return Vars::check(get_object_vars($vars), 'fromJson(): vars');
    }

    /**
     * @return list<ImportedScenario>
     *
     * @throws ConfigException naming the path of the first value fromJson() can't keep
     */
    private static function importScenarios(#[\SensitiveParameter] mixed $scenarios, #[\SensitiveParameter] string $json): array
    {
        if (! is_array($scenarios) || ! array_is_list($scenarios)) {
            throw new ConfigException('fromJson(): scenarios must be a list, got ' . self::describe($scenarios));
        }
        // json_decode() keeps the last of repeated keys, while the definition format merges most of
        // them; only a repeated body_json is replaced whole there, as json_decode() does.
        $repeated = BodyJsonScanner::repeatedScenarioKey($json);
        if ($repeated !== null) {
            throw new ConfigException(sprintf("fromJson(): the key '%s' appears more than once in %s; keep one", $repeated[1], $repeated[0]));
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
            self::checkLoadKeys($scenario, $path);
            self::checkKeepable($scenario, $path);
            $imported[] = new ImportedScenario($name, $scenario);
        }

        return $imported;
    }

    /**
     * Checks the scenario's load and start_at as strictly as the top-level load, and the run_once and
     * teardown that ownLoadOnly() reads, so a wrong value gets its own message and not one about the
     * flat load. Only checks: the scenario is written back as read. A null load or start_at is left
     * to checkKeepable().
     *
     * @throws ConfigException naming the path and the value's type, never the value
     */
    private static function checkLoadKeys(#[\SensitiveParameter] \stdClass $scenario, string $path): void
    {
        if (isset($scenario->load)) {
            if (! $scenario->load instanceof \stdClass) {
                throw new ConfigException(sprintf('fromJson(): %s.load must be an object, got %s', $path, get_debug_type($scenario->load)));
            }
            self::checkScenarioLoad($scenario->load, $path . '.load');
        }
        if (isset($scenario->start_at)) {
            $startAt = self::importLoadDuration(['start_at' => $scenario->start_at], 'start_at', $path . '.');
            // As in the definition format, "" reads as not set, and a null load is refused later as null.
            if ($startAt !== null && ! property_exists($scenario, 'load')) {
                throw new ConfigException(sprintf('fromJson(): %s.start_at needs a load on this scenario; leave it out or add a load', $path));
            }
        }
        foreach (['run_once', 'teardown'] as $key) {
            if (isset($scenario->{$key}) && ! is_bool($scenario->{$key})) {
                throw new ConfigException(sprintf('fromJson(): %s.%s must be true or false, got %s', $path, $key, get_debug_type($scenario->{$key})));
            }
            if (isset($scenario->load) && ($scenario->{$key} ?? false) === true) {
                throw new ConfigException(sprintf('fromJson(): %s.load does not apply to a %s scenario, which runs once; leave the load out', $path, $key));
            }
        }
        // Any other weight is kept as written.
        if (isset($scenario->load) && is_int($scenario->weight ?? null) && $scenario->weight > 0) {
            throw new ConfigException(sprintf(
                'fromJson(): %s.weight does not apply to a scenario with its own load, which is never picked by weight; leave the weight out',
                $path
            ));
        }
    }

    /**
     * A scenario's load at $lp, by the rules for its type. 0, "" and [] read as not set, except
     * initial_virtual_users, where 0 is a value.
     *
     * @throws ConfigException naming the first key fromJson() doesn't read, or the key whose value is not valid
     */
    private static function checkScenarioLoad(\stdClass $load, string $lp): void
    {
        self::refuseNull($load, $lp);
        $keys = get_object_vars($load);
        foreach (array_keys($keys) as $key) {
            if (! in_array($key, self::SCENARIO_LOAD_KEYS, true)) {
                throw new ConfigException(sprintf(
                    "fromJson() does not support the %s key '%s'; a scenario's load takes type, rate, time_unit, duration, stages, "
                        . 'virtual_users, preallocated_virtual_users, max_virtual_users, initial_virtual_users, stop_grace and ramp_down_grace',
                    $lp,
                    $key
                ));
            }
        }

        $types = '"constant", "stages", "rate", "ramping_rate"';
        if (! array_key_exists('type', $keys)) {
            throw new ConfigException(sprintf('fromJson(): %s.type is required (one of %s)', $lp, $types));
        }
        $type = $keys['type'];
        if (! is_string($type)) {
            throw new ConfigException(sprintf('fromJson(): %s.type must be one of %s, got %s', $lp, $types, get_debug_type($type)));
        }
        if (! array_key_exists($type, self::SCENARIO_LOAD_TYPE_KEYS)) {
            throw new ConfigException(sprintf('fromJson(): %s.type must be one of %s', $lp, $types));
        }

        $prefix = $lp . '.';
        // Type-checked even where 0 is a value.
        self::importLoadInt($keys, 'initial_virtual_users', $prefix);
        $set = [
            'rate' => self::importLoadInt($keys, 'rate', $prefix) !== 0,
            'time_unit' => self::importLoadDuration($keys, 'time_unit', $prefix) !== null,
            'duration' => self::importLoadDuration($keys, 'duration', $prefix) !== null,
            'stages' => self::importLoadStages($keys, $lp) !== [],
            'virtual_users' => self::importLoadInt($keys, 'virtual_users', $prefix) !== 0,
            'preallocated_virtual_users' => self::importLoadInt($keys, 'preallocated_virtual_users', $prefix) !== 0,
            'max_virtual_users' => self::importLoadInt($keys, 'max_virtual_users', $prefix) !== 0,
            'initial_virtual_users' => array_key_exists('initial_virtual_users', $keys),
            'ramp_down_grace' => self::importLoadDuration($keys, 'ramp_down_grace', $prefix, positive: false) !== null,
        ];
        $stopGrace = self::importLoadDuration($keys, 'stop_grace', $prefix, positive: false);
        foreach (array_keys($keys) as $key) {
            if (($set[$key] ?? false) && ! in_array($key, self::SCENARIO_LOAD_TYPE_KEYS[$type], true)) {
                throw new ConfigException(sprintf('fromJson(): %s.%s does not apply to type %s', $lp, $key, $type));
            }
        }

        switch ($type) {
            case 'constant':
                if (! $set['virtual_users']) {
                    throw new ConfigException(sprintf('fromJson(): %s.virtual_users is required (at least 1) for type constant', $lp));
                }
                if (! $set['duration']) {
                    throw new ConfigException(sprintf('fromJson(): %s.duration is required for type constant', $lp));
                }

                return;
            case 'stages':
                $stages = self::importLoadStages($keys, $lp);
                if ($stages === []) {
                    throw new ConfigException(sprintf('fromJson(): %s.stages is required for type stages (at least one stage)', $lp));
                }
                $above = ($keys['initial_virtual_users'] ?? 0) > 0;
                foreach ($stages as $i => $stage) {
                    $above = self::importRateStage($i, $stage, $lp)[1] > 0 || $above;
                }
                // A scenario's pool only: the test-level stages may stay at 0.
                if (! $above) {
                    throw new ConfigException(sprintf(
                        'fromJson(): %s never goes above 0 virtual users, so the scenario would do nothing; set a stage target or initial_virtual_users above 0',
                        $lp
                    ));
                }

                return;
            default:
                // Built only to check it; the scenario keeps the load as written.
                self::importRateFields($keys, $type, $lp, $stopGrace);
        }
    }

    /**
     * Refuses a null anywhere in $value, with checkKeepable()'s messages.
     *
     * @param \stdClass|array<array-key, mixed> $value
     *
     * @throws ConfigException naming the full path
     */
    private static function refuseNull(\stdClass|array $value, string $path): void
    {
        $list = is_array($value);
        foreach ($list ? $value : get_object_vars($value) as $key => $child) {
            $childPath = $list ? sprintf('%s[%d]', $path, $key) : $path . '.' . $key;
            if ($child === null) {
                throw new ConfigException(sprintf(
                    $list ? 'fromJson(): %s must not be null; remove it from the list' : 'fromJson(): %s must not be null; leave the key out',
                    $childPath
                ));
            }
            if ($child instanceof \stdClass || is_array($child)) {
                self::refuseNull($child, $childPath);
            }
        }
    }

    /**
     * Refuses what json_encode() would not write back as read: floats (number literals such as 1.50
     * or 1e3 would change) not kept as text, and a body_json that is not an object or array. Also
     * refuses null, which the definition format refuses at every path.
     *
     * @throws ConfigException naming the full path
     */
    private static function checkKeepable(#[\SensitiveParameter] mixed $value, string $path): void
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
                // In a vars object body_json is a var's name, and its value is a string.
                if ($key === 'body_json' && ! $child instanceof RawJson && ! str_ends_with($path, '.vars')) {
                    throw new ConfigException(sprintf(
                        $child instanceof \stdClass || is_array($child)
                            ? 'fromJson(): %s could not be kept exactly as written (got %s); please report this with the definition'
                            : 'fromJson(): %s must be a JSON object or array, got %s',
                        $childPath,
                        get_debug_type($child)
                    ));
                }
                if ($child === null) {
                    throw new ConfigException(sprintf('fromJson(): %s must not be null; leave the key out', $childPath));
                }
                self::checkKeepable($child, $childPath);
            }

            return;
        }
        if (is_array($value)) {
            foreach ($value as $i => $child) {
                $childPath = sprintf('%s[%d]', $path, $i);
                if ($child === null) {
                    throw new ConfigException(sprintf('fromJson(): %s must not be null; remove it from the list', $childPath));
                }
                self::checkKeepable($child, $childPath);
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
    private static function importString(#[\SensitiveParameter] array $fields, string $key, string $prefix = ''): ?string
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
    private static function importThresholds(#[\SensitiveParameter] mixed $thresholds): array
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
        if (is_string($value) && Address::isIn($value)) {
            $value = Address::shown($value);
        }

        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }
}
