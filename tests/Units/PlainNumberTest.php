<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Step;
use VoltTest\Threshold;
use VoltTest\VoltTest;

/**
 * A number without a word means "exactly" in checkJsonCount(), and "at least" in the thresholds where
 * more is better. With a word it means the word, wherever that parameter stands.
 */
class PlainNumberTest extends TestCase
{
    private const WORDS = ['below' => '<', 'atMost' => '<=', 'above' => '>', 'atLeast' => '>=', 'exactly' => '=='];

    /**
     * @return array<string, array{\Closure(int|string...): string, string, int|string, string}>
     */
    public static function methods(): array
    {
        return [
            'checkJsonCount()' => [
                // @phpstan-ignore argument.type
                static fn (int|string ...$count): string => self::countCheck((new Step('S'))->get('https://example.com/')->checkJsonCount('items', ...$count)),
                'count',
                3,
                '==',
            ],
            // @phpstan-ignore argument.type
            'checkRate()' => [static fn (int|string ...$rate): string => self::threshold(Threshold::checkRate(...$rate)), 'check_rate', '99.5%', '>='],
            // @phpstan-ignore argument.type
            'rps()' => [static fn (int|string ...$rps): string => self::threshold(Threshold::rps(...$rps)), 'rps', 50, '>='],
            // @phpstan-ignore argument.type
            'requests()' => [static fn (int|string ...$count): string => self::threshold(Threshold::requests(...$count)), 'requests', 1000, '>='],
            // @phpstan-ignore argument.type
            'iterations()' => [static fn (int|string ...$count): string => self::threshold(Threshold::iterations(...$count)), 'iterations', 1000, '>='],
        ];
    }

    /**
     * @param \Closure(int|string...): string $written What the call writes into the definition.
     */
    #[DataProvider('methods')]
    public function testMeaningWithAndWithoutAWord(\Closure $written, string $metric, int|string $value, string $plain): void
    {
        $this->assertSame("{$metric} {$plain} {$value}", $written($value));
        foreach (self::WORDS as $word => $operator) {
            $this->assertSame("{$metric} {$operator} {$value}", $written(...[$word => $value]), $word);
        }
    }

    /**
     * @param \Closure(int|string...): string $written
     */
    #[DataProvider('methods')]
    public function testMessagesNameTheWordsInTheSameOrder(\Closure $written, string $metric, int|string $value): void
    {
        foreach ([
            'takes only one of below:, atMost:, above:, atLeast: or exactly:, got below:, atLeast: and exactly:' => ['exactly' => $value, 'atLeast' => $value, 'below' => $value],
            'needs one of below:, atMost:, above:, atLeast: or exactly:' => [],
        ] as $message => $words) {
            try {
                $written(...$words);
                $this->fail('accepted');
            } catch (ConfigException $e) {
                $this->assertStringEndsWith('() ' . $message, $e->getMessage());
            }
        }
    }

    private static function countCheck(Step $step): string
    {
        $checks = $step->toArray()['checks'] ?? null;
        self::assertIsArray($checks);
        self::assertIsArray($checks[0] ?? null);
        self::assertIsString($checks[0]['count'] ?? null);

        return 'count ' . $checks[0]['count'];
    }

    private static function threshold(Threshold $threshold): string
    {
        $thresholds = VoltTest::create('T')->thresholds([$threshold])->toArray()['thresholds'] ?? null;
        self::assertIsArray($thresholds);
        self::assertIsString($thresholds[0] ?? null);

        return $thresholds[0];
    }
}
