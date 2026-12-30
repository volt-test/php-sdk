<?php

namespace VoltTest;

use VoltTest\Checks\Size;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Load\RampingRate;
use VoltTest\Load\Rate;
use VoltTest\Load\Stages;

/**
 * Holds the settings of a VoltTest. Its methods can change in any version.
 *
 * @internal
 */
class Configuration
{
    public const SCHEMA_VERSION = '2.0';

    /**
     * The only http.version the definition accepts; without it, HTTP/2 is used when the server offers it.
     *
     * @internal
     */
    public const HTTP_VERSION = '1.1';

    private const ERROR_LIMIT = 'failed < 1';

    // The 2.0 engine runs without either. Removing idle_timeout would switch runs to the engine's own default.
    private const RUN_DEFAULT_URL = 'https://example.com';

    private const RUN_DEFAULT_IDLE_TIMEOUT = '30s';

    private string $name;

    private string $description;

    // target.url, target.idle_timeout and target.base_url; null means not set.
    private ?string $targetUrl = null;

    private ?string $idleTimeout = null;

    private ?string $baseUrl = null;

    private ?string $httpTimeout = null;

    private bool $httpDebug = false;

    // http.follow_redirects, http.max_redirects (1 or more) and http.version; null means not set.
    private ?bool $followRedirects = null;

    private ?int $maxRedirects = null;

    private ?string $httpVersion = null;

    // http.max_body_size and the three http timeouts; null means not set. Only discard_bodies true is written.
    private ?string $maxBodySize = null;

    private bool $discardBodies = false;

    private ?string $connectTimeout = null;

    private ?string $tlsHandshakeTimeout = null;

    private ?string $responseHeaderTimeout = null;

    // Null means tls() set nothing.
    private ?Tls $tls = null;

    /** @var array<string, string> Preset cookies by name; empty means none. */
    private array $cookies = [];

    /** @var array<string, string> Vars by name; empty means none. */
    private array $vars = [];

    // Null means load() was never called.
    private ?Load $load = null;

    /** @var list<int> */
    private array $expectedStatuses = [];

    /** @var list<string|array{expr: string, abort_on_fail: true, delay_abort?: string}> */
    private array $thresholds = [];

    public function __construct(string $name, string $description = '', private readonly bool $addErrorLimit = true)
    {
        $this->name = $name;
        $this->description = $description;
    }

    /**
     * The test-level definition keys, without scenarios. Only keys that are set are emitted.
     * thresholds ends with an added "failed < 1" when no threshold set is on error_rate or failed. A
     * test read from JSON never gets it.
     *
     * @return array<string, mixed>
     *
     * @throws VoltTestException when a Load::stages() has no rampTo() or hold() step
     */
    public function toArray(): array
    {
        return $this->build($this->targetUrl, $this->idleTimeout);
    }

    /**
     * toArray() plus the target.url and target.idle_timeout defaults for an engine run, with
     * each tls file path resolved to an absolute one.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws ConfigException naming tls.<key> when a tls file path is not an existing file
     * @throws VoltTestException when a Load::stages() has no rampTo() or hold() step
     */
    public function toRunArray(): array
    {
        return $this->build(
            $this->targetUrl ?? self::RUN_DEFAULT_URL,
            $this->idleTimeout ?? self::RUN_DEFAULT_IDLE_TIMEOUT,
            localRun: true
        );
    }

    /**
     * toArray() plus the target.idle_timeout default of a local run, for a cloud run. Without a
     * target URL the key is left out, so the cloud shows the test's own first URL instead.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws VoltTestException when a Load::stages() has no rampTo() or hold() step
     */
    public function toCloudArray(): array
    {
        return $this->build($this->targetUrl, $this->idleTimeout ?? self::RUN_DEFAULT_IDLE_TIMEOUT);
    }

