<?php

namespace Tests\Units;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestableProcessManager;
use Tests\Units\Cloud\CloudTestCase;
use VoltTest\Exceptions\UnsupportedByEngineException;

/**
 * A 2.0 preview engine that says it supports 2.0 definitions but keeps cookies and extracted
 * values between iterations is refused by its version; any other version is used.
 */
class OldPreviewEngineTest extends CloudTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function refusedVersions(): array
    {
        return ['preview.0' => ['2.0.0-preview.0'], 'preview.1' => ['2.0.0-preview.1'], 'preview.2' => ['2.0.0-preview.2']];
    }

    #[DataProvider('refusedVersions')]
    public function testRunAndEveryCloudCallRefuseAnOlderPreview(string $version): void
    {
        $manager = self::reporting(json_encode($version, JSON_THROW_ON_ERROR));
        $test = $this->test($manager);
        $client = $test->cloud(self::KEY);
        $run = $this->cloudRun($manager);

        foreach ([$test->run(...), $client->dispatch(...), $run->status(...), $run->wait(...)] as $call) {
            $this->assertStringStartsWith(
                "The engine at /opt/volt-test (version {$version}) is too old for this SDK: it keeps cookies and extracted values "
                    . 'from one iteration to the next, and 2.0 tests start every iteration as a new visitor.',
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
            'preview.3' => ['"2.0.0-preview.3"'],
            'preview.10' => ['"2.0.0-preview.10"'],
            'preview.20' => ['"2.0.0-preview.20"'],
            '2.0.0' => ['"2.0.0"'],
            '2.0.1' => ['"2.0.1"'],
            '2.1.0-preview.1' => ['"2.1.0-preview.1"'],
            'a local dev build' => ['"1.2.2"'],
            // Only the exact text of an older preview is refused.
            'a number after it' => ['"2.0.0-preview.2.1"'],
            'text after it' => ['"2.0.0-preview.2-dirty"'],
            'a line feed after it' => ['"2.0.0-preview.2\n"'],
            'a digit before it' => ['"12.0.0-preview.2"'],
            'a v before it' => ['"v2.0.0-preview.2"'],
            'other separators' => ['"2-0-0-preview.2"'],
            'no number' => ['"2.0.0-preview."'],
            'a number too big for an int' => ['"2.0.0-preview.99999999999999999999"'],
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
                ' It is the binary VOLTTEST_BINARY names: point VOLTTEST_BINARY or Engine::at() at a newer engine, or unset VOLTTEST_BINARY.',
            ],
            'PATH' => [
                'PATH',
                ' It was found on PATH: replace or remove it there, or point VOLTTEST_BINARY or Engine::at() at a newer engine.',
            ],
            'Engine::at()' => [
                null,
                ' If Engine::at() names this one, point it at a newer engine or leave engine() out, so the SDK finds or installs one. '
                    . 'If the SDK installed it, delete the file and the next run() installs it again.',
            ],
        ];
    }

    /**
     * @param 'VOLTTEST_BINARY'|'PATH'|null $foundIn
     */
    #[DataProvider('places')]
    public function testTheMessageSaysWhatToDoWhereTheEngineWasFound(?string $foundIn, string $fix): void
    {
        $manager = self::reporting('"2.0.0-preview.2"', $foundIn);
        $test = $this->test($manager);
        $client = $test->cloud(self::KEY);

        foreach ([$test->run(...), $client->dispatch(...)] as $call) {
            $this->assertSame(
                'The engine at /opt/volt-test (version 2.0.0-preview.2) is too old for this SDK: it keeps cookies and extracted values '
                    . 'from one iteration to the next, and 2.0 tests start every iteration as a new visitor.' . $fix . self::oldestVersion(),
                $this->refusal($manager, $call)
            );
        }
    }

    // --- helpers ---

    /**
     * @param string|null $version the engine_version value as JSON, or null for none
     * @param 'VOLTTEST_BINARY'|'PATH'|null $foundIn
     */
    private static function reporting(?string $version, ?string $foundIn = null): TestableProcessManager
    {
        $manager = new TestableProcessManager('/opt/volt-test', $foundIn);
        $manager->setMockEngineVersion(0, '{' . ($version === null ? '' : '"engine_version":' . $version . ',')
            . '"protocol_version":3,"supported_schema_versions":["1","2.0"]}');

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
        $this->fail('An older 2.0 preview was used');
    }
}
