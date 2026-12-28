<?php

namespace Tests\Scenarios;

use VoltTest\Load\Load;
use VoltTest\Result\Result;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;

/**
 * Runs of one class that throw while env: and tls: hold a secret, each with the message it throws.
 * They are here and not in the test for the reason SecretBuilds gives. Cut off every engine first.
 */
final class SecretRuns
{
    public const SECRET = 'zzSENTINELsecret';

    /**
     * @return array<string, array{\Closure(): mixed, non-empty-string}>
     */
    public static function all(): array
    {
        $options = 'insecureSkipVerify, minVersion, clientCert, clientKey, caCert';
        $env = ['TOKEN' => self::SECRET];
        $tls = ['clientCert' => 'client.pem', 'clientKey' => self::SECRET];

        return [
            'an unknown tls option' => [
                static fn () => self::run(tls: ['clientSecret' => self::SECRET]),
                "run() tls has no option 'clientSecret'; it takes {$options}",
            ],
            'an unknown tls option next to a client key' => [
                static fn () => self::run(tls: $tls + ['ca' => 'ca.pem']),
                "run() tls has no option 'ca'; it takes {$options}",
            ],
            'a tls list' => [
                static fn () => self::run(tls: [self::SECRET]),
                'run() tls must map option names to values; entry 0 has no name',
            ],
            'a tls value of a wrong type' => [
                static fn () => self::run(tls: ['clientKey' => [self::SECRET]]),
                "run() tls option 'clientKey' must be of type string, got array",
            ],
            'a string for a tls bool' => [
                static fn () => self::run(tls: ['insecureSkipVerify' => self::SECRET]),
                "run() tls option 'insecureSkipVerify' must be of type bool, got string",
            ],
            'a client key without its certificate' => [
                static fn () => self::run(tls: ['clientKey' => self::SECRET]),
                'tls() clientCert and clientKey go together',
            ],
            'a client key given as the CA certificate' => [
                static fn () => self::run(tls: ['caCert' => self::SECRET . "\n"]),
                'tls() caCert must be a file path or inline PEM',
            ],
            'a client key given as the TLS version' => [
                static fn () => self::run(tls: ['minVersion' => self::SECRET]),
                'tls() minVersion must be',
            ],
            'a client key file that is missing' => [
                static fn () => self::run(tls: $tls),
                'tls.client_cert file not found',
            ],
            'a bad env entry after a secret one' => [
                static fn () => self::run(env: $env + ['PORT' => 8080]),
                "run() env 'PORT' must be a string, got int",
            ],
            'an unknown http option' => [
                static fn () => self::run(http: ['tiemout' => '1s'], tls: $tls, env: $env),
                "run() http has no option 'tiemout'",
            ],
            'a class that takes no load' => [
                static fn () => self::runClass(SeedScenario::class, $tls, $env),
                "Tests\Scenarios\SeedScenario::run(): a runOnce() or teardown() scenario can't run alone",
            ],
            'an exception of the class in its constructor' => [
                static fn () => self::runClass(FailingScenario::class, $tls, $env),
                'no shop is configured',
            ],
            'an exception of the class in configure()' => [
                static fn () => self::runClass((new class () extends Scenario {
                    public function configure(ScenarioConfig $c): void
                    {
                        throw new \DomainException('no region');
                    }

                    public function steps(Steps $s): void
                    {
                    }
                })::class, $tls, $env),
                'no region',
            ],
            'an exception of the class in steps()' => [
                static fn () => self::runClass((new class () extends Scenario {
                    public function configure(ScenarioConfig $c): void
                    {
                        $c->name('Buyer');
                    }

                    public function steps(Steps $s): void
                    {
                        throw new \DomainException('no items');
                    }
                })::class, $tls, $env),
                'no items',
            ],
            'a refused target' => [
                static fn () => BuyerScenario::run('shop', Load::constant(1), tls: $tls, env: $env),
                'target.base_url must be an absolute http(s) URL',
            ],
            'a refused threshold' => [
                static fn () => BuyerScenario::run('http://127.0.0.1:1', Load::constant(1), tls: $tls, thresholds: ['p95'], env: $env),
                'thresholds[0]: ',
            ],
        ];
    }

    /**
     * A run that only fails when it needs the engine.
     */
    public static function withoutAnEngine(): Result
    {
        return self::run(env: ['TOKEN' => self::SECRET]);
    }

    /**
     * A real run whose onProgress throws.
     */
    public static function throwInOnProgress(string $target): Result
    {
        return BuyerScenario::run(
            $target,
            Load::constant(virtualUsers: 1, duration: '3s'),
            env: ['TOKEN' => self::SECRET],
            onProgress: static fn () => throw new \DomainException('from onProgress')
        );
    }

    /**
     * @param array<array-key, mixed> $http
     * @param array<array-key, mixed> $tls
     * @param array<array-key, mixed> $env
     */
    private static function run(array $http = [], #[\SensitiveParameter] array $tls = [], #[\SensitiveParameter] array $env = []): Result
    {
        // @phpstan-ignore argument.type, argument.type
        return BuyerScenario::run('http://127.0.0.1:1', Load::constant(1), $http, $tls, env: $env);
    }

    /**
     * @param class-string<Scenario> $class
     * @param array{clientCert: string, clientKey: string} $tls
     * @param array<string, string> $env
     */
    private static function runClass(string $class, #[\SensitiveParameter] array $tls, #[\SensitiveParameter] array $env): Result
    {
        return $class::run('http://127.0.0.1:1', Load::constant(1), tls: $tls, env: $env);
    }
}
