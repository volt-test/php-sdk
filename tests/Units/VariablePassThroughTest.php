<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

/**
 * The engine fills built-in variables, faker values and filters during the run; the SDK writes
 * them into the definition exactly as given.
 */
class VariablePassThroughTest extends TestCase
{
    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function references(): array
    {
        $references = [
            '${uuid}', '${random_int(1,100)}', '${random_string(8)}', '${timestamp}', '${vu_id}',
            '${iteration}', '${env.API_KEY}', '${counter}', '${fake.email}', '${email|urlencode}',
        ];

        return array_combine($references, array_map(static fn (string $r): array => [$r], $references));
    }

    #[DataProvider('references')]
    public function testTheReferenceIsWrittenUnchanged(string $reference): void
    {
        $test = VoltTest::create('Variables')->load(Load::constant(virtualUsers: 1, duration: '1s'));
        $scenario = $test->scenario('S');
        $scenario->step('Url')->get('https://example.com/items/' . $reference . '?q=' . $reference)->header('X-Value', $reference);
        $scenario->step('Json array')->post('https://example.com/json')->json(['value' => $reference, 'text' => 'id ' . $reference]);
        $scenario->step('Json string')->post('https://example.com/json')->json('{"value":"' . $reference . '"}');
        $scenario->step('Form')->post('https://example.com/form')->form(['value' => $reference]);
        $scenario->step('Body')->post('https://example.com/body')->body('value=' . $reference, 'text/plain');

        $definition = $test->toArray();
        $this->assertSame('2.0', $definition['schema_version']);
        $steps = self::at($definition, 'scenarios', 0, 'steps');

        $this->assertSame('https://example.com/items/' . $reference . '?q=' . $reference, self::at($steps, 0, 'request', 'url'));
        $this->assertSame($reference, self::at($steps, 0, 'request', 'headers', 'X-Value'));
        $this->assertSame(['value' => $reference, 'text' => 'id ' . $reference], self::at($steps, 1, 'request', 'body_json'));
        $this->assertSame('{"value":"' . $reference . '"}', self::at($steps, 2, 'request', 'body'));
        $this->assertSame($reference, self::at($steps, 3, 'request', 'fields', 'value'));
        $this->assertSame('value=' . $reference, self::at($steps, 4, 'request', 'body'));

        // The JSON text holds the reference byte for byte too: no escaping of /, | or ( ).
        $json = $test->toJson();
        $this->assertSame(8, substr_count($json, $reference), 'every place the reference was given');
    }

    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if ($value instanceof \stdClass) {
                $value = get_object_vars($value)[(string) $key] ?? null;
            } elseif (is_array($value)) {
                $value = $value[$key] ?? null;
            } else {
                self::fail('no value at ' . implode('.', $path));
            }
        }

        return $value;
    }
}
