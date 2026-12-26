<?php

namespace VoltTest\Data;

use VoltTest\Exceptions\ConfigException;

/**
 * A CSV file whose columns a scenario's steps read as ${column} variables.
 *
 * Example: Csv::file('users.csv', mode: Csv::UNIQUE, header: true)
 */
final readonly class Csv extends Data
{
    private function __construct(
        private string $path,
        private string $mode,
        private bool $header,
    ) {
    }

    /**
     * A CSV data source. The file is only looked up when the test runs. A relative path is read
     * from the current directory then, or, in a scenario class, from the folder of the class file.
     *
     * Example: Csv::file('users.csv', mode: Csv::RANDOM, header: false)
     *
     * @param string $mode Csv::SEQUENTIAL, Csv::RANDOM or Csv::UNIQUE.
     * @param bool $header Whether the first row names the columns; without it they are column1, column2, ...
     *
     * @throws ConfigException naming data_config.data_source or data_config.mode when the value is not accepted
     */
    public static function file(string $path, string $mode = self::SEQUENTIAL, bool $header = true): self
    {
        if (trim($path) === '') {
            throw new ConfigException('data_config.data_source must not be blank: pass the CSV file path to Csv::file()');
        }
        self::checkMode($mode, 'Csv');

        return new self($path, $mode, $header);
    }

    /**
     * The data_config definition keys, with the path as given.
     *
     * @internal
     *
     * @return array{data_source: string, data_format: string, has_header: bool, mode: string}
     */
    public function toArray(): array
    {
        return $this->build($this->path);
    }

    /**
     * toArray() with the path resolved to an absolute one, for the engine run.
     *
     * @internal
     *
     * @param string|null $folder where a relative path is read from; null for the current directory
     *
     * @return array{data_source: string, data_format: string, has_header: bool, mode: string}
     *
     * @throws ConfigException when the file does not exist
     */
    public function toRunArray(string $scenarioName, ?string $folder = null): array
    {
        return $this->build(self::resolve($this->path, $scenarioName, $folder));
    }

    /**
     * @return array{data_source: string, data_format: string, has_header: bool, mode: string}
     */
    private function build(string $path): array
    {
        return ['data_source' => $path, 'data_format' => 'csv', 'has_header' => $this->header, 'mode' => $this->mode];
    }
}
