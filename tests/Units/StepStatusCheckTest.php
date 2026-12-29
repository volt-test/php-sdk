<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\DefinitionJson;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\OnFail;
use VoltTest\Step;
use VoltTest\VoltTest;

class StepStatusCheckTest extends TestCase
{
    private const URL = 'https://example.com/';

    // Every check method with arguments it accepts.
    private const CHECK_CALLS = [
        'checkStatus' => [200],
        'checkStatusNot' => [500],
        'checkStatusBetween' => [200, 299],
        'checkHeader' => ['X-Id', '1'],
        'checkHeaderContains' => ['X-Id', '1'],
        'checkHeaderExists' => ['X-Id'],
        'checkHeaderMatches' => ['X-Id', '^1$'],
        'checkBodyEquals' => ['ok'],
        'checkBodyContains' => ['ok'],
        'checkBodyNotContains' => ['error'],
        'checkBodyMatches' => ['^ok$'],
        'checkBodySize' => ['below' => '50kb'],
        'checkBodyEmpty' => [],
        'checkJson' => ['data.id', 1],
        'checkJsonExists' => ['data.id'],
        'checkJsonMissing' => ['error'],
        'checkJsonType' => ['data.items', 'array'],
        'checkJsonCount' => ['data.items', 'above' => 0],
        'checkJsonMatches' => ['data.slug', '^[a-z]+$'],
        'checkJsonContains' => ['data.tags', 'sale'],
        'checkHtmlExists' => ['h1'],
        'checkHtmlText' => ['h1', 'Sale'],
        'checkResponseTime' => ['below' => '500ms'],
        'checkFinalUrl' => ['https://example.com/cart'],
        'checkFinalUrlContains' => ['/cart'],
        'checkFinalUrlMatches' => ['/cart$'],
        'checkCookieExists' => ['session'],
    ];

    public function testOnFailValues(): void
    {
        $this->assertSame(
            ['Record' => 'record', 'Fail' => 'fail', 'Abort' => 'abort'],
            array_column(array_map(static fn (OnFail $c): array => [$c->name, $c->value], OnFail::cases()), 1, 0)
        );
    }

    public function testCheckStatusWritesIn(): void
    {
        $this->assertSame(
            [
                ['type' => 'status', 'in' => [200]],
                ['type' => 'status', 'in' => [200, 201]],
            ],
            $this->checks($this->step()->checkStatus(200)->checkStatus([200, 201]))
        );
    }

    public function testCheckStatusNotWritesNotIn(): void
    {
        $this->assertSame(
            [['type' => 'status', 'not_in' => [500, 502]]],
            $this->checks($this->step()->checkStatusNot([500, 502]))
        );
        $this->assertSame(
            [['type' => 'status', 'not_in' => [500]]],
            $this->checks($this->step()->checkStatusNot(500))
        );
    }

    public function testCheckStatusBetweenWritesBothEnds(): void
    {
        $this->assertSame(
            [
                ['type' => 'status', 'between' => [200, 299]],
                ['type' => 'status', 'between' => [204, 204]],
            ],
            $this->checks($this->step()->checkStatusBetween(200, 299)->checkStatusBetween(204, 204))
        );
    }

    public function testNamedCheckStatusWritesTheName(): void
    {
        $this->assertSame(
            [['type' => 'status', 'in' => [200], 'name' => 'ok']],
            $this->checks($this->step()->checkStatus(200, name: 'ok'))
        );
    }

    public function testOnFailIsWrittenOnlyWhenNotTheStatusDefault(): void
    {
        $step = $this->step()
            ->checkStatus(200, onFail: OnFail::Fail)
            ->checkStatusNot(500, onFail: OnFail::Record)
            ->checkStatusBetween(200, 299, name: 'ok', onFail: OnFail::Abort);

        $this->assertSame(
            [
                ['type' => 'status', 'in' => [200]],
                ['type' => 'status', 'not_in' => [500], 'on_fail' => 'record'],
                ['type' => 'status', 'between' => [200, 299], 'name' => 'ok', 'on_fail' => 'abort'],
            ],
            $this->checks($step)
        );
        $this->assertStringContainsString(
            '"checks":[{"type":"status","in":[200]},{"type":"status","not_in":[500],"on_fail":"record"},'
            . '{"type":"status","between":[200,299],"name":"ok","on_fail":"abort"}]',
            DefinitionJson::encode($step->toArray())
        );
    }

    public function testNamesAreWrittenAsGiven(): void
    {
        $this->assertSame(
            [['type' => 'status', 'in' => [200], 'name' => '  padded  ']],
            $this->checks($this->step()->checkStatus(200, name: '  padded  '))
        );
    }

    public function testCodeListKeysAreNotWritten(): void
    {
        $this->assertSame(
            [['type' => 'status', 'in' => [200, 201]]],
            $this->checks($this->step()->checkStatus([3 => 200, 'a' => 201]))
        );
    }

