<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Load\Stages;

class Configuration
{
    public const SCHEMA_VERSION = '2.0';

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

    // Null means load() was never called.
    private ?Load $load = null;

    /** @var list<int> */
    private array $expectedStatuses = [];

    /** @var list<string|array{expr: string, abort_on_fail: true, delay_abort?: string}> */
    private array $thresholds = [];

    public function __construct(string $name, string $description = '')
    {
        $this->name = $name;
        $this->description = $description;
    }

    /**
     * The test-level definition keys, without scenarios. Only keys that are set are emitted.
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
     * toArray() plus the target.url and target.idle_timeout defaults for an engine run.
     *
     * @internal
     *
     * @return array<string, mixed>
     *
     * @throws VoltTestException when a Load::stages() has no rampTo() or hold() step
     */
    public function toRunArray(): array
    {
        return $this->build(
            $this->targetUrl ?? self::RUN_DEFAULT_URL,
            $this->idleTimeout ?? self::RUN_DEFAULT_IDLE_TIMEOUT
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
    public function setBaseUrl(string $baseUrl): self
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
    public function restoreBaseUrl(string $baseUrl): self
    {
        if (! str_starts_with($baseUrl, '${') && ! self::isAbsoluteHttpUrl($baseUrl)) {
            throw new ConfigException(sprintf(
                "target.base_url must be an absolute http(s) URL such as 'https://api.example.com' or start with \${...}, got '%s'",
                $baseUrl
            ));
        }
        if (strpbrk($baseUrl, '?#') !== false) {
            throw new ConfigException(sprintf(
                "target.base_url must not contain a query string or fragment, got '%s'",
                $baseUrl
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
    public function restoreTargetUrl(string $url): self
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
     * @throws ConfigException when a timeout is not a duration greater than zero
     */
    public function setHttp(
        Duration|string|null $timeout = null,
        Duration|string|null $idleTimeout = null,
        ?bool $debug = null,
    ): self {
        // Check every argument before changing anything.
        $timeout = $timeout === null ? null : self::positiveDuration('http() timeout', $timeout);
        $idleTimeout = $idleTimeout === null ? null : self::positiveDuration('http() idleTimeout', $idleTimeout);

        $this->httpTimeout = $timeout ?? $this->httpTimeout;
        $this->idleTimeout = $idleTimeout ?? $this->idleTimeout;
        $this->httpDebug = $debug ?? $this->httpDebug;

        return $this;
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
     * Sets the test-level thresholds; an empty list clears them.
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
     * @throws VoltTestException when a Load::stages() has no rampTo() or hold() step
     */
    public function setLoad(Load $load): self
    {
        if ($load instanceof Stages && ! $load->hasSteps()) {
            throw new VoltTestException(
                'Load::stages() needs at least one rampTo() or hold() step. '
                . 'rampTo() and hold() return a new object, so use the value they return.'
            );
        }
        $this->load = $load;

        return $this;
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
     * @throws VoltTestException when a Load::stages() has no rampTo() or hold() step
     */
    private function build(?string $targetUrl, ?string $idleTimeout): array
    {
        $array = [
            'schema_version' => self::SCHEMA_VERSION,
            'name' => $this->name,
        ];
        if ($this->description !== '') {
            $array['description'] = $this->description;
        }

        $array += $this->load === null ? ['virtual_users' => 1] : $this->load->toArray();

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
        if ($this->thresholds !== []) {
            $array['thresholds'] = $this->thresholds;
        }

        return $array;
    }

    private static function isAbsoluteHttpUrl(string $url): bool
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
