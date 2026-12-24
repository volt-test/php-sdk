<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\File;
use VoltTest\VoltTest;

/**
 * Step::multipart(), File, Step::binaryBody() and Step::binaryResponse() against the contract
 * schema, a byte-for-byte copy from contract v0.11.0 (unchanged since v0.10.0, whose folder holds
 * it); a contract bump in the SDK must refresh it.
 */
class MultipartSchemaTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/files/contract-v0.10.0/schema/test-definition.schema.json';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testEmittedRequestAndStepKeysAreSchemaKeys(): void
    {
        $array = self::decoded(self::test());

        $this->assertSame('2.0', $array['schema_version']);
        $requestKeys = array_keys(self::properties('Request'));
        $stepKeys = array_keys(self::properties('Step'));
        $steps = self::dig($array, 'scenarios', 0, 'steps');
        $this->assertCount(3, $steps);
        foreach ($steps as $i => $step) {
            $this->assertIsArray($step);
            $this->assertSame([], array_values(array_diff(array_keys($step), $stepKeys)), "steps[{$i}]");
            $this->assertSame([], array_values(array_diff(array_keys(self::dig($step, 'request')), $requestKeys)), "steps[{$i}].request");
        }
        $this->assertSame(['method', 'url', 'body_type', 'fields', 'files'], array_keys(self::dig($steps, 0, 'request')));
        $this->assertSame(['method', 'url', 'headers', 'body_base64'], array_keys(self::dig($steps, 1, 'request')));
        $this->assertSame('binary', self::dig($steps, 2)['response_type'] ?? null);
    }

    public function testBodyTypeFieldsFilesAndBodyBase64HaveTheSchemaTypes(): void
    {
        $properties = self::properties('Request');

        $bodyType = self::field($properties, 'body_type');
        $this->assertSame('string', $bodyType['type'] ?? null);
        $this->assertContains('multipart', self::dig($bodyType, 'anyOf', 0, 'enum'));
        $fields = self::field($properties, 'fields');
        $this->assertSame('object', $fields['type'] ?? null);
        $this->assertSame(['type' => 'string'], $fields['additionalProperties'] ?? null);
        $files = self::field($properties, 'files');
        $this->assertSame('object', $files['type'] ?? null);
        $this->assertSame(['$ref' => '#/$defs/FilePart'], $files['additionalProperties'] ?? null);
        $this->assertSame('string', self::field($properties, 'body_base64')['type'] ?? null);

        $responseType = self::field(self::properties('Step'), 'response_type');
        $this->assertSame('string', $responseType['type'] ?? null);
        $this->assertContains('binary', self::dig($responseType, 'anyOf', 0, 'enum'));
    }

    public function testFilesEmitEveryFilePartKeyAndExactlyOneSource(): void
    {
        $files = self::dig(self::decoded(self::test()), 'scenarios', 0, 'steps', 0, 'request', 'files');

        $filePart = self::def('FilePart');
        $this->assertFalse($filePart['additionalProperties'] ?? null);
        $partKeys = array_keys(self::properties('FilePart'));
        $this->assertSame(['path', 'content_base64', 'filename', 'content_type'], $partKeys);
        $emitted = [];
        foreach ($files as $name => $part) {
            $this->assertIsArray($part);
            $emitted = [...$emitted, ...array_keys($part)];
            $this->assertSame([], array_values(array_diff(array_keys($part), $partKeys)), (string) $name);
            foreach (array_keys($part) as $key) {
                $this->assertSame('string', self::field(self::properties('FilePart'), $key)['type'] ?? null, "{$name}.{$key}");
            }
            // The schema's oneOf: a non-empty path or a non-empty content_base64, never both.
            $this->assertSame(1, count(array_intersect(['path', 'content_base64'], array_keys($part))), (string) $name);
            $this->assertNotSame('', $part['path'] ?? $part['content_base64'] ?? '', (string) $name);
        }
        $this->assertSame($partKeys, array_values(array_intersect($partKeys, $emitted)), 'a FilePart key is never emitted');
        $this->assertSame(
            [['properties' => ['path' => ['minLength' => 1]], 'required' => ['path']], ['properties' => ['content_base64' => ['minLength' => 1]], 'required' => ['content_base64']]],
            $filePart['oneOf'] ?? null
        );
    }

    private static function test(): VoltTest
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('S');
        $scenario->step('Upload')->post('https://example.com/upload')->multipart(
            fields: ['title' => 'Report'],
            files: [
                'report' => File::path('fixtures/report.pdf', filename: 'report.pdf', contentType: 'application/pdf'),
                'avatar' => File::bytes("\x89PNG", filename: 'a.png', contentType: 'image/png'),
                'notes' => 'notes.txt',
            ],
        );
        $scenario->step('Bytes')->put('https://example.com/blob')->binaryBody("\x00\x01");
        $scenario->step('Logo')->get('https://example.com/logo.png')->binaryResponse()->checkBodyContains('PNG');

        return $test;
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function decoded(VoltTest $test): array
    {
        $decoded = json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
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
