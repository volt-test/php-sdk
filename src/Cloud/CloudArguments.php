<?php

namespace VoltTest\Cloud;

use VoltTest\Exceptions\ConfigException;

/**
 * Checks the arguments of VoltTest::cloud(). No message repeats the key or an env value.
 *
 * @internal
 */
final class CloudArguments
{
    private const API_KEY_ENV = 'VOLTTEST_API_KEY';

    private const ENV_PREFIX = 'VOLT_TEST_ENV_';

    /**
     * The engine's environment: the API key and the ${env.NAME} values, by variable name.
     *
     * @param array<array-key, mixed> $env
     *
     * @return array<string, string>
     *
     * @throws ConfigException when the key is missing or malformed, or an entry of $env is not a
     *                         name and a string
     */
    public static function environment(#[\SensitiveParameter] ?string $apiKey, #[\SensitiveParameter] array $env): array
    {
        $apiKey ??= getenv(self::API_KEY_ENV);
        if ($apiKey === false || $apiKey === '') {
            throw new ConfigException(sprintf(
                'cloud() needs a VoltTest Cloud API key: pass apiKey or set %s. Create a key at %s',
                self::API_KEY_ENV,
                CloudOutput::API_KEYS_URL
            ));
        }
        if (preg_match('/\Avt_[!-~]+\z/', $apiKey) !== 1) {
            throw new ConfigException(sprintf(
                "The API key passed to cloud() or set in %s is not a VoltTest Cloud key: one starts with 'vt_' and holds no spaces or line breaks. Your keys are at %s",
                self::API_KEY_ENV,
                CloudOutput::API_KEYS_URL
            ));
        }

        $variables = [self::API_KEY_ENV => $apiKey];
        foreach ($env as $name => $value) {
            if (! is_string($name)) {
                throw new ConfigException(sprintf('cloud() env must map names to values; entry %d has no name', $name));
            }
            // The engine's rule for ${env.NAME}; it skips any other variable without a word.
            if (preg_match('/\A[A-Za-z0-9_]+\z/', $name) !== 1) {
                throw new ConfigException(sprintf(
                    "cloud() env names may only hold letters, digits and '_', got '%s'",
                    $name
                ));
            }
            if (! is_string($value)) {
                throw new ConfigException(sprintf("cloud() env '%s' must be a string, got %s", $name, get_debug_type($value)));
            }
            if (str_contains($value, "\0")) {
                throw new ConfigException(sprintf("cloud() env '%s' must not hold a NUL byte", $name));
            }
            $variables[self::ENV_PREFIX . $name] = $value;
        }

        return $variables;
    }

    /**
     * The definition's region_config, or [] for no regions.
     *
     * @param array<array-key, mixed> $regions a list of region codes, or a map of region code to
     *                                         percent
     *
     * @return list<array{region: string, weight: int}>
     *
     * @throws ConfigException when $regions is neither, repeats a region, or the percents are not
     *                         whole numbers of 1 or more that add up to 100
     */
    public static function regionConfig(array $regions): array
    {
        if ($regions === []) {
            return [];
        }

        $config = [];
        $isList = array_is_list($regions);
        $share = intdiv(100, count($regions));
        foreach ($regions as $key => $value) {
            [$region, $weight] = $isList ? [$value, $share] : [$key, $value];
            if (! is_string($region) || trim($region) === '') {
                throw new ConfigException(sprintf(
                    "cloud() regions must be a list of region codes such as 'us-east-1', or a map of region code to percent; entry '%s' has no region code",
                    $key
                ));
            }
            if (in_array($region, array_column($config, 'region'), true)) {
                throw new ConfigException(sprintf("cloud() regions names '%s' twice", $region));
            }
            if (! is_int($weight) || $weight < 1) {
                throw new ConfigException(sprintf(
                    "cloud() regions: the percent of '%s' must be a whole number of 1 or more, got %s",
                    $region,
                    is_scalar($weight) ? var_export($weight, true) : get_debug_type($weight)
                ));
            }
            $config[] = ['region' => $region, 'weight' => $weight];
        }
        if ($isList) {
            $config[0]['weight'] += 100 - $share * count($config);
        }

        $total = array_sum(array_column($config, 'weight'));
        if ($total !== 100) {
            throw new ConfigException(sprintf('cloud() regions: the percents must add up to 100, got %d', $total));
        }

        return $config;
    }
}
