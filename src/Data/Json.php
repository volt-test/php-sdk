<?php

namespace VoltTest\Data;

/**
 * The JSON file source Data::json() returns.
 *
 * @internal use Data::json()
 */
final readonly class Json extends Data
{
    // Protected, not private, so Data::json(), which checks both values, can create it.
    protected function __construct(
        private string $path,
        private string $mode,
    ) {
    }

    /**
     * @return array{data_source: string, data_format: string, mode: string}
     */
    public function toArray(): array
    {
        return $this->build($this->path);
    }

    /**
     * @return array{data_source: string, data_format: string, mode: string}
     */
    public function toRunArray(string $scenarioName, ?string $folder = null): array
    {
        return $this->build(self::resolve($this->path, $scenarioName, $folder));
    }

    /**
     * No has_header: the definition format refuses it with JSON.
     *
     * @return array{data_source: string, data_format: string, mode: string}
     */
    private function build(string $path): array
    {
        return ['data_source' => $path, 'data_format' => 'json', 'mode' => $this->mode];
    }
}
