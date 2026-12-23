<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\RawJson;
use VoltTest\VoltTest;

/**
 * Random definitions with body_json and number literals in checks, checked against the text the
 * generator wrote for each winning body or check value. The generator never uses the scanner, so
 * it is an independent oracle.
 */
class FromJsonBodyFuzzTest extends TestCase
{
    private const SEED = 20261217;

    private const SPACE = ['', '', '', ' ', '  ', "\n", "\n    ", "\t", "\r\n", " \n\t "];

    private const NUMBERS = [
        '0', '-0', '1', '-1', '19.90', '0.10', '100.0', '1e3', '1E+2', '-1.5e-3', '12345678901234567890',
        '9223372036854775808', '-9223372036854775809',
    ];

    private const STRINGS = [
        '""', '"a"', '"x  y"', '" lead"', '"é"', '"é"', '"\/"', '"a\\\\b"', '"say \"hi\""', '"😀"',
        '"\t\n"', '"}"', '"]"', '"{\"a\":1}"', '"body_json"', '"<b> & </b>"', '"\u0000"', '"tab\there"',
    ];

    // Check values: number literals kept as text, plain integers and non-numbers that must not become RawJson.
    private const CHECK_NUMBERS = [
        '1.50', '-1e3', '1E2', '42.0', '-0', '12345678901234567890', '1e-400', '-1.5e-3', '0.10', '100.0',
        '9223372036854775808', '-9223372036854775809', '1E+2',
    ];

    private const CHECK_INTEGERS = ['0', '7', '-7', '200', '9223372036854775807', '-9223372036854775808'];

    private const CHECK_OTHERS = ['"x"', '""', '"1.50"', 'true', 'false'];

    private const KEYS = [
        '"a"', '"b"', '""', '"x y"', '"body_json"', '"body_json"', '"Body_Json"', '"0"', '"é"', '"a"', '"k\"q"',
    ];

    private Randomizer $random;

    // Draws everything about checks, so the body cases are the same as without them.
    private Randomizer $checkRandom;

    private int $names = 0;

    private int $checkNames = 0;

    /** @var list<array{list<string|int>, string}> The object and key of each repeated member, in text order. */
    private array $decoys = [];

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testRandomDefinitionsKeepEveryBodyAsWritten(): void
    {
        $cases = self::cases(self::SEED, 2000, ancestorDuplicates: false);
        $bodies = 0;
        $literals = 0;
        foreach ($cases as $i => [$json, $expected]) {
            $test = VoltTest::fromJson($json);
            $definition = $test->toArray();
            $again = VoltTest::fromJson($test->toJson())->toArray();
            foreach ($expected as [$path, $body, $plain]) {
                foreach ([$definition, $again] as $tree) {
                    $node = self::at($tree, $path);
                    if ($body === null) {
                        $this->assertNotInstanceOf(RawJson::class, $node, "case {$i}: " . implode('.', $path));
                        $this->assertSame($plain, $node === null ? null : json_encode($node), "case {$i}: " . implode('.', $path));

                        continue;
                    }
                    $this->assertInstanceOf(RawJson::class, $node, "case {$i}: " . implode('.', $path));
                    $this->assertSame($body, $node->json, "case {$i}: " . implode('.', $path));
                    in_array('checks', $path, true) ? $literals++ : $bodies++;
                }
            }
            if ($i % 50 === 0) {
                $this->assertSame(
                    self::compact($test->toJson()),
                    self::compact($this->runPayload(VoltTest::fromJson($json))),
                    "case {$i}: run payload"
                );
            }
        }
        $this->assertGreaterThan(4000, $bodies);
        $this->assertGreaterThan(3000, $literals);
    }

    public function testRandomDefinitionsWithRepeatedKeysAreRefusedNamingTheFirst(): void
    {
        $refused = 0;
        $read = 0;
        foreach (self::casesWithDecoys(self::SEED, 2000) as $i => [$json, $decoys]) {
            if ($decoys === []) {
                $test = VoltTest::fromJson($json);
                $this->assertSame('2.0', $test->toArray()['schema_version']);
                $this->assertSame($test->toJson(), VoltTest::fromJson($test->toJson())->toJson(), "case {$i}");
                $read++;

                continue;
            }
            [$path, $key] = $decoys[0];

            try {
                VoltTest::fromJson($json);
                $this->fail("case {$i}: a repeated key was read");
            } catch (ConfigException $e) {
                $this->assertSame(
                    sprintf("fromJson(): the key '%s' appears more than once in %s; keep one", $key, self::pathText($path)),
                    $e->getMessage(),
                    "case {$i}"
                );
            }
            $refused++;
        }
        $this->assertGreaterThan(500, $refused);
        $this->assertGreaterThan(100, $read);
    }

