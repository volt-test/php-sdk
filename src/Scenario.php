<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\VoltTestException;
use VoltTest\Load\Load;
use VoltTest\Result\Progress;
use VoltTest\Result\Result;

/**
 * A scenario as a class: extend it, add the steps in steps(), and pass the class to
 * VoltTest::scenarios(). It writes the same definition as a scenario made with VoltTest::scenario().
 * To run one class alone, call run() on it.
 *
 * Example: final class BuyerScenario extends Scenario
 * {
 *     public function steps(Steps $s): void
 *     {
 *         $s->step('Home')->get('/');
 *     }
 * }
 * Example: BuyerScenario::run(target: 'https://shop.example.com', load: Load::constant(virtualUsers: 10, duration: '1m'))
 */
abstract class Scenario
{
    /**
     * Sets the scenario's name, weight, think time, data file and its other settings. Runs before
     * steps(). The default sets nothing. A relative path of a data file is read from the folder of the
     * class file.
     *
     * Example: $c->thinkTime('1s-3s')->weight(70);
     * Example: $c->data(Csv::file('users.csv'))
     */
    public function configure(ScenarioConfig $c): void
    {
    }

    /**
     * Adds the steps, as the closure given to ScenarioBuilder::steps() does. A relative path of a file
     * to upload is read from the folder of the class file. include() adds the steps of a SharedSteps
     * class.
     *
     * Example: $s->step('Upload')->post('/profile')->multipart(files: ['avatar' => 'avatar.png'])
     * Example: $s->include(LoginSteps::class, prefix: 'Auth')
     */
    abstract public function steps(Steps $s): void;

    /**
     * Runs this scenario alone on this machine, as a test with one scenario, and returns its result
     * as VoltTest::run() does. It shows the same line while the test runs and prints the same short
     * result, under the name of the scenario. A weight the class sets is left out.
     *
     * The class must be creatable without constructor arguments. For one that needs them, or to run
     * in the cloud, use VoltTest::create() and scenarios(). Called on an object, run() still creates
     * a new one, so the values of that object are not used.
     *
     * Example: $result = BuyerScenario::run(target: 'https://shop.example.com', load: Load::constant(virtualUsers: 10, duration: '1m'));
     *
     * @param Load|null $load Leave it out when configure() calls load(), and only then.
     * @param array{timeout?: Duration|string, idleTimeout?: Duration|string, debug?: bool, followRedirects?: bool, maxRedirects?: int, version?: string, maxBodySize?: string, discardBodies?: bool, connectTimeout?: Duration|string, tlsHandshakeTimeout?: Duration|string, responseHeaderTimeout?: Duration|string} $http The arguments of VoltTest::http(), by name.
     * @param array{insecureSkipVerify?: bool, minVersion?: string, clientCert?: string, clientKey?: string, caCert?: string} $tls The arguments of VoltTest::tls(), by name. File paths are read from the current directory.
     * @param array<array-key, mixed> $thresholds As VoltTest::thresholds() takes them, with the same
     *                                            `failed < 1` added. An error limit set in configure()
     *                                            belongs to the scenario and does not replace it: pass it
     *                                            here.
     * @param array<array-key, mixed> $env As VoltTest::run() takes them.
     * @param (callable(Progress): void)|null $onProgress
     * @param bool $printResult False prints nothing, as VoltTest::run() describes.
     *
     * @throws ConfigException when the class can't be created from its name or is a runOnce() or
     *                         teardown() scenario, when it has no load, or gets `load:` although
     *                         configure() sets one, when http or tls has an unknown name or a value of a
     *                         wrong type, or when the test is invalid as VoltTest::run() describes
     * @throws VoltTestException as VoltTest::run() describes
     */
    final public static function run(
        #[\SensitiveParameter]
        string $target,
        ?Load $load = null,
        array $http = [],
        #[\SensitiveParameter]
        array $tls = [],
        array $thresholds = [],
        #[\SensitiveParameter]
        array $env = [],
        ?callable $onProgress = null,
        bool $printResult = true,
    ): Result {
        // VoltTest::run() checks env too, but only once the class has run.
        EnvArgument::variables($env, 'run()');

        return VoltTest::forScenario(static::class, $target, $load, $http, $tls, $thresholds)->run($onProgress, $env, $printResult);
    }
}
