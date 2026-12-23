<?php

namespace VoltTest;

use VoltTest\Exceptions\ConfigException;

/**
 * Finds the text of each "body_json" member in a JSON document, and of each number that is a
 * check's "equals" or "contains" value, so fromJson() can keep them as written, counts
 * repeated top-level keys and repeated keys of a top-level object, and finds a key repeated
 * under the top-level "scenarios".
 *
 * @internal
 */
final class BodyJsonScanner
{
    private const SPACE = " \t\n\r";

    // The keys whose number value is kept in an object that is an element of a "checks" list.
    private const CHECK_VALUE_KEYS = ['equals', 'contains'];

    private int $at = 0;

    /** @var array<array-key, string> One copy of each key the tree holds, shared by every step. */
    private array $keys = [];

    private readonly int $length;

    private function __construct(private readonly string $text)
    {
        $this->length = strlen($text);
    }

    /**
     * Whether $node holds, outside a body_json, a body_json object or array or a check number
     * that json_encode() may not write back as read. $json is the text $node was decoded from.
     */
    public static function needsScan(mixed $node, string $json): bool
    {
        $minusZero = null;

        return self::find($node, false, $json, $minusZero);
    }

    /**
     * @param bool|null $minusZero whether $json may hold a -0, worked out once when first needed
     */
    private static function find(mixed $node, bool $check, string $json, ?bool &$minusZero): bool
    {
        if ($node instanceof \stdClass) {
            foreach (get_object_vars($node) as $key => $child) {
                if ($key === 'body_json') {
                    if ($child instanceof \stdClass || is_array($child)) {
                        return true;
                    }
                } elseif ($check && in_array($key, self::CHECK_VALUE_KEYS, true) && (is_int($child) || is_float($child))) {
                    // json_decode() reads -0 as int 0; any other int is written back as read.
                    if (is_float($child) || ($child === 0 && ($minusZero ??= preg_match('/(?<=[:\s])-0(?![.0-9eE])/', $json) !== 0))) {
                        return true;
                    }
                } elseif ($key === 'checks' && is_array($child)) {
                    foreach ($child as $element) {
                        if (self::find($element, true, $json, $minusZero)) {
                            return true;
                        }
                    }
                } elseif (($child instanceof \stdClass || is_array($child)) && self::find($child, false, $json, $minusZero)) {
                    return true;
                }
            }
        } elseif (is_array($node)) {
            foreach ($node as $child) {
                if (($child instanceof \stdClass || is_array($child)) && self::find($child, false, $json, $minusZero)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A tree with the document's keys and list indexes down to each "body_json" member, whose
     * value is its text with white space outside strings removed, and to each check number other
     * than a plain integer within 64 bits, whose value is its text. Branches without one are left
     * out. Keys are compared unescaped and duplicate keys resolve last-wins, as json_decode() does.
     * One pass over the text; $json must be a JSON object that json_decode() accepted.
     *
     * @return array<array-key, mixed>
     *
     * @throws ConfigException if the text ends early, which json_decode() would have refused
     */
    public static function scan(string $json): array
    {
        $scanner = new self($json);
        $scanner->skipSpace();

        return $scanner->value() ?? [];
    }

    /**
     * How many members of the top-level object have the key $key, compared unescaped, which
     * json_decode() hides by keeping only the last. One pass over the text that builds nothing;
     * $json must be a JSON object that json_decode() accepted.
     *
     * @throws ConfigException if the text ends early, which json_decode() would have refused
     */
    public static function topLevelKeyCount(#[\SensitiveParameter] string $json, string $key): int
    {
        $scanner = new self($json);
        $scanner->skipSpace();

        return $scanner->keyCount($key, null);
    }

    /**
     * How many members of the last top-level $object object have the key $key, compared
     * unescaped; 0 when $object is missing or not an object. Same pass as topLevelKeyCount().
     *
     * @throws ConfigException if the text ends early, which json_decode() would have refused
     */
    public static function keyCountIn(#[\SensitiveParameter] string $json, string $object, string $key): int
    {
        $scanner = new self($json);
        $scanner->skipSpace();

        return $scanner->keyCount($key, $object);
    }

    /**
     * The path and key of the first member under the top-level "scenarios", in text order, whose
     * key, compared unescaped, an earlier member of the same object has; null when there is none.
     * A repeated "body_json" member is not counted, and the value of every "body_json" member is
     * skipped unread. One pass that keeps only the keys of the objects around the cursor; $json
     * must be a JSON object that json_decode() accepted.
     *
     * @return array{string, string}|null the path, such as scenarios[0].steps[1], and the key
     *
     * @throws ConfigException if the text ends early, which json_decode() would have refused
     */
    public static function repeatedScenarioKey(#[\SensitiveParameter] string $json): ?array
    {
        $scanner = new self($json);
        $scanner->skipSpace();
        $scanner->at++;
        $scanner->skipSpace();
        if ($scanner->char() === '}') {
            return null;
        }
        while (true) {
            if ($scanner->key() === 'scenarios') {
                $found = $scanner->repeatedKey();
                if ($found !== null) {
                    return ['scenarios' . implode('', array_reverse($found[0])), $found[1]];
                }
            } else {
                $scanner->skipValue();
            }
            $scanner->skipSpace();
            if ($scanner->next() === '}') {
                return null;
            }
            $scanner->skipSpace();
        }
    }

    /**
     * repeatedScenarioKey() for the value at the cursor; leaves the cursor past the value when it
     * finds none. The path is built only for a find, from the innermost part out.
     *
     * @return array{list<string>, string}|null the path parts below the value, innermost first, and the key
     */
    private function repeatedKey(): ?array
    {
        $c = $this->char();
        if ($c === '[') {
            $this->at++;
            $this->skipSpace();
            if ($this->char() === ']') {
                $this->at++;

                return null;
            }
            for ($i = 0; ; $i++) {
                $found = $this->repeatedKey();
                if ($found !== null) {
                    $found[0][] = '[' . $i . ']';

                    return $found;
                }
                $this->skipSpace();
                if ($this->next() === ']') {
                    return null;
                }
                $this->skipSpace();
            }
        }
        if ($c !== '{') {
            $this->skipScalar();

            return null;
        }
        $this->at++;
        $this->skipSpace();
        if ($this->char() === '}') {
            $this->at++;

            return null;
        }
        $seen = [];
        while (true) {
            $key = $this->key();
            if ($key === 'body_json') {
                $this->skipValue();
            } else {
                if (isset($seen[$key])) {
                    return [[], $key];
                }
                $seen[$key] = true;
                $found = $this->repeatedKey();
                if ($found !== null) {
                    $found[0][] = '.' . $key;

                    return $found;
                }
            }
            $this->skipSpace();
            if ($this->next() === '}') {
                return null;
            }
            $this->skipSpace();
        }
    }

    /**
     * Counts $key among the members of the object at the cursor, or with $in among those of its
     * last member $in; leaves the cursor past the object.
     */
    private function keyCount(string $key, ?string $in): int
    {
        $this->at++;
        $this->skipSpace();
        if ($this->char() === '}') {
            $this->at++;

            return 0;
        }
        $count = 0;
        while (true) {
            $name = $this->key();
            if ($in === null) {
                $count += $name === $key ? 1 : 0;
                $this->skipValue();
            } elseif ($name === $in && $this->char() === '{') {
                $count = $this->keyCount($key, null);
            } else {
                if ($name === $in) {
                    $count = 0;
                }
                $this->skipValue();
            }
            $this->skipSpace();
            if ($this->next() === '}') {
                return $count;
            }
            $this->skipSpace();
        }
    }

    /**
     * Replaces each body_json object or array and each check number in $node that $tree has text
     * for with a RawJson, after checking that the text decodes to the identical value. A body_json
     * of another type, and a number beyond the range of a float (1e999), are left for the caller
     * to refuse.
     *
     * @param array<array-key, mixed> $tree from scan(), at the same place as $node
     *
     * @throws ConfigException naming the path when $tree and $node disagree
     */
    public static function restore(mixed $node, array $tree, string $path): void
    {
        foreach ($tree as $key => $child) {
            if ($node instanceof \stdClass) {
                $key = (string) $key;
                $childPath = $path . '.' . $key;
                if (! property_exists($node, $key)) {
                    throw self::mismatch($childPath);
                }
                $value = $node->{$key};
                if (is_string($child)) {
                    if ($key !== 'body_json') {
                        if (! is_int($value) && ! is_float($value)) {
                            throw self::mismatch($childPath);
                        }
                        self::checkSame($child, $value, $childPath);
                        if (is_int($value) || is_finite($value)) {
                            $node->{$key} = new RawJson($child);
                        }
                    } elseif ($value instanceof \stdClass || is_array($value)) {
                        self::checkSame($child, $value, $childPath);
                        $node->{$key} = new RawJson($child);
                    }

                    continue;
                }
                if (! is_array($child)) {
                    throw self::mismatch($childPath);
                }
                self::restore($value, $child, $childPath);
            } elseif (is_array($node) && is_int($key) && array_key_exists($key, $node) && is_array($child)) {
                self::restore($node[$key], $child, sprintf('%s[%d]', $path, $key));
            } else {
                throw self::mismatch($path);
            }
        }
    }

    /**
     * @param \stdClass|array<array-key, mixed>|int|float $value
     *
     * @throws ConfigException when $raw doesn't decode to a value identical to $value
     */
    private static function checkSame(string $raw, mixed $value, string $path): void
    {
        try {
            $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw self::mismatch($path, $e);
        }
        if (! self::same($decoded, $value)) {
            throw self::mismatch($path);
        }
    }

    /**
     * Same types and values all the way down, and the same key order: == would call "1" and 1 equal.
     */
    private static function same(mixed $a, mixed $b): bool
    {
        if ($a instanceof \stdClass || $b instanceof \stdClass) {
            if (! $a instanceof \stdClass || ! $b instanceof \stdClass) {
                return false;
            }
            $a = get_object_vars($a);
            $b = get_object_vars($b);
        } elseif (! is_array($a) || ! is_array($b)) {
            return $a === $b;
        }
        if (array_keys($a) !== array_keys($b)) {
            return false;
        }
        foreach ($a as $key => $child) {
            if (! self::same($child, $b[$key])) {
                return false;
            }
        }

        return true;
    }

    private static function mismatch(string $path, ?\Exception $previous = null): ConfigException
    {
        return new ConfigException(sprintf(
            'fromJson(): %s could not be kept exactly as written; please report this with the definition',
            $path
        ), 0, $previous);
    }

    /**
     * @param bool $checks the value is a "checks" member's, so an object element of it is a check
     *
     * @return array<array-key, mixed>|null null when the value holds no text to keep
     */
    private function value(bool $checks = false): ?array
    {
        $c = $this->char();
        if ($c === '{') {
            return $this->object();
        }
        if ($c === '[') {
            return $this->list($checks);
        }
        $this->skipScalar();

        return null;
    }

    /**
     * @param bool $check the object is an element of a "checks" list
     *
     * @return array<array-key, mixed>|null
     */
    private function object(bool $check = false): ?array
    {
        $tree = [];
        $this->at++;
        $this->skipSpace();
        if ($this->char() === '}') {
            $this->at++;

            return null;
        }
        while (true) {
            $key = $this->key();
            if ($key === 'body_json') {
                $tree[$this->keys[$key] ??= $key] = $this->compactValue();
            } elseif ($check && in_array($key, self::CHECK_VALUE_KEYS, true) && strspn($this->char(), '-0123456789') === 1) {
                $start = $this->at;
                $this->skipScalar();
                $literal = substr($this->text, $start, $this->at - $start);
                // A plain integer is written back as read; -0, big integers and floats are kept.
                if ((string) (int) $literal !== $literal) {
                    $tree[$this->keys[$key] ??= $key] = $literal;
                } else {
                    unset($tree[$key]);
                }
            } else {
                $child = $this->value($key === 'checks');
                // A later duplicate replaces the earlier member whole, including when it has nothing to keep.
                if ($child === null) {
                    unset($tree[$key]);
                } else {
                    $tree[$this->keys[$key] ??= $key] = $child;
                }
            }
            $this->skipSpace();
            if ($this->next() === '}') {
                return $tree === [] ? null : $tree;
            }
            $this->skipSpace();
        }
    }

    /**
     * @param bool $checks the list is a "checks" member's value
     *
     * @return array<int, mixed>|null
     */
    private function list(bool $checks = false): ?array
    {
        $tree = [];
        $this->at++;
        $this->skipSpace();
        if ($this->char() === ']') {
            $this->at++;

            return null;
        }
        for ($i = 0; ; $i++) {
            $child = $checks && $this->char() === '{' ? $this->object(check: true) : $this->value();
            if ($child !== null) {
                $tree[$i] = $child;
            }
            $this->skipSpace();
            if ($this->next() === ']') {
                return $tree === [] ? null : $tree;
            }
            $this->skipSpace();
        }
    }

    /**
     * Reads a member key and the colon after it; the key is unescaped, so "body_json" is body_json.
     */
    private function key(): string
    {
        $start = $this->at;
        $this->at = $this->stringEnd($start);
        $token = substr($this->text, $start, $this->at - $start);
        $this->skipSpace();
        $this->at++;
        $this->skipSpace();
        if (! str_contains($token, '\\')) {
            return substr($token, 1, -1);
        }
        $key = json_decode($token);

        return is_string($key) ? $key : throw $this->ended();
    }

    /**
     * The value at the cursor with white space outside strings removed; string contents are kept.
     */
    private function compactValue(): string
    {
        $start = $this->at;
        $c = $this->char();
        if ($c !== '{' && $c !== '[') {
            $this->skipScalar();

            return substr($this->text, $start, $this->at - $start);
        }
        $out = '';
        $segment = $start;
        $depth = 0;
        while (true) {
            $this->at += strcspn($this->text, "{}[]\"" . self::SPACE, $this->at);
            $c = $this->char();
            if ($c === '"') {
                $this->at = $this->stringEnd($this->at);
            } elseif ($c === '{' || $c === '[') {
                $depth++;
                $this->at++;
            } elseif ($c === '}' || $c === ']') {
                $this->at++;
                if (--$depth === 0) {
                    return $out . substr($this->text, $segment, $this->at - $segment);
                }
            } else {
                $out .= substr($this->text, $segment, $this->at - $segment);
                $this->at += strspn($this->text, self::SPACE, $this->at);
                $segment = $this->at;
            }
        }
    }

    private function skipValue(): void
    {
        $c = $this->char();
        if ($c !== '{' && $c !== '[') {
            $this->skipScalar();

            return;
        }
        $depth = 0;
        while (true) {
            $this->at += strcspn($this->text, '{}[]"', $this->at);
            $c = $this->char();
            if ($c === '"') {
                $this->at = $this->stringEnd($this->at);
            } elseif ($c === '{' || $c === '[') {
                $depth++;
                $this->at++;
            } else {
                $this->at++;
                if (--$depth === 0) {
                    return;
                }
            }
        }
    }

    private function skipScalar(): void
    {
        if ($this->char() === '"') {
            $this->at = $this->stringEnd($this->at);

            return;
        }
        $length = strspn($this->text, '-+.0123456789eEtrufalsn', $this->at);
        if ($length === 0) {
            throw $this->ended();
        }
        $this->at += $length;
    }

    /**
     * The offset just past the string that opens at $start.
     */
    private function stringEnd(int $start): int
    {
        $i = $start + 1;
        while (true) {
            $i += strcspn($this->text, '"\\', $i);
            if ($i >= $this->length) {
                throw $this->ended();
            }
            if ($this->text[$i] === '"') {
                return $i + 1;
            }
            $i += 2;
        }
    }

    private function skipSpace(): void
    {
        $this->at += strspn($this->text, self::SPACE, $this->at);
    }

    private function char(): string
    {
        if ($this->at >= $this->length) {
            throw $this->ended();
        }

        return $this->text[$this->at];
    }

    private function next(): string
    {
        $c = $this->char();
        $this->at++;

        return $c;
    }

    private function ended(): ConfigException
    {
        return new ConfigException('fromJson(): the JSON body text could not be read; please report this with the definition');
    }
}