    /**
     * Definitions and, for each, the text expected at each body_json path and check value path,
     * or null with the plain value's json_encode() text (null: no value). Valid for contract
     * v0.10.0 Parse. Without ancestor duplicates, only a body_json key itself is repeated in an
     * object; with them, steps, request, checks, equals and contains may be repeated too.
     *
     * @return list<array{string, list<array{list<string|int>, ?string, ?string}>}>
     */
    public static function cases(int $seed, int $count, bool $ancestorDuplicates): array
    {
        return array_map(static fn (array $case): array => [$case[0], $case[1]], self::generate($seed, $count, $ancestorDuplicates));
    }

    /**
     * Definitions with repeated keys outside body_json, and for each the object path and key of
     * every repeat, in text order.
     *
     * @return list<array{string, list<array{list<string|int>, string}>}>
     */
    private static function casesWithDecoys(int $seed, int $count): array
    {
        return array_map(static fn (array $case): array => [$case[0], $case[2]], self::generate($seed, $count, true));
    }

    /**
     * @return list<array{string, list<array{list<string|int>, ?string, ?string}>, list<array{list<string|int>, string}>}>
     */
    private static function generate(int $seed, int $count, bool $ancestorDuplicates): array
    {
        $generator = new self('fuzz');
        $generator->random = new Randomizer(new Mt19937($seed));
        $generator->checkRandom = new Randomizer(new Mt19937($seed + 1));
        $cases = [];
        for ($i = 0; $i < $count; $i++) {
            $generator->decoys = [];
            [$json, $expected] = $generator->definition($ancestorDuplicates);
            $cases[] = [$json, $expected, $generator->decoys];
        }

        return $cases;
    }

    /**
     * @param list<string|int> $path
     */
    private static function pathText(array $path): string
    {
        $text = '';
        foreach ($path as $part) {
            $text .= is_int($part) ? '[' . $part . ']' : ($text === '' ? $part : '.' . $part);
        }

        return $text;
    }

    /**
     * @return array{string, list<array{list<string|int>, ?string, ?string}>}
     */
    private function definition(bool $ancestorDuplicates): array
    {
        $expected = [];
        $scenarios = [];
        $count = $this->random->getInt(1, 3);
        for ($s = 0; $s < $count; $s++) {
            $steps = [];
            $stepCount = $this->random->getInt(1, 4);
            // Drawn before the steps it precedes, so decoys are recorded in text order.
            $decoySteps = null;
            if ($ancestorDuplicates && $this->random->getInt(0, 3) === 0) {
                // A longer steps list first, which fromJson() refuses.
                $decoy = [];
                $ignored = [];
                for ($t = 0; $t <= $stepCount; $t++) {
                    $decoy[] = $this->step(['ignored'], $ignored, false, nested: false);
                }
                $decoySteps = '"steps"' . $this->colon() . $this->list($decoy);
                $this->decoys[] = [['scenarios', $s], 'steps'];
            }
            for ($t = 0; $t < $stepCount; $t++) {
                $steps[] = $this->step(['scenarios', $s, 'steps', $t], $expected, $ancestorDuplicates, nested: true);
            }
            $members = ['"name"' . $this->colon() . '"S' . $s . '"'];
            if ($decoySteps !== null) {
                $members[] = $decoySteps;
            }
            $members[] = '"steps"' . $this->colon() . $this->list($steps);
            $scenarios[] = $this->object($members);
        }
        $json = '{"schema_version":"2.0","name":"Fuzz","virtual_users":1,"duration":"30s",'
            . $this->sp() . '"scenarios"' . $this->colon() . $this->list($scenarios) . $this->sp() . '}';

        return [$json, $expected];
    }

