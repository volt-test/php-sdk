<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VoltTest\Exceptions\ConfigException;
use VoltTest\Extractors\HtmlExtractor;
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
            ->extractFromHeader('id', 'X-Id')
            ->validateStatus('ok', 200);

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

    public function testChecksOnlyAfterValidateStatus(): void
    {
        $withoutCheck = (new Step('Home'))->get(self::URL)->extractFromCookie('sid', 'sid');

        $this->assertArrayNotHasKey('checks', $withoutCheck->toArray());
        $this->assertArrayHasKey('checks', $withoutCheck->validateStatus('ok', 200)->toArray());
    }

    public function testExtractOnlyWhenNotEmpty(): void
    {
        $step = (new Step('Home'))->get(self::URL)->validateStatus('ok', 200);

        $this->assertArrayNotHasKey('extract', $step->toArray());
        $this->assertArrayHasKey('extract', $step->extractFromJson('id', 'data.id')->toArray());
    }

    public function testEmptyBodyIsLeftOut(): void
    {
        $this->assertArrayNotHasKey('body', $this->request((new Step('Post'))->post(self::URL)));
        $this->assertSame(
            ['method' => 'POST', 'url' => self::URL, 'headers' => ['Content-Type' => 'text/plain'], 'body' => 'x'],
            $this->decoded((new Step('Post'))->post(self::URL, 'x')->header('Content-Type', 'text/plain'))['request']
        );
    }

    public function testValidateStatusWritesAStatusCheck(): void
    {
        $step = (new Step('Home'))->get(self::URL)->validateStatus('ok', 200)->validateStatus('created', 201);

        $this->assertSame(
            [
                ['type' => 'status', 'in' => [200], 'name' => 'ok'],
                ['type' => 'status', 'in' => [201], 'name' => 'created'],
            ],
            $step->toArray()['checks']
        );
    }

    #[DataProvider('blankNames')]
    public function testBlankStatusCheckNameIsLeftOut(string $name): void
    {
        $step = (new Step('Home'))->get(self::URL)->validateStatus($name, 404);

        $this->assertSame([['type' => 'status', 'in' => [404]]], $step->toArray()['checks']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function blankNames(): array
    {
        return ['empty' => [''], 'spaces' => ['  '], 'tab' => ["\t"]];
    }

    #[DataProvider('statusCodes')]
    public function testValidateStatusTakesCodesFrom100To599(int $code, bool $accepted): void
    {
        $step = (new Step('Home'))->get(self::URL);

        if (! $accepted) {
            $this->expectException(ConfigException::class);
            $this->expectExceptionMessage('validateStatus() takes an HTTP status code from 100 to 599, got ' . $code);
        }

        $step->validateStatus('ok', $code);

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
    public function testDuplicateStatusCheckLabelInAStepIsRefused(string $firstName, int $firstCode, string $secondName, int $secondCode, string $label): void
    {
        $step = (new Step('Home'))->get(self::URL)->validateStatus($firstName, $firstCode);

        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage(sprintf('Step "Home" already has a status check labelled "%s"', $label));

        $step->validateStatus($secondName, $secondCode);
    }

    /**
     * @return array<string, array{string, int, string, int, string}>
     */
    public static function duplicateLabels(): array
    {
        return [
            'same name' => ['ok', 200, 'ok', 201, 'ok'],
            'blank names, same code' => ['', 200, ' ', 200, 'status in [200]'],
            'name equal to a derived label' => ['status in [200]', 201, '', 200, 'status in [200]'],
        ];
    }

    public function testDistinctStatusCheckLabelsAreAccepted(): void
    {
        $step = (new Step('Home'))->get(self::URL)
            ->validateStatus('', 200)
            ->validateStatus('', 201)
            ->validateStatus('ok', 200)
            ->validateStatus('OK', 200);

        $checks = $step->toArray()['checks'];
        $this->assertIsArray($checks);
        $this->assertCount(4, $checks);
    }

    public function testStatusCheckLabelsAreCountedPerStep(): void
    {
        (new Step('One'))->get(self::URL)->validateStatus('ok', 200);
        $step = (new Step('Two'))->get(self::URL)->validateStatus('ok', 200);

        $checks = $step->toArray()['checks'];
        $this->assertIsArray($checks);
        $this->assertCount(1, $checks);
    }

    public function testHtmlExtractorWithoutAttributeLeavesItOut(): void
    {
        $this->assertSame(
            ['variable_name' => 'title', 'selector' => 'h1', 'type' => 'html'],
            (new HtmlExtractor('title', 'h1'))->toArray()
        );
        $this->assertStringNotContainsString(
            'attribute',
            $this->json((new Step('Home'))->get(self::URL)->extractFromHtml('title', 'h1'))
        );
    }

    public function testHtmlExtractorWithAttributeWritesIt(): void
    {
        $this->assertSame(
            ['variable_name' => 'id', 'selector' => 'h1', 'attribute' => 'data-id', 'type' => 'html'],
            (new HtmlExtractor('id', 'h1', 'data-id'))->toArray()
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

    /**
     * @return array<string, mixed>
     */
    private function decoded(Step $step): array
    {
        $decoded = json_decode($this->json($step), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
