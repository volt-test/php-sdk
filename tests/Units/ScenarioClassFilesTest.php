<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Scenarios\Child\ChildShopperScenario;
use Tests\Scenarios\ShopperScenario;
use Tests\Scenarios\SubscriberScenario;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudClient;
use VoltTest\Data\Csv;
use VoltTest\Data\Data;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\Scenario;
use VoltTest\ScenarioConfig;
use VoltTest\VoltTest;

/**
 * Where run() and cloud() look for data files: next to the class for a scenario class, in the current
 * directory for an inline scenario and a test read by fromJson(). Every test starts in a new, empty
 * directory.
 */
class ScenarioClassFilesTest extends TestCase
{
    private string $cwd;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cwd = (string) getcwd();
        $dir = sys_get_temp_dir() . '/volt-test-class-files-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir));
        $this->dir = (string) realpath($dir);
        $this->assertTrue(chdir($this->dir));
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        ErrorHandler::unregister();
        parent::tearDown();
    }

    /**
     * Each starts the test and returns the definition the engine gets.
     *
     * @return array<string, array{\Closure(VoltTest): string}>
     */
    public static function runs(): array
    {
        return [
            'run' => [static function (VoltTest $test): string {
                $test->run();

                return self::processManager($test)->getWrittenInput();
            }],
            'cloud' => [static function (VoltTest $test): string {
                $held = (new \ReflectionProperty(CloudClient::class, 'definition'))->getValue($test->cloud(apiKey: 'vt_test'));
                self::assertInstanceOf(\SensitiveParameterValue::class, $held);
                $definition = $held->getValue();
                self::assertIsString($definition);

                return $definition;
            }],
        ];
    }

    // --- scenario classes ---

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAnInheritedClassUsesItsOwnFolder(\Closure $start): void
    {
        $test = self::test()->scenarios([ShopperScenario::class, ChildShopperScenario::class]);

        $this->assertSame(
            ['Shopper' => self::fixture('users.csv'), 'ChildShopper' => self::fixture('Child/users.csv')],
            self::dataSources($start($test))
        );
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testATraitDoesNotChangeTheFolder(\Closure $start): void
    {
        $test = self::test()->scenarios([SubscriberScenario::class]);

        $this->assertSame(['Subscriber' => self::fixture('users.csv')], self::dataSources($start($test)));
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAnAnonymousClassUsesTheFolderOfItsFile(\Closure $start): void
    {
        // This file stands in for the data: its folder has it, and the parent class's folder doesn't.
        $test = self::test()->scenarios([new class (Csv::file(basename(__FILE__))) extends ShopperScenario {
            public function configure(ScenarioConfig $c): void
            {
                parent::configure($c->name('Anonymous'));
            }
        }]);

        $this->assertSame(['Anonymous' => realpath(__FILE__)], self::dataSources($start($test)));
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testACsvObjectMadeElsewhereFollowsTheClass(\Closure $start): void
    {
        $csv = Csv::file('./users.csv');
        $test = self::test()->scenarios([new ShopperScenario($csv), new ChildShopperScenario($csv)]);

        $this->assertSame(
            ['Shopper' => self::fixture('users.csv'), 'ChildShopper' => self::fixture('Child/users.csv')],
            self::dataSources($start($test))
        );

        $json = self::test()->scenarios([new ShopperScenario(Data::json('users.json'))]);
        $this->assertSame(['Shopper' => self::fixture('users.json')], self::dataSources($start($json)));
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAnAbsolutePathIsUntouched(\Closure $start): void
    {
        $path = self::fixture('Child/users.csv');
        $test = self::test()->scenarios([new ShopperScenario(Csv::file($path))]);

        $this->assertSame(['Shopper' => $path], self::dataSources($start($test)));
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAClassWithoutAFileUsesTheCurrentDirectory(\Closure $start): void
    {
        $test = self::test()->scenarios([self::evaluated()]);

        $this->assertSame(
            "scenario 'Evaluated': data_config.data_source file not found: 'users.csv'",
            self::refusal(static fn () => $start($test))
        );
        file_put_contents('users.csv', "email\na@example.com\n");
        $this->assertSame(['Evaluated' => $this->dir . DIRECTORY_SEPARATOR . 'users.csv'], self::dataSources($start($test)));
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testToJsonKeepsThePathAsWritten(\Closure $start): void
    {
        $test = self::test()->scenarios([ShopperScenario::class, new ChildShopperScenario(Csv::file('./users.csv'))]);
        $array = $test->toArray();
        $json = $test->toJson();
        $this->assertSame(['Shopper' => 'users.csv', 'ChildShopper' => './users.csv'], self::dataSources($json));

        $start($test);

        $this->assertSame($array, $test->toArray());
        $this->assertSame($json, $test->toJson());
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAMissingDataFileNamesTheClassFolder(\Closure $start): void
    {
        // In the current directory, where a class doesn't look.
        file_put_contents('gone.csv', "email\na@example.com\n");
        $absolute = $this->dir . '/missing.csv';
        $notFound = "scenario '%s': data_config.data_source file not found: '%s'";
        $inFolder = $notFound . "; a relative path in a class is read from the folder of its file, '%s'";

        foreach ([
            sprintf($inFolder, 'Shopper', 'gone.csv', dirname(self::fixture('users.csv'))) => new ShopperScenario(Csv::file('gone.csv')),
            sprintf($inFolder, 'Shopper', './gone.json', dirname(self::fixture('users.csv'))) => new ShopperScenario(Data::json('./gone.json')),
            sprintf($inFolder, 'ChildShopper', 'gone.csv', dirname(self::fixture('Child/users.csv'))) => new ChildShopperScenario(Csv::file('gone.csv')),
            sprintf($notFound, 'Shopper', $absolute) => new ShopperScenario(Csv::file($absolute)),
        ] as $message => $scenario) {
            $test = self::test()->scenarios([$scenario]);

            $this->assertSame($message, self::refusal(static fn () => $start($test)));
            $this->assertFalse(self::processManager($test)->wasProcessStarted());
        }
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAPathWithANulByteIsRefused(\Closure $start): void
    {
        file_put_contents('users.csv', "email\na@example.com\n");
        $notFound = "scenario '%s': data_config.data_source file not found: '%s'";
        $inFolder = "; a relative path in a class is read from the folder of its file, '" . dirname(self::fixture('users.csv')) . "'";

        foreach ([Csv::file("users.csv\0.txt"), Data::json("users.csv\0.txt")] as $data) {
            $inline = self::test();
            $inline->scenario('Inline')->data($data)->step('Home')->get('/');
            $class = self::test()->scenarios([new ShopperScenario($data)]);

            $this->assertSame(sprintf($notFound, 'Inline', 'users.csv\0.txt'), self::refusal(static fn () => $start($inline)));
            $this->assertSame(sprintf($notFound, 'Shopper', 'users.csv\0.txt') . $inFolder, self::refusal(static fn () => $start($class)));
        }
        $absolute = self::test()->scenarios([new ShopperScenario(Csv::file("/users.csv\0"))]);
        $this->assertSame(sprintf($notFound, 'Shopper', '/users.csv\0'), self::refusal(static fn () => $start($absolute)));
        $imported = self::imported(['data_source' => "users.csv\0.txt", 'data_format' => 'csv']);
        $this->assertSame(
            sprintf($notFound, 'Buyer', 'users.csv\0.txt') . '; a relative path is read from the current directory',
            self::refusal(static fn () => $start($imported))
        );
    }

    // --- inline scenarios ---

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAnInlineScenarioStillReadsFromTheCurrentDirectory(\Closure $start): void
    {
        $csv = Csv::file('users.csv');
        $test = self::test();
        $test->scenario('Before')->data($csv)->step('Home')->get('/');
        $test->scenarios([new ShopperScenario($csv)]);
        $test->scenario('After')->data($csv)->step('Home')->get('/');

        $this->assertSame(
            "scenario 'Before': data_config.data_source file not found: 'users.csv'",
            self::refusal(static fn () => $start($test))
        );
        file_put_contents('users.csv', "email\na@example.com\n");
        $here = $this->dir . DIRECTORY_SEPARATOR . 'users.csv';
        $this->assertSame(
            ['Before' => $here, 'Shopper' => self::fixture('users.csv'), 'After' => $here],
            self::dataSources($start($test))
        );
    }

    // --- fromJson() ---

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAnImportedTestWithAMissingDataFileIsRefused(\Closure $start): void
    {
        $notFound = "scenario 'Buyer': data_config.data_source file not found: '%s'";
        $relative = '; a relative path is read from the current directory';
        $absolute = $this->dir . '/users.csv';

        foreach ([
            sprintf($notFound, 'users.csv') . $relative => ['data_source' => 'users.csv', 'data_format' => 'csv'],
            sprintf($notFound, './users.json') . $relative => ['data_source' => './users.json', 'data_format' => 'json'],
            sprintf($notFound, $absolute) => ['data_source' => $absolute, 'data_format' => 'csv'],
            // Dots in a name are not a '..' or '.' folder.
            sprintf($notFound, '..data/users..csv') . $relative => ['data_source' => '..data/users..csv', 'data_format' => 'csv'],
            sprintf($notFound, 'data/users.') . $relative => ['data_source' => 'data/users.', 'data_format' => 'csv'],
            sprintf($notFound, 'data/.hidden.csv') . $relative => ['data_source' => 'data/.hidden.csv', 'data_format' => 'csv'],
            // The engine reads "" as no content, and never downloads data_download_url.
            sprintf($notFound, 'empty.csv') . $relative => ['data_source' => 'empty.csv', 'data_content' => ''],
            sprintf($notFound, 'url.csv') . $relative => ['data_source' => 'url.csv', 'data_download_url' => 'https://example.com/url.csv'],
        ] as $message => $dataConfig) {
            // The file of the upload is missing too: the data file is reported first, as for an inline scenario.
            $test = self::imported($dataConfig, ['doc' => ['path' => 'gone.pdf']]);
            $before = $test->toJson();

            $this->assertSame($message, self::refusal(static fn () => $start($test)));
            $this->assertFalse(self::processManager($test)->wasProcessStarted());
            $this->assertSame(0, self::processManager($test)->engineVersionReads());
            $this->assertSame($before, $test->toJson());
        }
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAnImportedTestReadsItsDataFileFromTheCurrentDirectory(\Closure $start): void
    {
        file_put_contents('users.csv', "email\na@example.com\n");
        $test = self::imported(['data_source' => './users.csv', 'data_format' => 'csv']);

        $this->assertSame(['Buyer' => './users.csv'], self::dataSources($start($test)));
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAnImportedTestWithDataContentNeedsNoFile(\Closure $start): void
    {
        foreach (["email\na@example.com\n" => 'users.csv', ' ' => '/no/such/users.csv'] as $content => $source) {
            $dataConfig = ['data_source' => $source, 'data_format' => 'csv', 'data_content' => base64_encode($content)];

            $this->assertSame(['Buyer' => $dataConfig], self::dataConfigs($start(self::imported($dataConfig))));
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function dataLeftToTheEngine(): array
    {
        return [
            // The engine opens users.csv for the first two, and PHP finds no file.
            'a .. after a missing folder' => [['data_source' => 'nodir/../users.csv', 'data_format' => 'csv']],
            'a . at the end' => [['data_source' => 'users.csv/.', 'data_format' => 'csv']],
            'a .. with backslashes' => [['data_source' => 'nodir\..\users.csv', 'data_format' => 'csv']],
            'a . at the end, with a backslash' => [['data_source' => 'users.csv\.', 'data_format' => 'csv']],
            'a leading ..' => [['data_source' => '../users.csv', 'data_format' => 'csv']],
            'only ..' => [['data_source' => '..', 'data_format' => 'csv']],
            'a folder' => [['data_source' => '.', 'data_format' => 'csv']],
            'no data_source' => [['data_format' => 'csv']],
            'an empty data_source' => [['data_source' => '', 'data_format' => 'csv']],
            'a blank data_source' => [['data_source' => " \t", 'data_format' => 'csv']],
            'a number as the data_source' => [['data_source' => 5, 'data_format' => 'csv']],
            'a list as the data_source' => [['data_source' => ['users.csv'], 'data_format' => 'csv']],
            'a data_content that is not a string' => [['data_source' => 'users.csv', 'data_content' => 5]],
            'a data_config that is not an object' => ['users.csv'],
        ];
    }

    #[DataProvider('dataLeftToTheEngine')]
    public function testDataThatOnlyTheEngineCanJudgeIsLeftToIt(mixed $dataConfig): void
    {
        foreach (self::runs() as [$start]) {
            $this->assertSame(['Buyer' => $dataConfig], self::dataConfigs($start(self::imported($dataConfig))));
        }
    }

    // --- helpers ---

    private static function test(): VoltTest
    {
        return self::withFakeEngine(VoltTest::create('T')->target('https://shop.example.com'));
    }

    /**
     * A test read by fromJson(), with one scenario 'Buyer'.
     *
     * @param array<string, array<string, string>> $files the multipart files of its step
     */
    private static function imported(mixed $dataConfig, array $files = []): VoltTest
    {
        $request = ['method' => 'POST', 'url' => 'https://shop.example.com/buy'];
        if ($files !== []) {
            $request += ['body_type' => 'multipart', 'files' => $files];
        }

        return self::withFakeEngine(VoltTest::fromJson(json_encode([
            'schema_version' => '2.0',
            'name' => 'T',
            'virtual_users' => 1,
            'duration' => '1s',
            'scenarios' => [['name' => 'Buyer', 'data_config' => $dataConfig, 'steps' => [['name' => 'Buy', 'request' => $request]]]],
        ], JSON_THROW_ON_ERROR)));
    }

    /**
     * A scenario named 'Evaluated' whose class has no file.
     */
    private static function evaluated(): Scenario
    {
        $scenario = eval('return new class extends \Tests\Scenarios\ShopperScenario {
            public function configure(\VoltTest\ScenarioConfig $c): void
            {
                parent::configure($c->name("Evaluated"));
            }
        };');
        self::assertInstanceOf(Scenario::class, $scenario);

        return $scenario;
    }

    private static function withFakeEngine(VoltTest $test): VoltTest
    {
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, new TestableProcessManager());

        return $test;
    }

    private static function processManager(VoltTest $test): TestableProcessManager
    {
        $processManager = (new \ReflectionProperty(VoltTest::class, 'processManager'))->getValue($test);
        self::assertInstanceOf(TestableProcessManager::class, $processManager);

        return $processManager;
    }

    /**
     * The real path of a file in tests/Scenarios.
     */
    private static function fixture(string $file): string
    {
        $path = realpath(dirname(__DIR__) . '/Scenarios/' . $file);
        self::assertIsString($path);

        return $path;
    }

    /**
     * The data_config of each scenario in $definition, by name, in order.
     *
     * @return array<string, mixed>
     */
    private static function dataConfigs(string $definition): array
    {
        $decoded = json_decode($definition, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('2.0', $decoded['schema_version'] ?? null);
        self::assertIsArray($decoded['scenarios'] ?? null);
        $configs = [];
        foreach ($decoded['scenarios'] as $scenario) {
            self::assertIsArray($scenario);
            self::assertIsString($scenario['name'] ?? null);
            $configs[$scenario['name']] = $scenario['data_config'] ?? null;
        }

        return $configs;
    }

    /**
     * The data_source of each scenario in $definition, by name, in order.
     *
     * @return array<string, mixed>
     */
    private static function dataSources(string $definition): array
    {
        return array_map(static fn (mixed $config): mixed => is_array($config) ? $config['data_source'] ?? null : null, self::dataConfigs($definition));
    }

    /**
     * The message of the ConfigException $call throws.
     *
     * @param \Closure(): mixed $call
     */
    private static function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (ConfigException $e) {
            return $e->getMessage();
        }
        self::fail('Nothing was refused');
    }
}
