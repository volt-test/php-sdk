<?php

namespace VoltTest\Validators;

use VoltTest\Checks\Blank;

/**
 * A 2.0 status check: the response status must be the expected code.
 */
class StatusValidator implements Validator
{
    private string $name;

    private int $expected;

    public function __construct(string $name, int $expected)
    {
        $this->name = $name;
        $this->expected = $expected;
    }

    /**
     * The check's identity in the results: its name, or "status in [<code>]" when the name is
     * blank, as the definition format derives it.
     */
    public function label(): string
    {
        return $this->isBlank() ? sprintf('status in [%d]', $this->expected) : $this->name;
    }

    /**
     * @return array{type: 'status', in: list<int>, name?: string}
     */
    public function toArray(): array
    {
        $check = ['type' => 'status', 'in' => [$this->expected]];
        if (! $this->isBlank()) {
            $check['name'] = $this->name;
        }

        return $check;
    }

    private function isBlank(): bool
    {
        return Blank::is($this->name);
    }
}
