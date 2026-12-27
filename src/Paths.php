<?php

namespace VoltTest;

/**
 * File paths as users write them.
 *
 * @internal
 */
final class Paths
{
    /**
     * Whether $path starts at the root of a drive or file system, in the form of any OS.
     */
    public static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    /**
     * $path in $folder. An absolute path stays as it is, and so does any path when $folder is null.
     */
    public static function in(?string $folder, string $path): string
    {
        return $folder === null || self::isAbsolute($path) ? $path : $folder . '/' . $path;
    }

    /**
     * The path from the current directory to $path in $folder, with forward slashes. Null when
     * $folder is not absolute, or is neither the current directory nor below it.
     */
    public static function fromCurrentFolder(string $folder, string $path): ?string
    {
        $current = getcwd();
        if ($current === false) {
            return null;
        }
        // Checked on each round: dirname() of a stream or another OS's path ends at '.', the current directory.
        for ($top = $folder; self::isAbsolute($top); $top = dirname($top)) {
            if (self::isSameFolder($top, $current)) {
                // Cut from the text, because basename() depends on the locale.
                $below = substr($folder, strlen($top)) . '/' . $path;

                return ltrim(PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $below) : $below, '/');
            }
            if (self::isRoot($top)) {
                break;
            }
        }

        return null;
    }

    /**
     * Whether an absolute $folder is the top of a drive or file system.
     */
    public static function isRoot(string $folder): bool
    {
        return dirname($folder) === $folder;
    }

    /**
     * Whether two absolute paths of folders are the same as text.
     */
    public static function sameText(string $a, string $b, bool $windows): bool
    {
        if ($windows) {
            $a = strtolower(str_replace('\\', '/', $a));
            $b = strtolower(str_replace('\\', '/', $b));
        }

        return rtrim($a, '/') === rtrim($b, '/');
    }

    /**
     * Whether two stat() results are of the same folder. Null when they can't tell.
     *
     * @param array{dev: int, ino: int, ...}|false $a
     * @param array{dev: int, ino: int, ...}|false $b
     */
    public static function sameStat(array|false $a, array|false $b): ?bool
    {
        // Some Windows drives have no file numbers.
        if ($a === false || $b === false || $a['ino'] === 0 || $b['ino'] === 0) {
            return null;
        }

        return $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
    }

    /**
     * Compares the folders on disk, so a symlink or another letter case makes no difference, and
     * their text when that is not possible.
     */
    private static function isSameFolder(string $a, string $b): bool
    {
        // Silenced: stat() warns about a folder that open_basedir hides.
        return self::sameStat(@stat($a), @stat($b)) ?? self::sameText($a, $b, PHP_OS_FAMILY === 'Windows');
    }
}
