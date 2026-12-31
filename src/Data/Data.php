<?php

namespace VoltTest\Data;

use VoltTest\Address;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Paths;

/**
 * Test data for a scenario: a CSV or JSON file whose columns or keys the steps read as ${name}.
 *
 * Example: Csv::file('users.csv')
 * Example: Data::json('users.json')
 */
abstract readonly class Data
{
    /**
     * Each iteration, one pass of a virtual user through the steps, takes the next row in the order of the
     * file. After the last row it starts again at the first.
     */
    public const SEQUENTIAL = 'sequential';

    /** Each iteration takes any row, at random. Some rows can come up often and others never. */
    public const RANDOM = 'random';

    /**
     * Each iteration takes a row that no iteration of the scenario has used yet. When every row is used, it
     * starts again at the first and the test goes on, so give the file at least as many rows as the
     * scenario makes iterations. In a local run it does the same as `SEQUENTIAL`. The difference is for a
     * test that runs on several machines: with `UNIQUE`, every machine gets rows of its own.
     */
    public const UNIQUE = 'unique';

    private const MODES = [self::SEQUENTIAL, self::RANDOM, self::UNIQUE];

    /**
     * A JSON data source: a file with an array of objects, one per row, whose keys name the
     * variables. Each value is a string, a number, a boolean or null; the engine refuses a file
     * with a nested object or array. The file is only looked up when the test runs. A relative path
     * is read from the current directory then, or, in a scenario class, from the folder of the class
     * file.
     *
     * A null, or a key only other rows have, reaches the steps as an empty string and still wins
     * over a var of the same name. For a fallback, write ${name|default:"..."} in the step.
     *
     * Example: Data::json('users.json', mode: Data::RANDOM)
     *
     * @param string $mode Data::SEQUENTIAL, Data::RANDOM or Data::UNIQUE.
     *
     * @throws ConfigException naming data_config.data_source or data_config.mode when the value is not accepted
     */
    public static function json(string $path, string $mode = self::SEQUENTIAL): self
    {
        if (trim($path) === '') {
            throw new ConfigException('data_config.data_source must not be blank: pass the JSON file path to Data::json()');
        }
        self::checkMode($mode, 'Data');

        return new Json($path, $mode);
    }

    /**
     * The data_config definition keys, with the path as given.
     *
     * @internal
     *
     * @return array{data_source: string, data_format: string, has_header?: bool, mode: string}
     */
    abstract public function toArray(): array;

    /**
     * toArray() with the path resolved to an absolute one, for the engine run.
     *
     * @internal
     *
     * @param string|null $folder where a relative path is read from; null for the current directory
     *
     * @return array{data_source: string, data_format: string, has_header?: bool, mode: string}
     *
     * @throws ConfigException when the file does not exist
     */
    abstract public function toRunArray(string $scenarioName, ?string $folder = null): array;

    /**
     * @internal
     *
     * @param string $class the class whose constants the message names
     *
     * @throws ConfigException when $mode is not one of the three modes
     */
    protected static function checkMode(string $mode, string $class): void
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new ConfigException(sprintf(
                "data_config.mode must be 'sequential', 'random' or 'unique', got '%s'; use %s::SEQUENTIAL, %s::RANDOM or %s::UNIQUE",
                $mode,
                $class,
                $class,
                $class
            ));
        }
    }

    /**
     * $path as an absolute path.
     *
     * @internal
     *
     * @param string|null $folder the folder of the scenario class; null for the current directory
     *
     * @throws ConfigException naming the scenario when $path is not an existing file
     */
    protected static function resolve(#[\SensitiveParameter] string $path, string $scenarioName, ?string $folder): string
    {
        // realpath() throws a ValueError for a path with a NUL byte.
        $resolved = str_contains($path, "\0") ? false : realpath(Paths::in($folder, $path));
        if ($resolved === false || ! is_file($resolved)) {
            throw new ConfigException(sprintf(
                "scenario '%s': data_config.data_source file not found: '%s'%s",
                $scenarioName,
                Address::inText(str_replace("\0", '\0', $path)),
                $folder === null || Paths::isAbsolute($path)
                    ? ''
                    : sprintf("; a relative path in a class is read from the folder of its file, '%s'", $folder)
            ));
        }

        return $resolved;
    }
}
