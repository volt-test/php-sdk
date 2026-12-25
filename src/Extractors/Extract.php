<?php

namespace VoltTest\Extractors;

use VoltTest\OnFail;
use VoltTest\Pick;

/**
 * One extractor of a step: where a value is read from and the variable that gets it. Values
 * are checked by the Step method that builds it.
 *
 * @internal
 */
final readonly class Extract
{
    /**
     * @param string $type json, regex, header, cookie or html
     * @param OnFail|null $onFail what a miss does when $required; null means Abort
     */
    public function __construct(
        private string $variable,
        private string $selector,
        private ?string $attribute,
        private string $type,
        private bool $required = false,
        private ?OnFail $onFail = null,
        private ?Pick $pick = null,
    ) {
    }

    /**
     * The variable that gets the value, as written.
     */
    public function variable(): string
    {
        return $this->variable;
    }

    /**
     * json, regex, header, cookie or html.
     */
    public function type(): string
    {
        return $this->type;
    }

    public function required(): bool
    {
        return $this->required;
    }

    public function onFail(): ?OnFail
    {
        return $this->onFail;
    }

    /**
     * The label a required extractor has among the step's checks, as contract Extract.Label()
     * gives it: "extract " and the variable as written, never trimmed or cut.
     */
    public function label(): string
    {
        return 'extract ' . $this->variable;
    }

    /**
     * Keys in the order variable_name, selector, attribute, type, required, on_fail, pick. An
     * unset attribute, required false, and an on_fail that is unset or Abort are left out.
     *
     * @return array<string, string|bool>
     */
    public function toArray(): array
    {
        $extract = ['variable_name' => $this->variable, 'selector' => $this->selector];
        if ($this->attribute !== null) {
            $extract['attribute'] = $this->attribute;
        }
        $extract['type'] = $this->type;
        if ($this->required) {
            $extract['required'] = true;
        }
        if ($this->onFail !== null && $this->onFail !== OnFail::Abort) {
            $extract['on_fail'] = $this->onFail->value;
        }
        if ($this->pick !== null) {
            $extract['pick'] = $this->pick->value;
        }

        return $extract;
    }
}