    #[DataProvider('statusCodeRange')]
    public function testStatusCodesFrom100To599(int $code, bool $accepted): void
    {
        foreach (['checkStatus', 'checkStatusNot'] as $method) {
            $step = $this->step();
            if ($accepted) {
                $step->$method($code);
                $this->assertCount(1, $this->checks($step));

                continue;
            }

            try {
                $step->$method($code);
                $this->fail($method . ' accepted ' . $code);
            } catch (ConfigException $e) {
                $this->assertSame(
                    "step 'Home': " . $method . '() takes HTTP status codes from 100 to 599, got ' . $code,
                    $e->getMessage()
                );
            }
        }
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function statusCodeRange(): array
    {
        return [
            'code 99' => [99, false],
            'code 100' => [100, true],
            'code 599' => [599, true],
            'code 600' => [600, false],
            'code 0' => [0, false],
            'negative' => [-200, false],
        ];
    }

    /**
     * @param callable(Step): mixed $call
     */
    #[DataProvider('refusals')]
    public function testRefusalsNameTheStep(callable $call, string $message): void
    {
        $step = $this->step();

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Home': " . $message);

        $call($step);
    }

    /**
     * @return array<string, array{callable(Step): mixed, string}>
     */
    public static function refusals(): array
    {
        return [
            'status 600' => [
                static fn (Step $s) => $s->checkStatus(600),
                'checkStatus() takes HTTP status codes from 100 to 599, got 600',
            ],
            'status 99' => [
                static fn (Step $s) => $s->checkStatus(99),
                'checkStatus() takes HTTP status codes from 100 to 599, got 99',
            ],
            'code in a list' => [
                static fn (Step $s) => $s->checkStatus([200, 600]),
                'checkStatus() takes HTTP status codes from 100 to 599, got 600',
            ],
            'empty list' => [
                static fn (Step $s) => $s->checkStatus([]),
                'checkStatus() needs at least one status code',
            ],
            'empty list, not in' => [
                static fn (Step $s) => $s->checkStatusNot([]),
                'checkStatusNot() needs at least one status code',
            ],
            'string code' => [
                static fn (Step $s) => $s->checkStatus(['200']),
                "checkStatus() takes status codes as ints, got string '200'",
            ],
            'float code' => [
                static fn (Step $s) => $s->checkStatus([200.0]),
                'checkStatus() takes status codes as ints, got float 200.0',
            ],
            'bool code' => [
                static fn (Step $s) => $s->checkStatus([true]),
                'checkStatus() takes status codes as ints, got bool true',
            ],
            'between low above high' => [
                static fn (Step $s) => $s->checkStatusBetween(500, 200),
                'checkStatusBetween() needs low <= high, got 500 and 200',
            ],
            'between out of range' => [
                static fn (Step $s) => $s->checkStatusBetween(200, 600),
                'checkStatusBetween() takes HTTP status codes from 100 to 599, got 600',
            ],
            'between low out of range' => [
                static fn (Step $s) => $s->checkStatusBetween(0, 299),
                'checkStatusBetween() takes HTTP status codes from 100 to 599, got 0',
            ],
            'duplicate name' => [
                static fn (Step $s) => $s->checkStatus(200, name: 'ok')->checkStatusNot(500, name: 'ok'),
                'checkStatusNot(): the label "ok" is already used by checks[0]; set a name: that is unique in the step',
            ],
            'duplicate derived label' => [
                static fn (Step $s) => $s->checkStatus(200)->checkStatus(201)->checkStatus(200, onFail: OnFail::Abort),
                'checkStatus(): the label "status in [200]" is already used by checks[0]; set a name: that is unique in the step',
            ],
            'name equal to a derived label' => [
                static fn (Step $s) => $s->checkStatus(200)->checkStatus(201, name: 'status in [200]'),
                'checkStatus(): the label "status in [200]" is already used by checks[0]',
            ],
            'derived label equal to a name' => [
                static fn (Step $s) => $s->checkStatusNot(500, name: 'status between [200,299]')->checkStatusBetween(200, 299),
                'checkStatusBetween(): the label "status between [200,299]" is already used by checks[0]',
            ],
            'empty name' => [
                static fn (Step $s) => $s->checkStatus(200, name: ''),
                'checkStatus() name: is blank; leave it out to use the derived label',
            ],
            'blank name' => [
                static fn (Step $s) => $s->checkStatusBetween(200, 299, name: " \t\u{00A0}\u{2028}"),
                'checkStatusBetween() name: is blank; leave it out to use the derived label',
            ],
            'invalid UTF-8 in a name' => [
                static fn (Step $s) => $s->checkStatusNot(500, name: "ok\xff"),
                'checkStatusNot() name: must be valid UTF-8',
            ],
            'invalid UTF-8 in a blank-looking name' => [
                static fn (Step $s) => $s->checkStatus(200, name: "\xff"),
                'checkStatus() name: must be valid UTF-8',
            ],
        ];
    }

    public function testRefusedCheckIsNotAdded(): void
    {
        $step = $this->step()->checkStatus(200);

        try {
            $step->checkStatus(200);
            $this->fail('duplicate accepted');
        } catch (ConfigException) {
        }

        $this->assertSame([['type' => 'status', 'in' => [200]]], $this->checks($step));
    }

    public function testDerivedLabelsEqualAfterTheCutAreRefused(): void
    {
        // "status in [" plus 29 codes of 4 bytes is 127 bytes; byte 128 is the first digit of
        // the 30th code, so the two labels differ only after the cut.
        $codes = range(200, 228);
        $step = $this->step()->checkStatus([...$codes, 500]);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(
            "step 'Home': checkStatus(): the label \"status in [" . implode(',', $codes) . ',5" is already used by checks[0]'
        );

        $step->checkStatus([...$codes, 501]);
    }

    public function testDerivedLabelsThatDifferBeforeTheCutAreAccepted(): void
    {
        $codes = range(200, 228);
        $step = $this->step()->checkStatus([...$codes, 500])->checkStatus([...$codes, 400]);

        $this->assertCount(2, $this->checks($step));
    }

    public function testLongNamesAreNotCut(): void
    {
        $long = str_repeat('a', 140);
        $step = $this->step()
            ->checkStatus(200, name: $long . '1')
            ->checkStatus(201, name: $long . '2');

        $this->assertSame(
            [
                ['type' => 'status', 'in' => [200], 'name' => $long . '1'],
                ['type' => 'status', 'in' => [201], 'name' => $long . '2'],
            ],
            $this->checks($step)
        );
    }

    public function testNamesAreCaseSensitive(): void
    {
        $this->assertCount(2, $this->checks($this->step()->checkStatus(200, name: 'ok')->checkStatus(200, name: 'OK')));
    }

    public function testLabelsAreCountedPerStep(): void
    {
        $this->step()->checkStatus(200);

        $this->assertCount(1, $this->checks($this->step()->checkStatus(200)));
    }

    /**
     * Every public check method takes name: and onFail:, with Fail as the default for status
     * checks and Record for the rest.
     */
    public function testEveryCheckMethodTakesNameAndOnFail(): void
    {
        $methods = array_filter(
            (new \ReflectionClass(Step::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
            static fn (\ReflectionMethod $m): bool => str_starts_with($m->getName(), 'check')
        );
        $this->assertEqualsCanonicalizing(
            array_keys(self::CHECK_CALLS),
            array_map(static fn (\ReflectionMethod $m): string => $m->getName(), $methods),
            'add a new check method to CHECK_CALLS'
        );

        foreach ($methods as $method) {
            $params = [];
            foreach ($method->getParameters() as $param) {
                $params[$param->getName()] = $param;
            }
            $where = 'Step::' . $method->getName() . '()';

            $this->assertArrayHasKey('name', $params, $where);
            $name = $params['name'];
            $this->assertSame('?string', (string) $name->getType(), $where . ' $name');
            $this->assertTrue($name->isDefaultValueAvailable(), $where . ' $name');
            $this->assertNull($name->getDefaultValue(), $where . ' $name');

            $this->assertArrayHasKey('onFail', $params, $where);
            $onFail = $params['onFail'];
            $this->assertSame(OnFail::class, (string) $onFail->getType(), $where . ' $onFail');
            $this->assertTrue($onFail->isDefaultValueAvailable(), $where . ' $onFail');
            $this->assertSame(
                str_starts_with($method->getName(), 'checkStatus') ? OnFail::Fail : OnFail::Record,
                $onFail->getDefaultValue(),
                $where . ' $onFail'
            );
            // PHP 8.5 reports a self return type as the class name.
            $this->assertContains((string) $method->getReturnType(), ['self', Step::class], $where);
        }
    }

    /**
     * @return iterable<string, array{string, array<int|string, int|string>}>
     */
    public static function checkCalls(): iterable
    {
        foreach (self::CHECK_CALLS as $method => $arguments) {
            yield $method => [$method, $arguments];
        }
    }

    /**
     * @param array<int|string, int|string> $arguments
     */
    #[DataProvider('checkCalls')]
    public function testEveryCheckMethodWritesNameAndOnFail(string $method, array $arguments): void
    {
        $step = $this->step();
        $step->$method(...$arguments, name: 'my check', onFail: OnFail::Abort);

        $check = $this->checks($step)[0];
        $this->assertIsArray($check);
        $this->assertSame(['my check', 'abort'], [$check['name'] ?? null, $check['on_fail'] ?? null]);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Home': {$method}() name: is blank; leave it out to use the derived label");
        $step->$method(...$arguments, name: ' ');
    }

    public function testDefinitionKeepsSchemaVersion(): void
    {
        $test = VoltTest::create('Checks');

        try {
            $test->scenario('Browse')->step('Home')->get(self::URL)->checkStatus(200)->checkStatusBetween(200, 299, name: 'ok');
            $json = json_decode($test->toJson(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            ErrorHandler::unregister();
        }
        $this->assertIsArray($json);
        $this->assertSame('2.0', $json['schema_version']);
    }

    private function step(): Step
    {
        return (new Step('Home'))->get(self::URL);
    }

    /**
     * @return array<mixed>
     */
    private function checks(Step $step): array
    {
        $checks = $step->toArray()['checks'] ?? null;
        $this->assertIsArray($checks);

        return $checks;
    }
}
