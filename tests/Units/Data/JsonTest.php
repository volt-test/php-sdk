<?php

namespace Tests\Units\Data;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Data\Csv;
use VoltTest\Data\Data;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\VoltTest;

/**
 * Data::json(), the Data base class, and ScenarioBuilder::data() with either source.
 */
class JsonTest extends TestCase
{
    /** @var list<string> */
    private array $tempPaths = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tempPaths) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testModeConstantsAreCsvs(): void
    {
        $this->assertSame(['sequential', 'random', 'unique'], [Data::SEQUENTIAL, Data::RANDOM, Data::UNIQUE]);
        $this->assertSame([Data::SEQUENTIAL, Data::RANDOM, Data::UNIQUE], [Csv::SEQUENTIAL, Csv::RANDOM, Csv::UNIQUE]);
    }

    public function testBothSourcesAreData(): void
    {
        $class = new \ReflectionClass(Data::class);
        $this->assertTrue($class->isAbstract());
        $this->assertTrue($class->isReadOnly());
        $this->assertInstanceOf(Data::class, Csv::file('users.csv'));
        $json = new \ReflectionClass(Data::json('users.json'));
        $this->assertTrue($json->isFinal());
        $this->assertTrue($json->isReadOnly());
        // Only Data::json(), which checks the values, creates one.
        $this->assertFalse($json->isInstantiable());
    }

    public function testDefaultModeIsSequentialAndHasHeaderIsNeverWritten(): void
    {
        // The definition format refuses has_header with JSON.
        $this->assertSame(
            ['data_source' => 'users.json', 'data_format' => 'json', 'mode' => 'sequential'],
            Data::json('users.json')->toArray()
        );
    }

    #[DataProvider('modes')]
    public function testEveryModeIsWritten(string $mode): void
    {
        $this->assertSame(
            ['data_source' => 'users.json', 'data_format' => 'json', 'mode' => $mode],
            Data::json('users.json', mode: $mode)->toArray()
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modes(): array
    {
        return ['sequential' => [Data::SEQUENTIAL], 'random' => [Data::RANDOM], 'unique' => [Data::UNIQUE]];
    }

    public function testToArrayKeepsThePathAsGivenWithoutTouchingTheFilesystem(): void
    {
        $this->assertSame('./missing/../users.json', Data::json('./missing/../users.json')->toArray()['data_source']);
    }

    #[DataProvider('blankPaths')]
    public function testJsonRefusesABlankPath(string $path): void
    {
        try {
            Data::json($path);
            $this->fail('the path was accepted');
        } catch (ConfigException $e) {
            $this->assertSame('data_config.data_source must not be blank: pass the JSON file path to Data::json()', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blankPaths(): array
    {
        return ['empty' => [''], 'spaces' => ['  '], 'tab' => ["\t"]];
    }

    #[DataProvider('badModes')]
    public function testJsonRefusesAnUnknownMode(string $mode): void
    {
        try {
            Data::json('users.json', mode: $mode);
            $this->fail('the mode was accepted');
        } catch (ConfigException $e) {
            $this->assertSame(
                "data_config.mode must be 'sequential', 'random' or 'unique', got '{$mode}'; use Data::SEQUENTIAL, Data::RANDOM or Data::UNIQUE",
                $e->getMessage()
            );
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badModes(): array
    {
        return ['unknown' => ['shuffle'], 'upper case' => ['UNIQUE'], 'empty' => ['']];
    }

    public function testCsvsModeMessageStillNamesItsConstants(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(
            "data_config.mode must be 'sequential', 'random' or 'unique', got 'shuffle'; use Csv::SEQUENTIAL, Csv::RANDOM or Csv::UNIQUE"
        );

        Csv::file('users.csv', mode: 'shuffle');
    }

    // --- on a scenario ---

    public function testScenarioWritesTheJsonDataConfig(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('Buyer');
        $this->assertSame($scenario, $scenario->data(Data::json('no/such/users.json', mode: Data::UNIQUE)));
        $scenario->step('Home')->get('https://example.com/?u=${email}');

        $array = $test->toArray();

        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(
            ['data_source' => 'no/such/users.json', 'data_format' => 'json', 'mode' => 'unique'],
            self::dataConfig($array)
        );
        $json = $test->toJson();
        $this->assertStringNotContainsString('has_header', $json);
        $this->assertSame($json, VoltTest::fromJson($json)->toJson());
    }

    public function testALaterDataCallReplacesTheSourceOfTheOtherFormat(): void
    {
        $test = VoltTest::create('T');
        $scenario = $test->scenario('Buyer')->data(Csv::file('a.csv'))->data(Data::json('b.json'));
        $scenario->step('Home')->get('https://example.com/');

        $array = $test->toArray();
        $this->assertSame('2.0', $array['schema_version']);
        $this->assertSame(['data_source' => 'b.json', 'data_format' => 'json', 'mode' => 'sequential'], self::dataConfig($array));

        $scenario->data(Csv::file('c.csv'));
        $this->assertSame(
            ['data_source' => 'c.csv', 'data_format' => 'csv', 'has_header' => true, 'mode' => 'sequential'],
            self::dataConfig($test->toArray())
        );
    }

    public function testTheRunPayloadResolvesARelativePath(): void
    {
        $file = $this->tempDir() . '/users.json';
        file_put_contents($file, '[{"email":"a@example.com"}]');
        $this->tempPaths[] = $file;
        $cwd = getcwd();
        $this->assertIsString($cwd);
        $test = VoltTest::create('T');
        $test->scenario('Buyer')->data(Data::json('./users.json', mode: Data::RANDOM))->step('Home')->get('https://example.com/');
        $processManager = $this->withProcessManager($test);
        chdir(dirname($file));

        try {
            $test->run();
        } finally {
            chdir($cwd);
        }

        $payload = json_decode($processManager->getWrittenInput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);
        $this->assertSame('2.0', $payload['schema_version']);
        $this->assertSame(
            ['data_source' => realpath($file), 'data_format' => 'json', 'mode' => 'random'],
            self::dataConfig($payload)
        );
    }

    public function testAMissingFileIsRefusedBeforeTheRunNamingTheScenario(): void
    {
        foreach (['no/such/users.json', $this->tempDir()] as $path) {
            $test = VoltTest::create('T');
            $test->scenario('Buyer')->data(Data::json($path))->step('Home')->get('https://example.com/');
            $processManager = $this->withProcessManager($test);

            try {
                $test->run();
                $this->fail('the test ran');
            } catch (ConfigException $e) {
                $this->assertSame("scenario 'Buyer': data_config.data_source file not found: '{$path}'", $e->getMessage());
            }
            $this->assertSame('', $processManager->getWrittenInput());
        }
    }

    private function withProcessManager(VoltTest $test): TestableProcessManager
    {
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        return $processManager;
    }

    /**
     * The first scenario's data_config.
     *
     * @param array<array-key, mixed> $definition
     */
    private static function dataConfig(array $definition): mixed
    {
        self::assertIsArray($definition['scenarios']);
        self::assertIsArray($definition['scenarios'][0]);

        return $definition['scenarios'][0]['data_config'] ?? null;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/vt-json-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->tempPaths[] = $dir;

        return $dir;
    }
}