    /**
     * @param list<string|int>                                       $path
     * @param list<array{list<string|int>, ?string, ?string}> $expected
     */
    private function step(array $path, array &$expected, bool $ancestorDuplicates, bool $nested): string
    {
        if ($nested && $this->random->getInt(0, 5) === 0) {
            $inner = [];
            $innerCount = $this->random->getInt(1, 2);
            for ($i = 0; $i < $innerCount; $i++) {
                $inner[] = $this->step([...$path, 'steps', $i], $expected, $ancestorDuplicates, nested: false);
            }

            return $this->object([
                '"name"' . $this->colon() . '"Group' . ++$this->names . '"',
                '"repeat"' . $this->colon() . '{"until":"true","max":2}',
                '"steps"' . $this->colon() . $this->list($inner),
            ]);
        }

        $members = ['"name"' . $this->colon() . '"Step' . ++$this->names . '"'];
        if ($ancestorDuplicates && $this->random->getInt(0, 4) === 0) {
            [$decoy] = $this->body();
            $members[] = '"request"' . $this->colon() . $this->request($decoy, '"body_json"');
            $this->decoys[] = [$path, 'request'];
        }
        if ($this->random->getInt(0, 6) === 0) {
            $members[] = '"request"' . $this->colon() . '{"method":"GET","url":"https://e.example/"}';
            $expected[] = [[...$path, 'request', 'body_json'], null, null];
            $this->checks($members, $path, $expected, $ancestorDuplicates);

            return $this->object($members);
        }
        [$text, $compact] = $this->body();
        $key = $this->random->getInt(0, 3) === 0 ? '"body_json"' : '"body_json"';
        if ($this->random->getInt(0, 4) === 0) {
            // An earlier body_json in the same object; the last one counts.
            [$decoy] = $this->body();
            $text = $decoy . $this->sp() . ',' . $this->sp() . $key . $this->colon() . $text;
        }
        $members[] = '"request"' . $this->colon() . $this->request($text, $key);
        $expected[] = [[...$path, 'request', 'body_json'], $compact, null];
        $this->checks($members, $path, $expected, $ancestorDuplicates);

        return $this->object($members);
    }

    /**
     * Sometimes adds a checks member to $members, drawn from $checkRandom.
     *
     * @param list<string>                                      $members
     * @param list<string|int>                                  $path
     * @param list<array{list<string|int>, ?string, ?string}> $expected
     */
    private function checks(array &$members, array $path, array &$expected, bool $ancestorDuplicates): void
    {
        [$main, $this->random] = [$this->random, $this->checkRandom];

        try {
            if ($this->random->getInt(0, 2) === 0) {
                return;
            }
            if ($ancestorDuplicates && $this->random->getInt(0, 5) === 0) {
                // An earlier checks list, which fromJson() refuses; its own repeats come first in the text.
                $ignored = [];
                $members[] = '"checks"' . $this->colon() . $this->list($this->checkList([...$path, 'checks'], $ignored, true));
                $this->decoys[] = [$path, 'checks'];
            }
            $members[] = '"checks"' . $this->colon() . $this->list($this->checkList([...$path, 'checks'], $expected, $ancestorDuplicates));
        } finally {
            $this->random = $main;
        }
    }

    /**
     * @param list<string|int>                                  $path
     * @param list<array{list<string|int>, ?string, ?string}> $expected
     *
     * @return list<string>
     */
    private function checkList(array $path, array &$expected, bool $ancestorDuplicates): array
    {
        $checks = [];
        $count = $this->random->getInt(1, 4);
        for ($i = 0; $i < $count; $i++) {
            $operator = $this->pick(['equals', 'contains']);
            // The key may be spelled with an escape; it is the same key.
            $key = $this->random->getInt(0, 4) === 0 ? '"' . substr($operator, 0, 4) . '\u00' . bin2hex($operator[4]) . substr($operator, 5) . '"' : '"' . $operator . '"';
            $value = $this->checkValue();
            $members = ['"type"' . $this->colon() . '"json"', '"selector"' . $this->colon() . '"$.c' . ++$this->checkNames . '"'];
            if ($ancestorDuplicates && $this->random->getInt(0, 3) === 0) {
                // An earlier value under the same key, which fromJson() refuses.
                $decoy = $this->checkValue();
                $members[] = '"' . $operator . '"' . $this->colon() . $decoy;
                $this->decoys[] = [[...$path, $i], $operator];
            }
            $members[] = $key . $this->colon() . $value;
            $checks[] = $this->object($members);
            $kept = in_array($value, self::CHECK_NUMBERS, true);
            $expected[] = [[...$path, $i, $operator], $kept ? $value : null, $kept ? null : json_encode(json_decode($value), JSON_THROW_ON_ERROR)];
        }

        return $checks;
    }

