<?php

namespace VoltTest;

use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Load\Stages;

class Configuration
{
    private string $name;

    private string $description;

    private array $target;

    private string $httpTimeout = '';

    private bool $httpDebug = false;

    // Null means load() was never called.
    private ?Load $load = null;

    /** @var array<string, int> */
    private array $regionConfig = [];

    public function __construct(string $name, string $description = '')
    {
        $this->name = $name;
        $this->description = $description;
        $this->target = [
            'url' => 'https://example.com',
            'idle_timeout' => '30s',
        ];
    }

    public function toArray(): array
    {
        $array = [
            'name' => $this->name,
            'description' => $this->description,
            'target' => $this->target,
            'http_debug' => $this->httpDebug,
        ];

        if ($this->load === null) {
            $array['virtual_users'] = 1;
        } else {
            $array = array_merge($array, $this->load->toArray());
        }

        if (trim($this->httpTimeout) !== '') {
            $array['http_timeout'] = $this->httpTimeout;
        }

        if (count($this->regionConfig) > 0) {
            $array['region_config'] = array_map(
                fn (string $region, int $weight) => ['region' => $region, 'weight' => $weight],
                array_keys($this->regionConfig),
                array_values($this->regionConfig)
            );
        }

        return $array;
    }

    public function setTargetUrl(string $url): self
    {
        if (! preg_match('/^https?:\/\//', $url)) {
            throw new VoltTestException('Target URL must start with http:// or https://');
        }
        $parsed = parse_url($url);
        if ($parsed === false || ! isset($parsed['host'])) {
            throw new VoltTestException('Invalid target URL');
        }
        $this->target['url'] = $url;

        return $this;
    }

    public function setIdleTimeout(string $idleTimeout = '30s'): self
    {
        if (! preg_match('/^\d+[smh]$/', $idleTimeout)) {
            throw new VoltTestException('Invalid idle timeout format. Use <number>[s|m|h]');
        }
        $this->target['idle_timeout'] = $idleTimeout;

        return $this;
    }

    /**
     * @deprecated Use setIdleTimeout() instead
     */
    public function setTarget(string $idleTimeout = '30s'): self
    {
        return $this->setIdleTimeout($idleTimeout);
    }

    public function setHttpTimeout(string $httpTimeout): self
    {
        if (! preg_match('/^\d+[smh]$/', $httpTimeout)) {
            throw new VoltTestException('Invalid HTTP timeout format. Use <number>[s|m|h]');
        }
        $this->httpTimeout = $httpTimeout;

        return $this;
    }

    public function setHttpDebug(bool $httpDebug): self
    {
        $this->httpDebug = $httpDebug;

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

    /**
     * @param array $regions Region code => weight (e.g., ['us-east-1' => 60, 'eu-west-1' => 40])
     *
     * @throws VoltTestException
     */
    public function setRegions(array $regions): self
    {
        if (empty($regions)) {
            throw new VoltTestException('Region distribution cannot be empty');
        }

        foreach ($regions as $region => $weight) {
            if (! is_string($region) || trim($region) === '') {
                throw new VoltTestException('Region code must be a non-empty string');
            }

            if (! is_int($weight)) {
                throw new VoltTestException('Region weight must be an integer');
            }

            if ($weight <= 0) {
                throw new VoltTestException('Region weight must be greater than 0');
            }
        }

        $sum = array_sum($regions);
        if ($sum !== 100) {
            throw new VoltTestException("Region weights must sum to 100, got {$sum}");
        }

        $this->regionConfig = $regions;

        return $this;
    }

    public function hasRegions(): bool
    {
        return count($this->regionConfig) > 0;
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
}
