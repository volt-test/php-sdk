<?php

namespace VoltTest\Checks;

use VoltTest\DefinitionJson;
use VoltTest\JsonNumber;
use VoltTest\OnFail;

/**
 * One check of a step's response: a type, an optional selector, one operator and its value.
 * Values are checked by the Step method that builds it.
 *
 * @internal
 */
final readonly class Check
{
    /** Derived labels longer than this many bytes are cut, as the definition format does. */
    public const MAX_LABEL_BYTES = 128;

    // Operators that take no value in a label, and those whose string value is JSON-encoded there.
    private const FLAG_OPERATORS = ['exists', 'missing', 'empty'];

    private const QUOTED_OPERATORS = ['equals', 'contains', 'not_contains', 'matches'];

    private OnFail $onFail;

    /**
     * @param list<int>|string|int|float|bool|JsonNumber $value status codes for in, not_in and
     *                                                          between; true for exists, missing and
     *                                                          empty; a finite float
     * @param OnFail|null $onFail null means the type's default
     */
    public function __construct(
        private string $type,
        private ?string $selector,
        private string $operator,
        private array|string|int|float|bool|JsonNumber $value,
        private ?string $name = null,
        ?OnFail $onFail = null,
    ) {
        $this->onFail = $onFail ?? self::defaultOnFail($type);
    }

    /**
     * What a failure does when on_fail is left out: Fail for status checks, Record for the rest.
     */
    public static function defaultOnFail(string $type): OnFail
    {
        return $type === 'status' ? OnFail::Fail : OnFail::Record;
    }

    public function name(): ?string
    {
        return $this->name;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function operator(): string
    {
        return $this->operator;
    }

    /**
     * The check's identity in results, as contract Check.Label() derives it: the name when it is
     * not blank, else "<type>[ <selector>] <operator>[ <value>]" cut to MAX_LABEL_BYTES.
     */
    public function label(): string
    {
        if ($this->name !== null && ! Blank::is($this->name)) {
            return $this->name;
        }
        $label = $this->type;
        if ($this->selector !== null && $this->selector !== '') {
            $label .= ' ' . $this->selector;
        }
        $label .= ' ' . $this->operator;
        $value = $this->labelValue();
        // Header values never appear in results.
        if ($value !== '' && $this->type !== 'header') {
            $label .= ' ' . $value;
        }

        return self::cut($label);
    }

    /**
     * Keys in the order type, selector, operator, name, on_fail. An empty selector and an on_fail
     * that is the type's default are left out.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $check = ['type' => $this->type];
        if ($this->selector !== null && $this->selector !== '') {
            $check['selector'] = $this->selector;
        }
        $check[$this->operator] = $this->value;
        if ($this->name !== null) {
            $check['name'] = $this->name;
        }
        if ($this->onFail !== self::defaultOnFail($this->type)) {
            $check['on_fail'] = $this->onFail->value;
        }

        return $check;
    }

    /**
     * $text JSON-quoted for an error message, cut to MAX_LABEL_BYTES with "..." as the
     * definition format's messages do. Check UTF-8 first.
     */
    public static function quoteShort(string $text): string
    {
        $short = self::cut($text);
        if ($short !== $text) {
            $short .= '...';
        }

        $quoted = (string) json_encode($short, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        // Show invisible characters as escapes: a no-break space copied into a
        // threshold would otherwise look like a normal space in the message.
        return preg_replace_callback(
            '/[^\P{Z} ]|\p{Cf}|\x7F|[\x{0080}-\x{009F}]/u',
            static fn (array $matches): string => self::escapeInvisible($matches[0]),
            $quoted,
        ) ?? $quoted;
    }

    /**
     * One invisible character as an escape, such as \u00a0 for a no-break space,
     * \U000e0001 above U+FFFF, or \x7f for DEL.
     */
    private static function escapeInvisible(string $char): string
    {
        if ($char === "\x7F") {
            return '\\x7f';
        }
        $codePoint = match (strlen($char)) {
            2 => ((ord($char[0]) & 0x1F) << 6) | (ord($char[1]) & 0x3F),
            3 => ((ord($char[0]) & 0x0F) << 12) | ((ord($char[1]) & 0x3F) << 6) | (ord($char[2]) & 0x3F),
            default => ((ord($char[0]) & 0x07) << 18) | ((ord($char[1]) & 0x3F) << 12)
                | ((ord($char[2]) & 0x3F) << 6) | (ord($char[3]) & 0x3F),
        };

        return $codePoint > 0xFFFF
            ? sprintf('\\U%08x', $codePoint)
            : sprintf('\\u%04x', $codePoint);
    }

    private function labelValue(): string
    {
        $value = $this->value;
        if (is_array($value)) {
            return '[' . implode(',', $value) . ']';
        }
        if (in_array($this->operator, self::FLAG_OPERATORS, true)) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        // Numbers show the text the definition is written with, such as 42.0.
        if (is_float($value)) {
            return DefinitionJson::encode($value);
        }
        if ($value instanceof JsonNumber) {
            return $value->number;
        }
        if (in_array($this->operator, self::QUOTED_OPERATORS, true)) {
            // Same escapes as Go's encoder without HTML escaping. Callers refuse invalid UTF-8 first.
            return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }

        return $value;
    }

    /**
     * Cuts to MAX_LABEL_BYTES without splitting a UTF-8 character.
     */
    private static function cut(string $label): string
    {
        if (strlen($label) <= self::MAX_LABEL_BYTES) {
            return $label;
        }
        $cut = self::MAX_LABEL_BYTES;
        // Step back over continuation bytes (10xxxxxx) to the start of a character.
        while ($cut > 0 && (ord($label[$cut]) & 0xC0) === 0x80) {
            $cut--;
        }

        return substr($label, 0, $cut);
    }
}
