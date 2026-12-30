<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * Checks the multipart files given by path for run() and cloud(), and finds the ones of a scenario
 * class or a SharedSteps class.
 *
 * @internal
 */
final class FileCheck
{
    /**
     * The path the engine reads the file from, after check(). A relative path in a class is made
     * absolute for run(). The cloud stores the text the engine opens, so for cloud() it is the path
     * from the current directory instead. Any other path stays as written.
     *
     * @param string|null $folder the folder of the class; null for the current directory
     *
     * @throws ConfigException as check() does, when the class is in an archive such as a .phar, and,
     *                         for cloud(), when its folder is not in or below the current directory, or
     *                         is below it and that is the root folder
     */
    public static function runPath(string $scenario, string $step, string $field, #[\SensitiveParameter] string $path, ?string $folder, bool $forCloud): string
    {
        if ($folder === null || Paths::isAbsolute($path)) {
            self::check($scenario, $step, $field, $path);

            return $path;
        }
        $where = sprintf("scenario '%s', step '%s': ", $scenario, $step);
        // PHP finds the file there, but the engine can't open it.
        if (! Paths::isAbsolute($folder)) {
            throw new ConfigException($where . sprintf(
                "multipart file '%s' ('%s') can't be read from '%s', the folder of its class, because the engine only reads files on disk; "
                    . 'pass the absolute path of one',
                $field,
                $path,
                $folder
            ));
        }
        self::check($scenario, $step, $field, $path, $folder);
        if (! $forCloud) {
            return Paths::in($folder, $path);
        }
        $stored = Paths::fromCurrentFolder($folder, $path);
        $current = (string) getcwd();
        if ($stored === null) {
            throw new ConfigException($where . sprintf(
                "multipart file '%s' ('%s') is in '%s', which is not in or below the current directory '%s'. "
                    . "cloud() stores the path from there to the file, so start PHP in your project's folder, or call chdir() first; "
                    . 'an absolute path also works, and is stored in the test as written',
                $field,
                $path,
                $folder,
                $current
            ));
        }
        if (Paths::isRoot($current) && ! Paths::isRoot($folder)) {
            throw new ConfigException($where . sprintf(
                "PHP runs in the root folder '%s', so the stored cloud test would hold the whole path of multipart file '%s' on this machine; "
                    . "start PHP in your project's folder, or call chdir() first",
                $current,
                $field
            ));
        }

        return $stored;
    }

    /**
     * Checks that $path names a readable regular file. A relative path is read from $folder, or,
     * when that is null, from PHP's current directory, as the engine, which runs there, reads it.
     * The path is not a template: ${...} in it is part of the file name.
     *
     * @throws ConfigException naming the scenario, step and form field, with the path as written, or
     *                         without its secrets when it is an address
     */
    public static function check(string $scenario, string $step, string $field, #[\SensitiveParameter] string $path, ?string $folder = null): void
    {
        $file = Paths::in($folder, $path);
        $problem = match (true) {
            ! file_exists($file) => 'not found',
            ! is_file($file) => 'is not a regular file',
            ! is_readable($file) => 'is not readable',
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
            Address::inText($path),
            match (true) {
                Paths::isAbsolute($path) => '',
                $folder === null => '; a relative path is read from the current directory',
                default => sprintf("; a relative path in a class is read from the folder of its file, '%s'", $folder),
            }
        ));
    }
}
