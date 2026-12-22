<?php

namespace Tests\Units\Cloud;

use VoltTest\Exceptions\ConfigException;

/**
 * tls() and histograms() on cloud runs.
 */
class CloudTlsTest extends CloudTestCase
{
    private const CERT = "-----BEGIN CERTIFICATE-----\nAAAA\n-----END CERTIFICATE-----\n";

    public function testTlsValuesAreSentAsGivenAndFilesAreNotLookedUp(): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $test = $this->test($manager)->tls(minVersion: '1.3', clientCert: 'missing/client.pem', clientKey: self::CERT, caCert: self::CERT);

        $test->cloud(self::KEY)->dispatch();

        $definition = json_decode($manager->getWrittenInput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($definition);
        $this->assertSame('2.0', $definition['schema_version']);
        // The cloud refuses the path itself, with its own message.
        $this->assertSame(['min_version' => '1.3', 'client_cert' => 'missing/client.pem', 'client_key' => self::CERT, 'ca_cert' => self::CERT], $definition['tls']);
    }

    public function testCloudRefusesHistogramsBeforeAnyProcess(): void
    {
        $manager = $this->engine(self::fixture('receipt.json'));
        $test = $this->test($manager)->histograms();

        try {
            $test->cloud(self::KEY);
            $this->fail('cloud() took a test with histograms on');
        } catch (ConfigException $e) {
            $this->assertSame('cloud() runs have no histograms: call histograms(false) before cloud()', $e->getMessage());
        }
        $this->assertFalse($manager->wasProcessStarted());
        $this->assertSame(0, $manager->engineVersionReads());

        $test->histograms(false)->cloud(self::KEY)->dispatch();
        $this->assertSame([['--cloud', '--detach', '--progress', 'jsonl']], $manager->engineArguments());
    }
}
