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
}