    /**
     * Sets target.base_url, and target.url to the same value when it is an absolute URL.
     *
     * @throws ConfigException when the value is not an absolute http(s) URL or a ${variable},
     *                         or has a query string or fragment
     */
    public function setBaseUrl(#[\SensitiveParameter] string $baseUrl): self
    {
        $this->restoreBaseUrl($baseUrl);
        $this->targetUrl = str_starts_with($baseUrl, '${') ? null : $baseUrl;

        return $this;
    }

    /**
     * Sets target.base_url alone, with the checks of setBaseUrl(); used by VoltTest::fromJson().
     *
     * @internal
     *
     * @throws ConfigException when the value is not an absolute http(s) URL or a ${variable},
     *                         or has a query string or fragment
     */
    public function restoreBaseUrl(#[\SensitiveParameter] string $baseUrl): self
    {
        if (! str_starts_with($baseUrl, '${') && ! self::isAbsoluteHttpUrl($baseUrl)) {
            throw new ConfigException(sprintf(
                "target.base_url must be an absolute http(s) URL such as 'https://api.example.com' or start with \${...}, got '%s'%s",
                Address::shown($baseUrl),
                Address::advice($baseUrl)
            ));
        }
        if (strpbrk($baseUrl, '?#') !== false) {
            throw new ConfigException(sprintf(
                "target.base_url must not contain a query string or fragment, got '%s'%s",
                Address::shown($baseUrl),
                Address::advice($baseUrl)
            ));
        }
        $this->baseUrl = $baseUrl;

        return $this;
    }

    /**
     * Whether target.base_url is set, so step URLs may be paths.
     *
     * @internal
     */
    public function hasBaseUrl(): bool
    {
        return $this->baseUrl !== null;
    }

    /**
     * Sets target.url as given; used by VoltTest::fromJson().
     *
     * @internal
     */
    public function restoreTargetUrl(#[\SensitiveParameter] string $url): self
    {
        $this->targetUrl = $url;

        return $this;
    }

    /**
     * Sets target.idle_timeout alone; used by VoltTest::fromJson(), which checks the value first.
     *
     * @internal
     *
     * @throws ConfigException when the value is not a duration greater than zero
     */
    public function restoreIdleTimeout(string $idleTimeout): self
    {
        $this->idleTimeout = self::positiveDuration('target.idle_timeout', $idleTimeout);

        return $this;
    }

    /**
     * Sets the HTTP options that are given; a null argument keeps the earlier value.
     *
     * @throws ConfigException when a timeout is not a duration greater than zero, maxRedirects is
     *                         below 1, version is not '1.1', or maxBodySize is not a size from 1
     *                         byte to 1gib
     */
    public function setHttp(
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
        // Check every argument before changing anything.
        $timeout = $timeout === null ? null : self::positiveDuration('http() timeout', $timeout);
        $idleTimeout = $idleTimeout === null ? null : self::positiveDuration('http() idleTimeout', $idleTimeout);
        $connectTimeout = $connectTimeout === null ? null : self::positiveDuration('http() connectTimeout', $connectTimeout);
        $tlsHandshakeTimeout = $tlsHandshakeTimeout === null ? null : self::positiveDuration('http() tlsHandshakeTimeout', $tlsHandshakeTimeout);
        $responseHeaderTimeout = $responseHeaderTimeout === null ? null : self::positiveDuration('http() responseHeaderTimeout', $responseHeaderTimeout);
        $sizeProblem = $maxBodySize === null ? null : Size::maxBodySizeProblem($maxBodySize, 'discardBodies: true');
        if ($sizeProblem !== null) {
            throw new ConfigException('http() maxBodySize ' . $sizeProblem);
        }
        // The definition reads max_redirects 0 as the default of 10, so 0 can't mean "none".
        if ($maxRedirects !== null && $maxRedirects < 1) {
            throw new ConfigException(sprintf(
                'http() maxRedirects must be 1 or more, got %d; to stop following redirects, use followRedirects: false',
                $maxRedirects
            ));
        }
        if ($version !== null && $version !== self::HTTP_VERSION) {
            throw new ConfigException(
                "http() version takes only '1.1', which forces HTTP/1.1; leave version out to use HTTP/2 when the server offers it"
            );
        }

        $this->httpTimeout = $timeout ?? $this->httpTimeout;
        $this->idleTimeout = $idleTimeout ?? $this->idleTimeout;
        $this->httpDebug = $debug ?? $this->httpDebug;
        $this->followRedirects = $followRedirects ?? $this->followRedirects;
        $this->maxRedirects = $maxRedirects ?? $this->maxRedirects;
        $this->httpVersion = $version ?? $this->httpVersion;
        $this->maxBodySize = $maxBodySize ?? $this->maxBodySize;
        $this->discardBodies = $discardBodies ?? $this->discardBodies;
        $this->connectTimeout = $connectTimeout ?? $this->connectTimeout;
        $this->tlsHandshakeTimeout = $tlsHandshakeTimeout ?? $this->tlsHandshakeTimeout;
        $this->responseHeaderTimeout = $responseHeaderTimeout ?? $this->responseHeaderTimeout;

        return $this;
    }

    /**
     * Sets the tls object, replacing an earlier one; null leaves no tls key.
     *
     * @internal
     */
    public function setTls(#[\SensitiveParameter] ?Tls $tls): self
    {
        $this->tls = $tls;

        return $this;
    }

    /**
     * Sets the preset cookies, replacing earlier ones; an empty array clears them.
     *
     * @param array<string, string> $cookies checked by Cookies::check()
     *
     * @internal
     */
    public function setCookies(#[\SensitiveParameter] array $cookies): self
    {
        $this->cookies = $cookies;

        return $this;
    }

    /**
     * Sets the test's vars, replacing earlier ones; an empty array clears them.
     *
     * @param array<string, string> $vars checked by Vars::check()
     *
     * @internal
     */
    public function setVars(#[\SensitiveParameter] array $vars): self
    {
        $this->vars = $vars;

        return $this;
    }

    /**
     * @internal
     */
    public function hasVar(string $name): bool
    {
        return array_key_exists($name, $this->vars);
    }

    /**
     * Sets expected_statuses; an empty list clears it.
     *
     * @param array<array-key, mixed> $statuses a list of ints from 100 to 599
     *
     * @throws ConfigException when the value is not a list of status codes
     */
    public function setExpectedStatuses(array $statuses): self
    {
        if (! array_is_list($statuses)) {
            throw new ConfigException('expected_statuses must be a list of HTTP status codes, such as [200, 201]');
        }
        $checked = [];
        foreach ($statuses as $i => $status) {
            if (! is_int($status) || $status < 100 || $status > 599) {
                throw new ConfigException(sprintf(
                    'expected_statuses[%d] must be an HTTP status code from 100 to 599, got %s',
                    $i,
                    self::describe($status)
                ));
            }
            $checked[] = $status;
        }
        $this->expectedStatuses = $checked;

        return $this;
    }

    /**
     * Sets the test-level thresholds; an empty list clears them. The "failed < 1" that toArray() may
     * add is not stored here, and a test read from JSON never gets it.
     *
     * @param array<array-key, mixed> $thresholds a list of threshold strings and Threshold rules
     *
     * @throws ConfigException when the value is not a list of non-blank strings and Threshold
     *                         rules, or an entry has a problem ThresholdExpression::problem() reports
     */
    public function setThresholds(array $thresholds): self
    {
        $this->thresholds = ThresholdsArgument::check($thresholds);

        return $this;
    }

    /**
     * Sets the load model. A later call replaces an earlier one.
     *
     * @throws VoltTestException when a Load::stages() or Load::rampingRate() has no rampTo() or hold()
     *                           step, or a Load::rampingRate() never goes above a rate of 0
     */
    public function setLoad(Load $load): self
    {
        if ($load instanceof Stages && ! $load->hasSteps()) {
            throw new VoltTestException(
                'Load::stages() needs at least one rampTo() or hold() step. '
                . 'rampTo() and hold() return a new object, so use the value they return.'
            );
        }
        if ($load instanceof RampingRate) {
            $load->check();
        }
        $this->load = $load;

        return $this;
    }

    /**
     * Whether setLoad() was called; without it the definition gets the default of one virtual user.
     *
     * @internal
     */
    public function hasLoad(): bool
    {
        return $this->load !== null;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function setDescription(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ConfigException naming tls.<key> when, for a local run, a tls file path is not an existing file
     * @throws VoltTestException when a Load::stages() has no rampTo() or hold() step
     */
    private function build(?string $targetUrl, ?string $idleTimeout, bool $localRun = false): array
    {
        $array = [
            'schema_version' => self::SCHEMA_VERSION,
            'name' => $this->name,
        ];
        if ($this->description !== '') {
            $array['description'] = $this->description;
        }

        if ($this->load instanceof Rate || $this->load instanceof RampingRate) {
            // The definition refuses load.stop_grace at the top level; stop_grace is read flat
            // with any load model, and comes before load in the definition's key order.
            $load = $this->load->toArray();
            if (array_key_exists('stop_grace', $load)) {
                $array['stop_grace'] = $load['stop_grace'];
                unset($load['stop_grace']);
            }
            $array['load'] = ['type' => $this->load->type()] + $load;
        } else {
            $array += $this->load === null ? ['virtual_users' => 1] : $this->load->toArray();
        }

        if ($this->httpTimeout !== null) {
            $array['http_timeout'] = $this->httpTimeout;
        }
        if ($this->httpDebug) {
            $array['http_debug'] = true;
        }

        $target = array_filter(
            ['url' => $targetUrl, 'idle_timeout' => $idleTimeout, 'base_url' => $this->baseUrl],
            static fn (?string $value): bool => $value !== null
        );
        if ($target !== []) {
            $array['target'] = $target;
        }

        if ($this->expectedStatuses !== []) {
            $array['expected_statuses'] = $this->expectedStatuses;
        }
        $thresholds = $this->thresholds;
        if ($this->addErrorLimit && ! $this->hasErrorLimit()) {
            // Last, so the i in the engine's thresholds[i] messages is the user's own.
            $thresholds[] = self::ERROR_LIMIT;
        }
        if ($thresholds !== []) {
            $array['thresholds'] = $thresholds;
        }

        // In the definition's field order, so a definition read back writes the same object.
        $http = array_filter(
            [
                'follow_redirects' => $this->followRedirects,
                'max_redirects' => $this->maxRedirects,
                'version' => $this->httpVersion,
                'max_body_size' => $this->maxBodySize,
                'discard_bodies' => $this->discardBodies ? true : null,
                'connect_timeout' => $this->connectTimeout,
                'tls_handshake_timeout' => $this->tlsHandshakeTimeout,
                'response_header_timeout' => $this->responseHeaderTimeout,
            ],
            static fn (bool|int|string|null $value): bool => $value !== null
        );
        if ($http !== []) {
            $array['http'] = $http;
        }
        if ($this->tls !== null) {
            $array['tls'] = $localRun ? $this->tls->toRunArray() : $this->tls->toArray();
        }
        if ($this->cookies !== []) {
            // An object even when every name is numeric, e.g. "1".
            $array['cookies'] = (object) $this->cookies;
        }
        if ($this->vars !== []) {
            $array['vars'] = (object) $this->vars;
        }

        return $array;
    }

    private function hasErrorLimit(): bool
    {
        foreach ($this->thresholds as $threshold) {
            $expression = is_string($threshold) ? $threshold : $threshold['expr'];
            if (in_array(ThresholdExpression::metric($expression), ['error_rate', 'failed'], true)) {
                return true;
            }
        }

        return false;
    }

    private static function isAbsoluteHttpUrl(#[\SensitiveParameter] string $url): bool
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return false;
        }

        return in_array(strtolower($parts['scheme']), ['http', 'https'], true);
    }

    /**
     * @throws ConfigException when the value is not a duration greater than zero
     */
    private static function positiveDuration(string $field, Duration|string $value): string
    {
        try {
            return DurationArgument::positive($field, $value);
        } catch (VoltTestException $e) {
            throw new ConfigException($e->getMessage(), 0, $e);
        }
    }

    private static function describe(mixed $value): string
    {
        return is_scalar($value) ? var_export($value, true) : get_debug_type($value);
    }
}
