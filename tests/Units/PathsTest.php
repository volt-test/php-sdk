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

    /**
     * @return array<string, array{string, string, bool, bool}>
     */
    public static function folders(): array
    {
        return [
            'another case and slash, Windows' => ['C:\proj', 'c:/Proj', true, true],
            'another drive, Windows' => ['C:\proj', 'D:\proj', true, false],
            'the top of a drive, Windows' => ['C:\\', 'c:\\', true, true],
            'a last slash, Windows' => ['C:\proj\\', 'C:/proj', true, true],
            'another case' => ['/app', '/App', false, false],
            'a last slash' => ['/app/', '/app', false, true],
            'the root folder' => ['/', '/', false, true],
            'a longer name' => ['/app', '/app2', false, false],
            // Part of a folder name there.
            'a backslash' => ['/app\x', '/app/x', false, false],
        ];
    }

    #[DataProvider('folders')]
    public function testSameTextComparesFolders(string $a, string $b, bool $windows, bool $same): void
    {
        $this->assertSame($same, Paths::sameText($a, $b, $windows));
        $this->assertSame($same, Paths::sameText($b, $a, $windows));
    }

    /**
     * @return array<string, array{array{dev: int, ino: int}|false, array{dev: int, ino: int}|false, ?bool}>
     */
    public static function stats(): array
    {
        $folder = ['dev' => 1, 'ino' => 20];
        $noNumber = ['dev' => 1, 'ino' => 0];

        return [
            'the same folder' => [$folder, $folder, true],
            'the same number on another drive' => [$folder, ['dev' => 2, 'ino' => 20], false],
            'another number on the same drive' => [$folder, ['dev' => 1, 'ino' => 21], false],
            'no file numbers' => [$noNumber, $noNumber, null],
            'no file number for the first' => [$noNumber, $folder, null],
            'no file number for the second' => [$folder, $noNumber, null],
            'the first is unreadable' => [false, $folder, null],
            'the second is unreadable' => [$folder, false, null],
            'both are unreadable' => [false, false, null],
        ];
    }

    /**
     * @param array{dev: int, ino: int}|false $a
     * @param array{dev: int, ino: int}|false $b
     */
    #[DataProvider('stats')]
    public function testSameStatComparesFoldersOrCannotTell(array|false $a, array|false $b, ?bool $same): void
    {
        $this->assertSame($same, Paths::sameStat($a, $b));
    }

    /**
     * dirname() of most of these ends at '.', the current directory.
     *
     * @return array<string, array{string}>
     */
    public static function foldersThatAreNotOnThisDisk(): array
    {
        return [
            'an archive' => ['phar:///project/app.phar/tests'],
            'a stream' => ['vfs://root/tests'],
            'a relative folder' => ['tests/Units'],
            'the current directory' => ['.'],
            'another OS' => [PHP_OS_FAMILY === 'Windows' ? '\project\tests' : 'C:\project\tests'],
        ];
    }

    #[DataProvider('foldersThatAreNotOnThisDisk')]
    public function testAFolderThatIsNotOnThisDiskIsNotBelowTheCurrentOne(string $folder): void
    {
        $this->assertNull(Paths::fromCurrentFolder($folder, 'avatar.txt'));
    }

    public function testABackslashInAFileNameIsASeparatorOnlyOnWindows(): void
    {
        $this->assertSame(
            PHP_OS_FAMILY === 'Windows' ? 'x/a/b.txt' : 'x/a\b.txt',
            Paths::fromCurrentFolder(getcwd() . '/x', 'a\b.txt')
        );
    }

    public function testTheCurrentFolderIsFoundInAnotherLetterCaseAndThroughASymlink(): void
    {
        $dir = sys_get_temp_dir() . '/volt-test-paths-' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir . '/project/tests', recursive: true));
        $dir = (string) realpath($dir);
        $cwd = (string) getcwd();
        // Creating a symlink needs extra rights on Windows.
        $linked = PHP_OS_FAMILY !== 'Windows' && symlink($dir . '/project', $dir . '/link');

        try {
            $this->assertTrue(chdir($dir . '/project'));

            $this->assertSame('tests/avatar.txt', Paths::fromCurrentFolder($dir . '/project/tests', 'avatar.txt'));
            // Another folder where the file system tells the two names apart.
            $found = is_dir($dir . '/PROJECT') ? 'tests/avatar.txt' : null;
            $this->assertSame($found, Paths::fromCurrentFolder($dir . '/PROJECT/tests', 'avatar.txt'));
            if ($linked) {
                $this->assertSame('tests/avatar.txt', Paths::fromCurrentFolder($dir . '/link/tests', 'avatar.txt'));
            }
        } finally {
            chdir($cwd);
            if ($linked) {
                unlink($dir . '/link');
            }
            foreach (['/project/tests', '/project', ''] as $folder) {
                rmdir($dir . $folder);
            }
        }
    }
}