    private function checkValue(): string
    {
        return match ($this->random->getInt(0, 5)) {
            0 => $this->pick(self::CHECK_OTHERS),
            1, 2 => $this->pick(self::CHECK_INTEGERS),
            default => $this->pick(self::CHECK_NUMBERS),
        };
    }

    private function request(string $body, string $key): string
    {
        return $this->object([
            '"method"' . $this->colon() . '"POST"',
            '"url"' . $this->colon() . '"https://e.example/"',
            '"body_type"' . $this->colon() . '"json"',
            $key . $this->colon() . $body,
        ]);
    }

    /**
     * A JSON object or array with random white space, and its compact text.
     *
     * @return array{string, string}
     */
    private function body(): array
    {
        return $this->random->getInt(0, 3) === 0 ? $this->container(1, list: true) : $this->container(1, list: false);
    }

    /**
     * @return array{string, string}
     */
    private function value(int $depth): array
    {
        $kind = $this->random->getInt(0, $depth > 4 ? 2 : 4);

        return match ($kind) {
            0 => self::same($this->pick(self::NUMBERS)),
            1 => self::same($this->pick(self::STRINGS)),
            2 => self::same($this->pick(['true', 'false', 'null'])),
            3 => $this->container($depth + 1, list: true),
            default => $this->container($depth + 1, list: false),
        };
    }

    /**
     * @return array{string, string}
     */
    private function container(int $depth, bool $list): array
    {
        $texts = [];
        $compacts = [];
        $count = $this->random->getInt(0, 4);
        for ($i = 0; $i < $count; $i++) {
            [$text, $compact] = $this->value($depth);
            if (! $list) {
                $key = $this->pick(self::KEYS);
                $text = $key . $this->colon() . $text;
                $compact = $key . ':' . $compact;
            }
            $texts[] = $text;
            $compacts[] = $compact;
        }
        [$open, $close] = $list ? ['[', ']'] : ['{', '}'];
        $text = $open . $this->sp() . implode($this->sp() . ',' . $this->sp(), $texts) . $this->sp() . $close;

        return [$text, $open . implode(',', $compacts) . $close];
    }

    /**
     * @param list<string> $members
     */
    private function object(array $members): string
    {
        return '{' . $this->sp() . implode($this->sp() . ',' . $this->sp(), $members) . $this->sp() . '}';
    }

    /**
     * @param list<string> $items
     */
    private function list(array $items): string
    {
        return '[' . $this->sp() . implode($this->sp() . ',' . $this->sp(), $items) . $this->sp() . ']';
    }

    private function colon(): string
    {
        return $this->sp() . ':' . $this->sp();
    }

    private function sp(): string
    {
        return $this->pick(self::SPACE);
    }

    /**
     * @param list<string> $from
     */
    private function pick(array $from): string
    {
        return $from[$this->random->getInt(0, count($from) - 1)];
    }

    /**
     * @return array{string, string}
     */
    private static function same(string $text): array
    {
        return [$text, $text];
    }

    /**
     * @param list<string|int> $path
     */
    private static function at(mixed $value, array $path): mixed
    {
        foreach ($path as $key) {
            if ($value instanceof \stdClass) {
                $value = get_object_vars($value)[(string) $key] ?? null;
            } elseif (is_array($value)) {
                $value = $value[$key] ?? null;
            } else {
                return null;
            }
        }

        return $value;
    }

    /**
     * The scenarios with white space outside strings removed; run() adds a default target.
     */
    private static function compact(string $json): string
    {
        $scenarios = strstr($json, '"scenarios"');
        self::assertIsString($scenarios);

        return (string) preg_replace('/("(?:[^"\\\\]++|\\\\.)*+")|\s++/', '$1', $scenarios);
    }

    private function runPayload(VoltTest $test): string
    {
        $processManager = new TestableProcessManager('/never/used');
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);
        $test->run();

        return $processManager->getWrittenInput();
    }
}
