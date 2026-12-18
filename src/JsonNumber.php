<?php

namespace VoltTest;

use VoltTest\Checks\Check;
use VoltTest\Exceptions\ConfigException;

/**
 * A JSON number kept as written, for a check value a PHP int or float can't hold exactly, such
 * as an id beyond PHP_INT_MAX or a price whose trailing zero matters in the label.
 *
 * Example: $step->checkJson(path: 'order.id', value: new JsonNumber('12345678901234567890'))
 */
final readonly class JsonNumber implements \JsonSerializable
{
    private const GRAMMAR = '/\A-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?\z/';

    /**
     * @param string $number A JSON number, such as "12345678901234567890", "19.90" or "1e3".
     *
     * @throws ConfigException when $number is not a JSON number, or is beyond the range of a
     *                         64-bit float, as the definition format refuses (1e999)
     */
    public function __construct(public string $number)
    {
        if (preg_match(self::GRAMMAR, $number) !== 1) {
            throw new ConfigException(sprintf(
                'JsonNumber takes a JSON number such as "12345678901234567890" or "19.90", got %s',
                Check::quoteShort($number)
            ));
        }
        // A value too small for a float reads as 0 and is allowed, as in the definition format.
        if (is_infinite((float) $number)) {
            throw new ConfigException(sprintf(
                'JsonNumber %s is out of range: the definition format reads numbers as 64-bit floats',
                Check::quoteShort($number)
            ));
        }
    }

    /**
     * Inside the SDK's own JSON writer, the number as written; in a plain json_encode(), the
     * decoded value, which may lose digits.
     */
    public function jsonSerialize(): mixed
    {
        return (new RawJson($this->number))->jsonSerialize();
    }
}
