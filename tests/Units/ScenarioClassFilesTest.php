<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tests\Scenarios\Child\ChildShopperScenario;
use Tests\Scenarios\SecretBuilds;
use Tests\Scenarios\Shared\UploadsAFile;
use Tests\Scenarios\ShopperScenario;
use Tests\Scenarios\SubscriberScenario;
use Tests\Scenarios\UploadScenario;
use Tests\Support\ChecksTraces;
use Tests\Support\TestableProcessManager;
use VoltTest\Cloud\CloudClient;
use VoltTest\Data\Csv;
use VoltTest\Data\Data;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\File;
use VoltTest\FileCheck;
use VoltTest\Scenario;
use VoltTest\ScenarioBuilder;
use VoltTest\ScenarioConfig;
use VoltTest\Steps;
use VoltTest\StepsOrigin;
use VoltTest\VoltTest;

/**
 * Where run() and cloud() look for data files and multipart files: next to the class for a scenario
 * class, in the current directory for an inline scenario and a test read by fromJson(). Every test
 * starts in a new, empty directory.
 */
class ScenarioClassFilesTest extends TestCase
{
    use ChecksTraces;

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
        // Not when it is already there: open_basedir can forbid even that.
        if (getcwd() !== $this->cwd) {
            chdir($this->cwd);
        }
        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::CURRENT_AS_PATHNAME),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($entries as $path) {
            $this->assertIsString($path);
            is_dir($path) ? rmdir($path) : unlink($path);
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

    // --- upload files of scenario classes ---

    public function testALocalRunGetsTheAbsoluteUploadPath(): void
    {
        $test = self::test()->scenarios([UploadScenario::class, new class ('../Scenarios/avatar.txt') extends UploadScenario {
            public function configure(ScenarioConfig $c): void
            {
                $c->name('Dots');
            }
        }]);
        $test->run();

        $files = self::uploads(self::processManager($test)->getWrittenInput());

        $path = self::folder() . '/avatar.txt';
        $dots = self::folder('Units') . '/../Scenarios/avatar.txt';
        $this->assertFileExists($path);
        $this->assertFileExists($dots);
        // The path is all that changes in a file.
        $this->assertSame([
            'Upload, Send' => ['doc' => ['path' => $path]],
            'Upload, Send in group' => [1 => ['path' => $path, 'filename' => 'copy.txt', 'content_type' => 'text/plain']],
            'Dots, Send' => ['doc' => ['path' => $dots]],
            'Dots, Send in group' => [1 => ['path' => $dots, 'filename' => 'copy.txt', 'content_type' => 'text/plain']],
        ], $files);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function currentDirectories(): array
    {
        $rows = [
            'the project' => ['.', 'avatar.txt', 'tests/Scenarios/avatar.txt'],
            'a folder in between' => ['tests', 'avatar.txt', 'Scenarios/avatar.txt'],
            'the folder of the class' => ['tests/Scenarios', 'avatar.txt', 'avatar.txt'],
            'the project, and a file in a folder' => ['.', 'Child/users.csv', 'tests/Scenarios/Child/users.csv'],
            'the project, and dots in the path' => ['.', '../Scenarios/./avatar.txt', 'tests/Scenarios/../Scenarios/./avatar.txt'],
            'the folder of the class, and dots in the path' => ['tests/Scenarios', '../Scenarios/avatar.txt', '../Scenarios/avatar.txt'],
        ];
        if (PHP_OS_FAMILY === 'Windows') {
            $rows['the project, and a backslash in the path'] = ['.', 'Child\users.csv', 'tests/Scenarios/Child/users.csv'];
        }

        return $rows;
    }

    #[DataProvider('currentDirectories')]
    public function testACloudTestHoldsThePathFromTheCurrentDirectory(string $current, string $path, string $stored): void
    {
        $this->assertTrue(chdir(self::project() . '/' . $current));

        $definition = self::cloudDefinition(self::test()->scenarios([new UploadScenario($path)]));

        $this->assertSame([
            'Upload, Send' => ['doc' => ['path' => $stored]],
            'Upload, Send in group' => [1 => ['path' => $stored, 'filename' => 'copy.txt', 'content_type' => 'text/plain']],
        ], self::uploads($definition));
        $this->assertStringNotContainsString(self::asJson(self::project()), $definition);
    }

    public function testFolderNamesAreStoredAsTheyAre(): void
    {
        $this->assertTrue(mkdir('Scénarios/0', recursive: true));
        $scenario = $this->generated('Scénarios/0');

        $this->assertSame('Scénarios/0/avatar.txt', self::uploadPath(self::cloudDefinition(self::test()->scenarios([$scenario]))));
        $this->assertTrue(chdir('Scénarios'));
        $this->assertSame('0/avatar.txt', self::uploadPath(self::cloudDefinition(self::test()->scenarios([$scenario]))));
    }

    public function testAParentOrATraitDoesNotChangeTheFolderOfUploads(): void
    {
        $this->assertTrue(chdir(self::project()));
        // This file stands in for the upload: the folders of the parent class and of the trait don't have it.
        $file = basename(__FILE__);
        $test = self::test()->scenarios([
            new class ($file) extends UploadScenario {
                public function configure(ScenarioConfig $c): void
                {
                    $c->name('Child');
                }
            },
            new class ($file) extends Scenario {
                use UploadsAFile;

                public function configure(ScenarioConfig $c): void
                {
                    $c->name('Trait');
                }
            },
        ]);

        foreach (['run' => self::folder('Units') . '/' . $file, 'cloud' => 'tests/Units/' . $file] as $run => $path) {
            $definition = self::runs()[$run][0]($test);

            $this->assertSame($path, self::uploadPath($definition, 'Child, Send'));
            $this->assertSame($path, self::uploadPath($definition, 'Trait, Send'));
        }
    }

    public function testAClassOutsideTheCurrentDirectoryIsRefusedForCloud(): void
    {
        $test = self::test()->scenarios([UploadScenario::class]);

        // Elsewhere, beside the class and below it.
        foreach ([$this->dir, self::folder('Units'), self::folder('Scenarios/Child')] as $current) {
            $this->assertTrue(chdir($current));

            $this->assertSame(self::outside('Upload', self::folder(), $current), self::refusal(static fn () => self::cloudDefinition($test)));
        }
        $absolute = self::fixture('avatar.txt');
        $this->assertSame($absolute, self::uploadPath(self::cloudDefinition(self::test()->scenarios([new UploadScenario($absolute)]))));
        $this->assertTrue($test->run()->passed());
    }

    public function testACloudTestFromTheRootFolderIsRefused(): void
    {
        $root = self::root();
        $this->assertTrue(chdir($root));
        $test = self::test()->scenarios([UploadScenario::class]);

        $this->assertSame(
            "scenario 'Upload', step 'Send': PHP runs in the root folder '{$root}', so the stored cloud test would hold the whole path "
                . "of multipart file 'doc' on this machine; start PHP in your project's folder, or call chdir() first",
            self::refusal(static fn () => self::cloudDefinition($test))
        );
        $this->assertTrue($test->run()->passed());
        // A class in the root folder itself: its path shows no folder.
        $path = str_replace('\\', '/', substr(self::fixture('avatar.txt'), strlen($root)));
        $this->assertSame($path, FileCheck::runPath('Up', 'Send', 'doc', $path, $root, forCloud: true));
    }

    // Alone, like the next one: open_basedir can't be widened again.
    #[RunInSeparateProcess]
    public function testAFolderThatCannotBeReadIsNotAMatch(): void
    {
        $test = self::test()->scenarios([UploadScenario::class]);
        // Hides the folders above the project.
        $message = $this->withOpenBasedir([self::project()], static fn () => self::refusal(static fn () => self::cloudDefinition($test)));

        $this->assertSame(self::outside('Upload', self::folder(), $this->dir), $message);
    }

    #[RunInSeparateProcess]
    public function testACurrentDirectoryThatCannotBeReadIsMatchedAsText(): void
    {
        $test = self::test()->scenarios([UploadScenario::class]);
        $project = self::project();
        $this->assertTrue(chdir($project));
        $definition = $this->withOpenBasedir(
            [$project . '/src', $project . '/tests', $project . '/vendor'],
            static fn () => self::cloudDefinition($test)
        );

        $this->assertFalse(@stat($project));
        $this->assertSame('tests/Scenarios/avatar.txt', self::uploadPath($definition));
    }

    public function testAClassInAnArchiveIsRefused(): void
    {
        // In another process, because the archive can only be written with phar.readonly off, and on
        // Windows only be deleted once PHP has closed it.
        $process = new Process([
            PHP_BINARY, '-d', 'phar.readonly=0', self::project() . '/tests/fixtures/phar-upload.php',
            self::project() . '/vendor/autoload.php', $this->dir . '/app.phar',
        ]);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getOutput() . $process->getErrorOutput());
        $printed = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($printed);
        $folder = $printed['folder'] ?? null;
        $this->assertIsString($folder);
        $this->assertStringStartsWith('phar://', $folder);
        $message = ConfigException::class . ": scenario 'Up', step 'Send': multipart file 'doc' ('avatar.txt') can't be read from '{$folder}', "
            . 'the folder of its class, because the engine only reads files on disk; pass the absolute path of one';
        $this->assertSame(['folder' => $folder, 'file_exists' => true, 'run' => $message, 'cloud' => $message], $printed);
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testAMissingUploadNamesTheClassFolder(\Closure $start): void
    {
        // In the current directory, where a class doesn't look.
        file_put_contents('gone.txt', 'x');
        $absolute = $this->dir . '/missing.txt';
        $inFolder = "; a relative path in a class is read from the folder of its file, '%s'";
        $refused = [
            "not found: 'gone.txt'" . sprintf($inFolder, self::folder()) => new UploadScenario('gone.txt'),
            "is not a regular file: './Child'" . sprintf($inFolder, self::folder()) => new UploadScenario('./Child'),
            "not found: '{$absolute}'" => new UploadScenario($absolute),
        ];
        // Windows has no unreadable mode, and root reads every file.
        if (PHP_OS_FAMILY !== 'Windows' && mkdir('Load') && ! is_writable('/')) {
            $refused["is not readable: 'avatar.txt'" . sprintf($inFolder, $this->dir . '/Load')] = $this->generated('Load');
            $this->assertTrue(chmod('Load/avatar.txt', 0));
        }

        foreach ($refused as $problem => $scenario) {
            $test = self::test()->scenarios([$scenario]);

            $this->assertSame("scenario 'Upload', step 'Send': multipart file 'doc' {$problem}", self::refusal(static fn () => $start($test)));
            $this->assertFalse(self::processManager($test)->wasProcessStarted());
        }
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testInlineAndAbsoluteUploadPathsStayAsTyped(\Closure $start): void
    {
        $this->assertTrue(mkdir('Load'));
        $class = $this->generated('Load');
        file_put_contents('avatar.txt', 'inline');
        $file = File::path('./avatar.txt', filename: 'a.txt');
        $absolute = self::fixture('avatar.txt');
        $upload = static fn (Steps $s) => $s->step('Send')->post('/multipart')->multipart(files: ['doc' => $file]);

        $test = self::test();
        $test->scenario('Before')->steps($upload);
        $test->scenarios([$class]);
        $test->scenario('After')->steps(static fn (Steps $s) => $s->repeat('Group', 'true', 2, $upload));
        $test->scenario('Absolute')->step('Send')->post('/multipart')->multipart(files: ['doc' => $absolute]);
        $test->scenarios([
            new class ($absolute) extends UploadScenario {
                public function configure(ScenarioConfig $c): void
                {
                    $c->name('Absolute in a class');
                }
            },
            // Its class has no file, so it has no folder either.
            self::evaluated(UploadScenario::class),
        ]);

        $definition = $start($test);

        foreach (['Before' => './avatar.txt', 'After' => './avatar.txt', 'Absolute' => $absolute, 'Absolute in a class' => $absolute, 'Evaluated' => 'avatar.txt'] as $scenario => $path) {
            $this->assertSame($path, self::uploadPath($definition, $scenario . ', Send'), $scenario);
        }
        $this->assertContains(self::uploadPath($definition), ['Load/avatar.txt', $this->dir . DIRECTORY_SEPARATOR . 'Load/avatar.txt']);
    }

    /**
     * @param \Closure(VoltTest): string $start
     */
    #[DataProvider('runs')]
    public function testToJsonKeepsTheUploadPathAsWritten(\Closure $start): void
    {
        $this->assertTrue(chdir(self::project()));
        $test = self::test()->scenarios([new UploadScenario('./avatar.txt')]);
        $array = $test->toArray();
        $json = $test->toJson();
        $written = [
            'Upload, Send' => ['doc' => ['path' => './avatar.txt']],
            'Upload, Send in group' => [1 => ['path' => './avatar.txt', 'filename' => 'copy.txt', 'content_type' => 'text/plain']],
        ];
        $this->assertSame($written, self::uploads($json));

        $definition = $start($test);

        $this->assertNotSame($written, self::uploads($definition));
        $this->assertEquals($array, $test->toArray());
        $this->assertSame($json, $test->toJson());
        $this->assertSame($definition, $start($test));
    }

    /**
     * Each makes a scenario whose step group was refused, with the folder of the step added next and
     * the path that step gets.
     *
     * @return array<string, array{\Closure(): ScenarioBuilder, string|null, string}>
     */
    public static function refusedGroups(): array
    {
        $refuse = static function (?string $folder): ScenarioBuilder {
            $builder = new ScenarioBuilder('S');

            try {
                (new Steps($builder, origin: new StepsOrigin($folder)))->repeat('Group', 'true', 2, static function (Steps $group): void {
                    $group->step('Send')->post('https://example.com/')->multipart(files: ['doc' => 'avatar.txt']);

                    throw new \DomainException('refused');
                });
            } catch (\DomainException) {
                return $builder;
            }
            self::fail('The group was not refused');
        };

        return [
            'then an inline step' => [static fn () => $refuse(self::folder()), null, 'avatar.txt'],
            'then a step of a class' => [static fn () => $refuse(null), self::folder(), self::folder() . '/avatar.txt'],
        ];
    }

    /**
     * @param \Closure(): ScenarioBuilder $refused
     */
    #[DataProvider('refusedGroups')]
    public function testARefusedGroupLeavesNoFolderBehind(\Closure $refused, ?string $folder, string $path): void
    {
        file_put_contents('avatar.txt', 'inline');
        $builder = $refused();

        (new Steps($builder, origin: new StepsOrigin($folder)))->step('Send')->post('https://example.com/')->multipart(files: ['doc' => 'avatar.txt']);

        $this->assertSame($path, self::uploadPath(json_encode(['schema_version' => '2.0', 'scenarios' => [$builder->toRunArray()]], JSON_THROW_ON_ERROR), 'S, Send'));
    }

    /**
     * @return array<string, array{string, string, \Closure(VoltTest): mixed, string}>
     */
    public static function refusedUploads(): array
    {
        $run = static fn (VoltTest $test) => $test->run();
        $cloud = static fn (VoltTest $test) => $test->cloud(apiKey: 'vt_test');
        // As if the class of the second scenario was in an archive.
        $inArchive = static function (VoltTest $test) use ($run): void {
            $scenarios = (new \ReflectionProperty(VoltTest::class, 'scenarios'))->getValue($test);
            self::assertIsArray($scenarios);
            self::assertInstanceOf(ScenarioBuilder::class, $scenarios[1] ?? null);
            (new \ReflectionProperty(ScenarioBuilder::class, 'stepNames'))->setValue($scenarios[1], ['Login' => null, 'Send' => 'phar:///app.phar/tests']);
            $run($test);
        };
        // This file stands in for the upload.
        $file = basename(__FILE__);

        return [
            'missing, run' => ['.', 'gone.txt', $run, 'not found'],
            'missing, cloud' => ['.', 'gone.txt', $cloud, 'not found'],
            'outside the current directory' => ['.', $file, $cloud, 'which is not in or below the current directory'],
            'PHP runs in the root folder' => [self::root(), $file, $cloud, 'PHP runs in the root folder'],
            'in an archive' => ['.', $file, $inArchive, "can't be read from 'phar:///app.phar/tests'"],
        ];
    }

    /**
     * @param \Closure(VoltTest): mixed $start
     */
    #[DataProvider('refusedUploads')]
    public function testAMissingUploadShowsNoHeaderInTheTrace(string $current, string $path, \Closure $start, string $message): void
    {
        $this->assertTrue(chdir($current));
        $secrets = static fn (string $name, string $path): Scenario => new class ($name, $path) extends Scenario {
            public function __construct(private readonly string $name, private readonly string $path)
            {
            }

            public function configure(ScenarioConfig $c): void
            {
                $c->name($this->name)->cookies(['session' => SecretBuilds::SECRET])->vars(['token' => SecretBuilds::SECRET]);
            }

            public function steps(Steps $s): void
            {
                $s->step('Login')->post('/login')->header('X-Token', SecretBuilds::SECRET)->json(['password' => SecretBuilds::SECRET]);
                $s->step('Send')->post('/multipart')->header('X-Token', SecretBuilds::SECRET)
                    ->multipart(fields: ['token' => SecretBuilds::SECRET], files: ['doc' => $this->path]);
            }
        };
        // The first one is already in the definition when the second one is refused.
        $test = self::test()->vars(['token' => SecretBuilds::SECRET])
            ->scenarios([$secrets('First', self::fixture('avatar.txt')), $secrets('Second', $path)]);

        $thrown = $this->assertThrowsWithoutShowing(SecretBuilds::SECRET, static fn () => $start($test));

        $this->assertInstanceOf(ConfigException::class, $thrown);
        $this->assertStringStartsWith("scenario 'Second', step 'Send': ", $thrown->getMessage());
        $this->assertStringContainsString($message, $thrown->getMessage());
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
     *
     * @param class-string<Scenario> $parent
     */
    private static function evaluated(string $parent = ShopperScenario::class): Scenario
    {
        $scenario = eval('return new class extends \\' . $parent . ' {
            public function configure(\VoltTest\ScenarioConfig $c): void
            {
                parent::configure($c->name("Evaluated"));
            }
        };');
        self::assertInstanceOf(Scenario::class, $scenario);

        return $scenario;
    }

    /**
     * An UploadScenario named 'Upload' whose class file is in $folder of the current directory, with
     * the file it uploads.
     */
    private function generated(string $folder): Scenario
    {
        file_put_contents($folder . '/avatar.txt', 'generated');
        file_put_contents($folder . '/scenario.php', '<?php return new class extends \\' . UploadScenario::class . ' {
            public function configure(\VoltTest\ScenarioConfig $c): void
            {
                $c->name("Upload");
            }
        };');
        $scenario = require $this->dir . '/' . $folder . '/scenario.php';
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

    private static function project(): string
    {
        $path = realpath(dirname(__DIR__, 2));
        self::assertIsString($path);

        return $path;
    }

    /**
     * Calls $call when PHP can only read these folders and the temporary one, which holds for the
     * rest of the process.
     *
     * @param list<string> $folders
     * @param \Closure(): string $call
     */
    private function withOpenBasedir(array $folders, \Closure $call): string
    {
        $this->assertNotFalse(ini_set('open_basedir', implode(PATH_SEPARATOR, [...$folders, sys_get_temp_dir(), dirname($this->dir)])));
        // PHPUnit switches warnings off. Once on, PHP prints them, and that fails a test in its own process.
        $previous = error_reporting(E_ALL);

        try {
            return $call();
        } finally {
            error_reporting($previous);
        }
    }

    /**
     * The top folder of the drive or file system the tests are on.
     */
    private static function root(): string
    {
        for ($root = __DIR__; dirname($root) !== $root; $root = dirname($root));

        return $root;
    }

    /**
     * The real path of a folder in tests.
     */
    private static function folder(string $folder = 'Scenarios'): string
    {
        $path = realpath(self::project() . '/tests/' . $folder);
        self::assertIsString($path);

        return $path;
    }

    /**
     * $value as it is written in a definition, without the quotes.
     */
    private static function asJson(string $value): string
    {
        return trim(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"');
    }

    private static function cloudDefinition(VoltTest $test): string
    {
        return self::runs()['cloud'][0]($test);
    }

    /**
     * What cloud() says about the upload of $scenario when its class is not below $current.
     */
    private static function outside(string $scenario, string $folder, string $current): string
    {
        return "scenario '{$scenario}', step 'Send': multipart file 'doc' ('avatar.txt') is in '{$folder}', which is not in or below the current "
            . "directory '{$current}'. cloud() stores the path from there to the file, so start PHP in your project's folder, or call chdir() first; "
            . 'an absolute path also works, and is stored in the test as written';
    }

    /**
     * The multipart files of each step in $definition that has some, by 'scenario, step'.
     *
     * @return array<string, mixed>
     */
    private static function uploads(string $definition): array
    {
        $decoded = json_decode($definition, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertSame('2.0', $decoded['schema_version'] ?? null);
        self::assertIsArray($decoded['scenarios'] ?? null);
        $files = [];
        foreach ($decoded['scenarios'] as $scenario) {
            self::assertIsArray($scenario);
            self::assertIsString($scenario['name'] ?? null);
            self::assertIsArray($scenario['steps'] ?? null);
            foreach ($scenario['steps'] as $entry) {
                self::assertIsArray($entry);
                $steps = $entry['steps'] ?? [$entry];
                self::assertIsArray($steps);
                foreach ($steps as $step) {
                    self::assertIsArray($step);
                    self::assertIsString($step['name'] ?? null);
                    self::assertIsArray($step['request'] ?? null);
                    if (isset($step['request']['files'])) {
                        $files[$scenario['name'] . ', ' . $step['name']] = $step['request']['files'];
                    }
                }
            }
        }

        return $files;
    }

    /**
     * The path of the file 'doc' of one step, given as 'scenario, step'.
     */
    private static function uploadPath(string $definition, string $step = 'Upload, Send'): string
    {
        $files = self::uploads($definition)[$step] ?? null;
        self::assertIsArray($files, $step);
        self::assertIsArray($files['doc'] ?? null);
        self::assertIsString($files['doc']['path'] ?? null);

        return $files['doc']['path'];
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
