<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Paths;

class PathsTest extends TestCase
{
    /**
     * @return array<string, array{string, bool}>
     */
    public static function paths(): array
    {
        return [
            'Unix' => ['/data/users.csv', true],
            'Windows, backslash' => ['C:\data\users.csv', true],
            'Windows, slash' => ['c:/data/users.csv', true],
            'Windows, on the current drive' => ['\data\users.csv', true],
            'Windows share' => ['\\\\server\data\users.csv', true],
            'a name' => ['users.csv', false],
            'a dot' => ['./users.csv', false],
            'two dots' => ['../users.csv', false],
            'a folder' => ['data/users.csv', false],
            'a drive without a slash' => ['C:users.csv', false],
            'a scheme' => ['file://users.csv', false],
            'a line break before a drive' => ["\nC:/users.csv", false],
        ];
    }

    #[DataProvider('paths')]
    public function testOnlyARelativePathIsPutInTheFolder(string $path, bool $absolute): void
    {
        $this->assertSame($absolute, Paths::isAbsolute($path));
        $this->assertSame($absolute ? $path : '/project/tests/' . $path, Paths::in('/project/tests', $path));
        $this->assertSame($path, Paths::in(null, $path));
    }
}
