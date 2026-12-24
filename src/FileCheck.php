<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * The missing-file check of run() and cloud() for multipart files given by path.
 *
 * @internal
 */
final class FileCheck
{
    /**
     * Checks that $path names a readable regular file. A relative path is resolved against PHP's
     * current directory, as the engine, which runs there, resolves it. The path is not a
     * template: ${...} in it is part of the file name.
     *
     * @throws ConfigException naming the scenario, step and form field, with the path as written
     */
    public static function check(string $scenario, string $step, string $field, string $path): void
    {
        $problem = match (true) {
            ! file_exists($path) => 'not found',
            ! is_file($path) => 'is not a regular file',
            ! is_readable($path) => 'is not readable',
            default => null,
        };
        if ($problem === null) {
            return;
        }

        throw new ConfigException(sprintf(
            "scenario '%s', step '%s': multipart file '%s' %s: '%s'%s",
            $scenario,
            $step,
            $field,
            $problem,
            $path,
            self::isAbsolute($path) ? '' : '; a relative path is read from the current directory'
        ));
    }

    private static function isAbsolute(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('/\A[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
