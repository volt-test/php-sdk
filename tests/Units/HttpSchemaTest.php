<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Step;
use VoltTest\VoltTest;

/**
 * http(), tls(), cookies(), Step::followRedirects(), Step::timeout(), Step::discardBody(), Step::clearCookies(),
 * Step::host() and header() lists against the contract schema. The schema is a byte-for-byte
 * copy from contract v0.11.0 (unchanged since v0.10.0, whose folder holds it); a contract bump in
 * the SDK must refresh it.
 */
class HttpSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract-v0.10.0/schema/test-definition.schema.json';

    // HTTP options the SDK has no argument for yet. A key added to the schema fails the test until
    // it is either emitted or listed here.
    private const NOT_IN_SDK_YET = [];

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testHttpEmitsEverySchemaKeyNotListedAsMissing(): void
    {
        $test = VoltTest::create('T')->http(
            followRedirects: false,
            maxRedirects: 5,
            version: '1.1',
            maxBodySize: '4mib',
            discardBodies: true,
            connectTimeout: '5s',
            tlsHandshakeTimeout: '5s',
            responseHeaderTimeout: '20s',
        );
        $test->scenario('S')->step('A')->get('https://example.com/');
        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $http = $array['http'] ?? null;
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
        $this->assertSame('boolean', self::field($properties, 'discard_bodies')['type'] ?? null);
        foreach (['max_body_size', 'connect_timeout', 'tls_handshake_timeout', 'response_header_timeout'] as $key) {
            $this->assertSame('string', self::field($properties, $key)['type'] ?? null, $key);
        }
    }

    public function testStepDiscardBodyAndTimeoutAreSchemaKeys(): void
    {
        $plain = (new Step('A'))->get('https://example.com/');
        $step = (new Step('A'))->get('https://example.com/')->timeout('2s')->discardBody();

        $added = array_diff_key($step->toArray(), $plain->toArray());
        $this->assertSame(['discard_body'], array_keys($added));
        $this->assertSame('boolean', self::field(self::properties('Step'), 'discard_body')['type'] ?? null);
        $this->assertSame(['method' => 'GET', 'url' => 'https://example.com/'], $plain->toArray()['request']);
        $this->assertSame(['method' => 'GET', 'url' => 'https://example.com/', 'timeout' => '2s'], $step->toArray()['request']);
        $this->assertSame('string', self::field(self::properties('Request'), 'timeout')['type'] ?? null);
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

    public function testCookiesAndClearCookiesAreSchemaKeysAtEachLevel(): void
    {
        $plain = VoltTest::create('T');
        $plain->scenario('S')->step('A')->get('https://example.com/');
        $test = VoltTest::create('T')->cookies(['locale' => 'en-GB']);
        $test->scenario('S')->cookies(['cart' => '${cart}'])->step('A')->get('https://example.com/')->cookies(['1' => 'x'])->clearCookies();
        $before = json_decode($plain->toJson(), true, 512, JSON_THROW_ON_ERROR);
        $after = json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($before);
        $this->assertIsArray($after);
        $this->assertSame('2.0', $after['schema_version']);

        $this->assertSame(['cookies'], array_keys(array_diff_key($after, $before)));
        $this->assertSame(['cookies'], array_keys(array_diff_key(self::dig($after, 'scenarios', 0), self::dig($before, 'scenarios', 0))));
        $this->assertSame(
            ['cookies', 'clear_cookies'],
            array_keys(array_diff_key(self::dig($after, 'scenarios', 0, 'steps', 0), self::dig($before, 'scenarios', 0, 'steps', 0)))
        );

        $topLevel = self::schema()['properties'] ?? null;
        $this->assertIsArray($topLevel);
        foreach ([
            'cookies' => [self::field($topLevel, 'cookies'), self::dig($after, 'cookies')],
            'scenarios[0].cookies' => [self::field(self::properties('Scenario'), 'cookies'), self::dig($after, 'scenarios', 0, 'cookies')],
            'steps[0].cookies' => [self::field(self::properties('Step'), 'cookies'), self::dig($after, 'scenarios', 0, 'steps', 0, 'cookies')],
        ] as $path => [$field, $emitted]) {
            $this->assertSame('object', $field['type'] ?? null, $path);
            $values = self::dig($field, 'additionalProperties');
            $this->assertSame('string', $values['type'] ?? null, $path);
            $namePattern = self::dig($field, 'propertyNames')['pattern'] ?? null;
            $valuePattern = $values['pattern'] ?? null;
            $this->assertIsString($namePattern);
            $this->assertIsString($valuePattern);
            foreach ($emitted as $name => $value) {
                $this->assertIsString($value);
                $this->assertMatchesRegularExpression('/' . $namePattern . '/', (string) $name, "{$path} name");
                $this->assertMatchesRegularExpression('/' . $valuePattern . '/', $value, "{$path} value");
            }
        }
        $this->assertSame('boolean', self::field(self::properties('Step'), 'clear_cookies')['type'] ?? null);
        // Written as JSON objects, never lists, so a numeric name stays a name.
        $this->assertStringContainsString('"cookies":{"1":"x"}', (string) json_encode($test->toArray()));
    }

    public function testAHeaderListAndHostAreSchemaHeaderValues(): void
    {
        $step = (new Step('A'))->get('https://example.com/')->header('X-Rep', ['a', 'b'])->header('Accept', 'text/html')->host('shop.example.test');
        $request = json_decode((string) json_encode($step->toArray()), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($request);
        $this->assertSame(['X-Rep' => ['a', 'b'], 'Accept' => 'text/html', 'Host' => 'shop.example.test'], self::dig($request, 'request', 'headers'));

        $field = self::field(self::properties('Request'), 'headers');
        $this->assertSame('object', $field['type'] ?? null);
        $this->assertSame(
            [['type' => 'string'], ['items' => ['type' => 'string'], 'type' => 'array', 'minItems' => 1]],
            self::dig($field, 'additionalProperties')['anyOf'] ?? null
        );
    }

    /**
     * The array at $keys under $value, asserting each level is an array.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private static function dig(array $value, string|int ...$keys): array
    {
        foreach ($keys as $key) {
            $value = $value[$key] ?? null;
            self::assertIsArray($value, (string) $key);
        }

        return $value;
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
