<?php

namespace VoltTest\Data;

use VoltTest\Exceptions\ConfigException;

/**
 * A CSV file whose columns a scenario's steps read as ${column} variables.
 *
 * Example: Csv::file('users.csv', mode: Csv::UNIQUE, header: true)
 */
final readonly class Csv
{
    public const SEQUENTIAL = 'sequential';

    public const RANDOM = 'random';

    public const UNIQUE = 'unique';

    private const MODES = [self::SEQUENTIAL, self::RANDOM, self::UNIQUE];

    private function __construct(
        private string $path,
        private string $mode,
        private bool $header,
    ) {
    }

    /**
     * A CSV data source. The file is only looked up when the test runs; a relative path is
     * resolved against the current directory then.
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
        if (! in_array($mode, self::MODES, true)) {
            throw new ConfigException(sprintf(
                "data_config.mode must be 'sequential', 'random' or 'unique', got '%s'; use Csv::SEQUENTIAL, Csv::RANDOM or Csv::UNIQUE",
                $mode
            ));
        }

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
     * @return array{data_source: string, data_format: string, has_header: bool, mode: string}
     *
     * @throws ConfigException when the file does not exist
     */
    public function toRunArray(string $scenarioName): array
    {
        $resolved = realpath($this->path);
        if ($resolved === false || ! is_file($resolved)) {
            throw new ConfigException(sprintf(
                "scenario '%s': data_config.data_source file not found: '%s'",
                $scenarioName,
                $this->path
            ));
        }

        return $this->build($resolved);
    }

    /**
     * @return array{data_source: string, data_format: string, has_header: bool, mode: string}
     */
    private function build(string $path): array
    {
        return ['data_source' => $path, 'data_format' => 'csv', 'has_header' => $this->header, 'mode' => $this->mode];
    }
}
