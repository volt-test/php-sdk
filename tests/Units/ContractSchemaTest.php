<?php

namespace Tests\Units;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Load\Load;
use VoltTest\VoltTest;

/**
 * The SDK's JSON output against the contract v0.10.0 schema (a byte copy in
 * tests/Units/files/contract-v0.10.0/schema/test-definition.schema.json).
 */
class ContractSchemaTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/files/contract-v0.10.0';

    private const SCHEMA = self::FIXTURES . '/schema/test-definition.schema.json';

    private static ?object $schema = null;

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testEveryValidExampleMatchesTheSchema(): void
    {
        foreach (self::validExamples() as $file => $json) {
            $this->assertMatchesContract($json, $file);
        }
    }

    public function testEveryReadableExampleRoundTripsThroughTheSchema(): void
    {
        $readable = 0;
        $refused = [];
        foreach (self::validExamples() as $file => $json) {
            try {
                $roundTripped = VoltTest::fromJson($json)->toJson();
            } catch (ConfigException) {
                $refused[] = $file;

                continue;
            }

            ++$readable;
            $this->assertMatchesContract($roundTripped, $file);
        }

        // Only the fixture with region_config is still refused by fromJson(); the other 29 must round-trip.
        $this->assertSame(['full.json'], $refused);
        $this->assertSame(29, $readable);
    }

    public function testAJsonFromAnSdkBuiltTestMatchesTheSchema(): void
    {
        $test = VoltTest::create('SDK-built contract check', 'Definition assembled through the fluent API')
            ->http(timeout: '10s', followRedirects: false, maxRedirects: 3)
            ->load(Load::rate(rate: 5, duration: '30s', preallocatedVirtualUsers: 1, maxVirtualUsers: 2, stopGrace: '1s'));

        $test->scenario('Checkout')
            ->step('Create item')
            ->post('https://example.com/items')
            ->header('Content-Type', 'application/json')
            ->json(['name' => 'widget'])
            ->extractJson('item_id', 'id')
            ->extractHeader('request_id', 'X-Request-Id')
            ->extractCookie('session', 'sid')
            ->checkStatus(201)
            ->checkHeaderExists('X-Request-Id')
            ->checkBodyContains('widget')
            ->checkJsonExists('id');

        $test->scenario('Follow-up')
            ->step('Read item')
            ->get('https://example.com/items/${item_id}')
            ->checkStatus(200);

        $this->assertMatchesContract($test->toJson(), 'sdk-built.json');
    }

    /**
     * @return iterable<string, array{Load}>
     */
    public static function sdkLoadTypes(): iterable
    {
        yield 'constant' => [Load::constant(virtualUsers: 2, duration: '10s', rampUp: '2s', stopGrace: '1s')];
        yield 'stages' => [Load::stages(initialVirtualUsers: 1, rampDownGrace: '1s', stopGrace: '1s')->rampTo(2, over: '10s')->hold('5s')];
        yield 'rate' => [Load::rate(rate: 5, duration: '30s', preallocatedVirtualUsers: 1, maxVirtualUsers: 2, stopGrace: '1s')];
        yield 'ramping rate' => [Load::rampingRate(preallocatedVirtualUsers: 1, maxVirtualUsers: 2, stopGrace: '1s')->rampTo(5, over: '10s')];
    }

    #[DataProvider('sdkLoadTypes')]
    public function testEverySdkLoadTypeMatchesTheSchema(Load $load): void
    {
        $test = VoltTest::create('Load schema check')->load($load);
        $test->scenario('Default')->step('Home')->get('https://example.com/');

        $this->assertMatchesContract($test->toJson(), 'sdk-'.$load->type().'.json');
    }

    public function testAOneXStepKeyFailsTheSchema(): void
    {
        $minimal = file_get_contents(self::FIXTURES . '/minimal.json');
        $this->assertIsString($minimal);

        $definition = json_decode($minimal, false, 512, JSON_THROW_ON_ERROR);
        $this->assertInstanceOf(\stdClass::class, $definition);
        $this->assertIsArray($definition->scenarios);
        $this->assertInstanceOf(\stdClass::class, $definition->scenarios[0]);
        $this->assertIsArray($definition->scenarios[0]->steps);
        $this->assertInstanceOf(\stdClass::class, $definition->scenarios[0]->steps[0]);

        $definition->scenarios[0]->steps[0]->validate = true;

        $errors = $this->contractErrors(json_encode($definition, JSON_THROW_ON_ERROR));
        $report = implode("\n", $errors);

        $this->assertStringContainsString('scenarios.0.steps.0', $report);
        $this->assertStringContainsString('validate', $report);
    }

    private function assertMatchesContract(string $json, string $label): void
    {
        $this->assertSame([], $this->contractErrors($json), $label);
    }

    /**
     * @return list<string>
     */
    private function contractErrors(string $json): array
    {
        $data = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $result = (new Validator())->validate($data, self::schema());
        $error = $result->error();

        if (! $error instanceof ValidationError) {
            return [];
        }

        $errors = [];
        self::collectErrors($error, $errors);

        return $errors;
    }

    /**
     * @param list<string> $errors
     */
    private static function collectErrors(ValidationError $error, array &$errors): void
    {
        $subErrors = $error->subErrors();
        if ($subErrors !== []) {
            foreach ($subErrors as $subError) {
                if ($subError instanceof ValidationError) {
                    self::collectErrors($subError, $errors);
                }
            }

            return;
        }

        $path = implode('.', $error->data()->fullPath());
        $errors[] = ($path === '' ? '$' : $path) . ': ' . $error->message() . ' ' . json_encode($error->args(), JSON_THROW_ON_ERROR);
    }

    private static function schema(): object
    {
        if (self::$schema === null) {
            $schema = json_decode((string) file_get_contents(self::SCHEMA), false, 512, JSON_THROW_ON_ERROR);
            self::assertInstanceOf(\stdClass::class, $schema);
            self::$schema = $schema;
        }

        return self::$schema;
    }

    /**
     * @return array<string, string>
     */
    private static function validExamples(): array
    {
        $files = glob(self::FIXTURES . '/*.json');
        self::assertIsArray($files);
        self::assertCount(30, $files);
        sort($files);

        $examples = [];
        foreach ($files as $file) {
            $json = file_get_contents($file);
            self::assertIsString($json);
            $examples[basename($file)] = $json;
        }

        return $examples;
    }
}
