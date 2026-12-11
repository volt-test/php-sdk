<?php

namespace Tests\Units\Data;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Data\Csv;
use VoltTest\Exceptions\ConfigException;

class CsvTest extends TestCase
{
    /** @var list<string> */
    private array $tempPaths = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->tempPaths) as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        parent::tearDown();
    }

    public function testModeConstants(): void
    {
        $this->assertSame('sequential', Csv::SEQUENTIAL);
        $this->assertSame('random', Csv::RANDOM);
        $this->assertSame('unique', Csv::UNIQUE);
    }

    public function testDefaultsAreSequentialWithHeader(): void
    {
        $this->assertSame(
            ['data_source' => 'users.csv', 'data_format' => 'csv', 'has_header' => true, 'mode' => 'sequential'],
            Csv::file('users.csv')->toArray()
        );
    }

    #[DataProvider('modes')]
    public function testEveryModeIsWritten(string $mode): void
    {
        $this->assertSame($mode, Csv::file('users.csv', mode: $mode)->toArray()['mode']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function modes(): array
    {
        return ['sequential' => [Csv::SEQUENTIAL], 'random' => [Csv::RANDOM], 'unique' => [Csv::UNIQUE]];
    }

    public function testHeaderFalseIsWritten(): void
    {
        $this->assertFalse(Csv::file('users.csv', header: false)->toArray()['has_header']);
    }

    public function testToArrayKeepsThePathAsGivenWithoutTouchingTheFilesystem(): void
    {
        $this->assertSame('./missing/../users.csv', Csv::file('./missing/../users.csv')->toArray()['data_source']);
    }

    public function testClassShape(): void
    {
        $class = new \ReflectionClass(Csv::class);
        $this->assertTrue($class->isFinal());
        $this->assertTrue($class->isReadOnly());
        $constructor = $class->getConstructor();
        $this->assertNotNull($constructor);
        $this->assertTrue($constructor->isPrivate());
    }

    #[DataProvider('blankPaths')]
    public function testFileRefusesBlankPath(string $path): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('data_config.data_source');

        Csv::file($path);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blankPaths(): array
    {
        return ['empty' => [''], 'spaces' => ['  '], 'tab' => ["\t"]];
    }

    #[DataProvider('badModes')]
    public function testFileRefusesUnknownMode(string $mode): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("data_config.mode must be 'sequential', 'random' or 'unique', got '{$mode}'");

        Csv::file('users.csv', mode: $mode);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function badModes(): array
    {
        return ['unknown' => ['shuffle'], 'upper case' => ['UNIQUE'], 'empty' => ['']];
    }

    public function testRunArrayResolvesTheRealPath(): void
    {
        $dir = $this->tempDir();
        file_put_contents($dir . '/users.csv', "email\na@example.com\n");
        $this->tempPaths[] = $dir . '/users.csv';

        $array = Csv::file($dir . '/./users.csv', mode: Csv::RANDOM, header: false)->toRunArray('Buyer');

        $this->assertSame(
            ['data_source' => realpath($dir . '/users.csv'), 'data_format' => 'csv', 'has_header' => false, 'mode' => 'random'],
            $array
        );
    }

    public function testRunArrayRefusesAMissingFile(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("scenario 'Buyer': data_config.data_source file not found: 'no/such/users.csv'");

        Csv::file('no/such/users.csv')->toRunArray('Buyer');
    }

    public function testRunArrayRefusesADirectory(): void
    {
        $dir = $this->tempDir();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('data_config.data_source file not found');

        Csv::file($dir)->toRunArray('Buyer');
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/vt-csv-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->tempPaths[] = $dir;

        return $dir;
    }
}
