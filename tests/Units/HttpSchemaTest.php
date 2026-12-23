<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * http(), tls() and Step::followRedirects() against the contract schema. The schema is a byte-for-byte
 * copy from contract v0.11.0 (unchanged since v0.10.0, whose folder holds it); a contract bump in
 * the SDK must refresh it.
 */
class HttpSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract-v0.10.0/schema/test-definition.schema.json';

    // HTTP options the SDK has no argument for yet. A key added to the schema fails the test until
    // it is either emitted or listed here.
    private const NOT_IN_SDK_YET = ['max_body_size', 'discard_bodies', 'connect_timeout', 'tls_handshake_timeout', 'response_header_timeout'];

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testHttpEmitsEverySchemaKeyNotListedAsMissing(): void
    {
        $test = VoltTest::create('T')->http(followRedirects: false, maxRedirects: 5, version: '1.1');
        $test->scenario('S')->step('A')->get('https://example.com/');
        $http = $test->toArray()['http'] ?? null;
        $this->assertIsArray($http);

        $properties = self::properties('HTTPOptions');
        $this->assertSame([], array_values(array_diff(self::NOT_IN_SDK_YET, array_keys($properties))), 'NOT_IN_SDK_YET names a key the schema lacks');
        $this->assertSame(
            array_values(array_diff(array_keys($properties), self::NOT_IN_SDK_YET)),
            array_keys($http)
        );
    }

    public function testEmittedHttpValuesHaveTheSchemaTypes(): void
    {
        $properties = self::properties('HTTPOptions');

        $this->assertSame('boolean', self::field($properties, 'follow_redirects')['type'] ?? null);
        $this->assertSame('integer', self::field($properties, 'max_redirects')['type'] ?? null);
        $this->assertSame('string', self::field($properties, 'version')['type'] ?? null);
        // "1.1" is the only version value other than the empty string, which means not set.
        $this->assertSame([['enum' => ['1.1']], ['maxLength' => 0]], self::field($properties, 'version')['anyOf'] ?? null);
    }

    public function testDefinitionHttpIsTheHttpOptionsObject(): void
    {
        $properties = self::schema()['properties'] ?? null;
        $this->assertIsArray($properties);
        $http = $properties['http'] ?? null;
        $this->assertIsArray($http);

        $this->assertSame('#/$defs/HTTPOptions', $http['$ref'] ?? null);
        $this->assertFalse(self::def('HTTPOptions')['additionalProperties'] ?? null);
    }

    public function testStepFollowRedirectsAddsTheSchemasStepKeys(): void
    {
        $plain = (new Step('A'))->get('https://example.com/')->toArray();
        $added = array_diff_key((new Step('A'))->get('https://example.com/')->followRedirects(true, max: 3)->toArray(), $plain);

        $properties = self::properties('Step');
        $this->assertSame(['follow_redirects', 'max_redirects'], array_keys($added));
        $this->assertSame('boolean', self::field($properties, 'follow_redirects')['type'] ?? null);
        $this->assertSame('integer', self::field($properties, 'max_redirects')['type'] ?? null);
    }

    public function testTlsEmitsEverySchemaKey(): void
    {
        $test = VoltTest::create('T')->tls(insecureSkipVerify: true, minVersion: '1.2', clientCert: 'c.pem', clientKey: 'k.pem', caCert: 'ca.pem');
        $test->scenario('S')->step('A')->get('https://example.com/');
        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $tls = $array['tls'] ?? null;
        $this->assertIsArray($tls);

        $properties = self::properties('TLSOptions');
        $this->assertSame(array_keys($properties), array_keys($tls));
        $this->assertSame('boolean', self::field($properties, 'insecure_skip_verify')['type'] ?? null);
        foreach (['min_version', 'client_cert', 'client_key', 'ca_cert'] as $key) {
            $this->assertSame('string', self::field($properties, $key)['type'] ?? null, $key);
        }
        // The versions tls() takes, and the empty string, which means not set.
        $this->assertSame([['enum' => ['1.0', '1.1', '1.2', '1.3']], ['maxLength' => 0]], self::field($properties, 'min_version')['anyOf'] ?? null);
    }

    public function testDefinitionTlsIsTheTlsOptionsObject(): void
    {
        $properties = self::schema()['properties'] ?? null;
        $this->assertIsArray($properties);
        $tls = $properties['tls'] ?? null;
        $this->assertIsArray($tls);

        $this->assertSame('#/$defs/TLSOptions', $tls['$ref'] ?? null);
        $this->assertFalse(self::def('TLSOptions')['additionalProperties'] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function properties(string $def): array
    {
        $properties = self::def($def)['properties'] ?? null;
        self::assertIsArray($properties, "\$defs.{$def}.properties");

        return $properties;
    }

    /**
     * @param array<array-key, mixed> $properties
     *
     * @return array<array-key, mixed>
     */
    private static function field(array $properties, string $key): array
    {
        $field = $properties[$key] ?? null;
        self::assertIsArray($field, $key);

        return $field;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function def(string $def): array
    {
        $defs = self::schema()['$defs'] ?? null;
        self::assertIsArray($defs);
        $found = $defs[$def] ?? null;
        self::assertIsArray($found, "\$defs.{$def}");

        return $found;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function schema(): array
    {
        $decoded = json_decode((string) file_get_contents(self::SCHEMA), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
