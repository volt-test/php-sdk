<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestableProcessManager;
use Tests\Units\Cloud\CloudTestCase;
use VoltTest\Exceptions\UnsupportedByEngineException;

/**
 * A 2.0 preview engine is refused by its version, whatever it says it supports; any other version
 * that supports 2.0 definitions is used.
 */
class PreviewEngineTest extends CloudTestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function previews(): array
    {
        return [
            'preview.1' => ['2.0.0-preview.1', '["1","2.0"]'],
            'preview.3' => ['2.0.0-preview.3', '["1","2.0"]'],
            'preview.10' => ['2.0.0-preview.10', '["1","2.0"]'],
            'a build made from a preview' => ['2.0.0-preview.3-dirty', '["1","2.0"]'],
            // What a preview reports without VOLTTEST_SCHEMA_PREVIEW.
            'preview.3, 2.0 switched off' => ['2.0.0-preview.3', '["1"]'],
        ];
    }

    #[DataProvider('previews')]
    public function testRunAndEveryCloudCallRefuseAPreview(string $version, string $supported): void
    {
        $manager = self::reporting(json_encode($version, JSON_THROW_ON_ERROR), $supported);
        $test = $this->test($manager);
        $client = $test->cloud(self::KEY);
        $run = $this->cloudRun($manager);

        foreach ([$test->run(...), $client->dispatch(...), $run->status(...), $run->wait(...)] as $call) {
            $this->assertStringStartsWith(
                "The engine at /opt/volt-test (version {$version}) is a 2.0 preview, which is too old for this SDK.",
                $this->refusal($manager, $call)
            );
        }
    }

    /**
     * The engine_version value as JSON, or null for a report without one.
     *
     * @return array<string, array{string|null}>
     */
    public static function usedVersions(): array
    {
        return [
            '2.0.0' => ['"2.0.0"'],
            '2.0.1' => ['"2.0.1"'],
            'a 2.0 beta' => ['"2.0.0-beta.1"'],
            'another suffix' => ['"2.0.0-rc.1"'],
            'a preview of a later version' => ['"2.1.0-preview.1"'],
            'a local dev build' => ['"1.2.2"'],
            'a digit before it' => ['"12.0.0-preview.2"'],
            'other separators' => ['"2-0-0-preview.2"'],
            'empty' => ['""'],
            'null' => ['null'],
            'not text' => ['2'],
            'no engine_version' => [null],
        ];
    }

    #[DataProvider('usedVersions')]
    public function testRunAndDispatchUseAnyOtherVersion(?string $version): void
    {
        $manager = self::reporting($version);
        $this->assertTrue($this->test($manager)->run()->passed());

        $manager = self::reporting($version);
        $manager->setMockOutput(self::fixture('receipt.json'));
        $this->assertSame(self::RUN_ID, $this->test($manager)->cloud(self::KEY)->dispatch()->id);
    }

    /**
     * @return array<string, array{'VOLTTEST_BINARY'|'PATH'|null, string}>
     */
    public static function places(): array
    {
        return [
            'VOLTTEST_BINARY' => [
                'VOLTTEST_BINARY',
                ' It is the binary VOLTTEST_BINARY names. SDK 2.x needs an engine that is new enough: point VOLTTEST_BINARY or Engine::at() at one, or unset VOLTTEST_BINARY.',
            ],
            'PATH' => [
                'PATH',
                ' It was found on PATH. SDK 2.x needs an engine that is new enough: upgrade or remove the engine on PATH, or point VOLTTEST_BINARY or Engine::at() at one that works.',
            ],
            'Engine::at()' => [
                null,
                ' SDK 2.x needs an engine that is new enough. If Engine::at() names this one, point it at one that works or leave engine() out, so the SDK finds or installs one. '
                    . 'Otherwise the SDK installed it: delete the file and run your script again.',
            ],
        ];
    }

    /**
     * @param 'VOLTTEST_BINARY'|'PATH'|null $foundIn
     */
    #[DataProvider('places')]
    public function testTheMessageSaysWhatToDoWhereTheEngineWasFound(?string $foundIn, string $fix): void
    {
        $manager = self::reporting('"2.0.0-preview.3"', foundIn: $foundIn);
        $test = $this->test($manager);
        $client = $test->cloud(self::KEY);

        foreach ([$test->run(...), $client->dispatch(...)] as $call) {
            $this->assertSame(
                'The engine at /opt/volt-test (version 2.0.0-preview.3) is a 2.0 preview, which is too old for this SDK.' . $fix . self::oldestVersion(),
                $this->refusal($manager, $call)
            );
        }
    }

    // --- helpers ---

    /**
     * @param string|null $version the engine_version value as JSON, or null for none
     * @param 'VOLTTEST_BINARY'|'PATH'|null $foundIn
     */
    private static function reporting(?string $version, string $supported = '["1","2.0"]', ?string $foundIn = null): TestableProcessManager
    {
        $manager = new TestableProcessManager('/opt/volt-test', $foundIn);
        $manager->setMockEngineVersion(0, '{' . ($version === null ? '' : '"engine_version":' . $version . ',')
            . '"protocol_version":3,"supported_schema_versions":' . $supported . '}');

        return $manager;
    }

    /**
     * @param \Closure(): mixed $call
     */
    private function refusal(TestableProcessManager $manager, \Closure $call): string
    {
        try {
            $call();
        } catch (UnsupportedByEngineException $e) {
            $this->assertFalse($manager->wasProcessStarted());

            return $e->getMessage();
        }
        $this->fail('A 2.0 preview was used');
    }
}
