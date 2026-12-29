<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Step;

/**
 * The keys a step writes, as the 2.0 definition format expects them.
 */
class StepFormatTest extends TestCase
{
    private const URL = 'https://example.com/';

    public function testStepWithoutChecksOrExtractorsWritesOnlyNameAndRequest(): void
    {
        $step = (new Step('Home'))->get(self::URL);

        $this->assertSame(
            ['name' => 'Home', 'request' => ['method' => 'GET', 'url' => self::URL]],
            $step->toArray()
        );
    }

    public function testStepNeverWritesValidateOrHeader(): void
    {
        $step = (new Step('Home'))
            ->get(self::URL)
            ->header('Authorization', 'Bearer abc')
            ->extractHeader('id', 'X-Id')
            ->checkStatus(200, name: 'ok');

        $array = $step->toArray();
        $request = $array['request'];
        $this->assertIsArray($request);

        $this->assertSame(['name', 'request', 'extract', 'checks'], array_keys($array));
        $this->assertSame(['method', 'url', 'headers'], array_keys($request));
        $this->assertStringNotContainsString('"validate"', $this->json($step));
        $this->assertStringNotContainsString('"header":', $this->json($step));
    }

    public function testHeadersAreAJsonObject(): void
    {
        $step = (new Step('Home'))->get(self::URL)->header('0', 'zero');

        $this->assertStringContainsString('"headers":{"0":"zero"}', $this->json($step));
    }

    public function testChecksOnlyAfterACheck(): void
    {
        $withoutCheck = (new Step('Home'))->get(self::URL)->extractCookie('sid', 'sid');

        $this->assertArrayNotHasKey('checks', $withoutCheck->toArray());
        $this->assertArrayHasKey('checks', $withoutCheck->checkStatus(200, name: 'ok')->toArray());
    }

    public function testExtractOnlyWhenNotEmpty(): void
    {
        $step = (new Step('Home'))->get(self::URL)->checkStatus(200, name: 'ok');

        $this->assertArrayNotHasKey('extract', $step->toArray());
        $this->assertArrayHasKey('extract', $step->extractJson('id', 'data.id')->toArray());
    }

    public function testStepWithoutBodyWritesNoBodyKeys(): void
    {
        $this->assertSame(['method' => 'POST', 'url' => self::URL], $this->request((new Step('Post'))->post(self::URL)));
    }

    public function testCheckStatusWritesAStatusCheck(): void
    {
        $step = (new Step('Home'))->get(self::URL)->checkStatus(200, name: 'ok')->checkStatus(201, name: 'created');

        $this->assertSame(
            [
                ['type' => 'status', 'in' => [200], 'name' => 'ok'],
                ['type' => 'status', 'in' => [201], 'name' => 'created'],
            ],
            $step->toArray()['checks']
        );
    }

    #[DataProvider('blankNames')]
    public function testBlankStatusCheckNameIsRefused(string $name): void
    {
        $step = (new Step('Home'))->get(self::URL);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage("step 'Home': checkStatus() name: is blank; leave it out to use the derived label");

        $step->checkStatus(404, name: $name);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blankNames(): array
    {
        return ['empty' => [''], 'spaces' => ['  '], 'tab' => ["\t"]];
    }

    public function testStatusCheckWithoutANameWritesNoName(): void
    {
        $step = (new Step('Home'))->get(self::URL)->checkStatus(404);

        $this->assertSame([['type' => 'status', 'in' => [404]]], $step->toArray()['checks']);
    }

    #[DataProvider('statusCodes')]
    public function testCheckStatusTakesCodesFrom100To599(int $code, bool $accepted): void
    {
        $step = (new Step('Home'))->get(self::URL);

        if (! $accepted) {
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage("step 'Home': checkStatus() takes HTTP status codes from 100 to 599, got " . $code);
        }

        $step->checkStatus($code, name: 'ok');

        $this->assertSame([['type' => 'status', 'in' => [$code], 'name' => 'ok']], $step->toArray()['checks']);
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function statusCodes(): array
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

    #[DataProvider('duplicateLabels')]
    public function testDuplicateStatusCheckLabelInAStepIsRefused(?string $firstName, int $firstCode, ?string $secondName, int $secondCode, string $label): void
    {
        $step = (new Step('Home'))->get(self::URL)->checkStatus($firstCode, name: $firstName);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(sprintf(
            "step 'Home': checkStatus(): the label \"%s\" is already used by checks[0]; set a name: that is unique in the step",
            $label
        ));

        $step->checkStatus($secondCode, name: $secondName);
    }

    /**
     * @return array<string, array{?string, int, ?string, int, string}>
     */
    public static function duplicateLabels(): array
    {
        return [
            'same name' => ['ok', 200, 'ok', 201, 'ok'],
            'no names, same code' => [null, 200, null, 200, 'status in [200]'],
            'name equal to a derived label' => ['status in [200]', 201, null, 200, 'status in [200]'],
        ];
    }

    public function testDistinctStatusCheckLabelsAreAccepted(): void
    {
        $step = (new Step('Home'))->get(self::URL)
            ->checkStatus(200)
            ->checkStatus(201)
            ->checkStatus(200, name: 'ok')
            ->checkStatus(200, name: 'OK');

        $checks = $step->toArray()['checks'];
        $this->assertIsArray($checks);
        $this->assertCount(4, $checks);
    }

    public function testStatusCheckLabelsAreCountedPerStep(): void
    {
        (new Step('One'))->get(self::URL)->checkStatus(200, name: 'ok');
        $step = (new Step('Two'))->get(self::URL)->checkStatus(200, name: 'ok');

        $checks = $step->toArray()['checks'];
        $this->assertIsArray($checks);
        $this->assertCount(1, $checks);
    }

    public function testValidateStatusIsRemoved(): void
    {
        // Split so that a grep for the old name finds only UPGRADE.md.
        $this->assertFalse((new \ReflectionClass(Step::class))->hasMethod('validate' . 'Status'));
    }

    public function testHtmlExtractorWithoutAttributeLeavesItOut(): void
    {
        $this->assertSame(
            ['name' => 'Home', 'request' => ['method' => 'GET', 'url' => self::URL], 'extract' => [
                ['variable_name' => 'title', 'selector' => 'h1', 'type' => 'html'],
            ]],
            (new Step('Home'))->get(self::URL)->extractHtml('title', 'h1')->toArray()
        );
    }

    public function testHtmlExtractorWithAttributeWritesIt(): void
    {
        $this->assertSame(
            ['name' => 'Home', 'request' => ['method' => 'GET', 'url' => self::URL], 'extract' => [
                ['variable_name' => 'id', 'selector' => 'h1', 'attribute' => 'data-id', 'type' => 'html'],
            ]],
            (new Step('Home'))->get(self::URL)->extractHtml('id', 'h1', 'data-id')->toArray()
        );
    }

    /**
     * @return array<mixed>
     */
    private function request(Step $step): array
    {
        $request = $step->toArray()['request'];
        $this->assertIsArray($request);

        return $request;
    }

    private function json(Step $step): string
    {
        return json_encode($step->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
