<?php

namespace Tests\Support;

use VoltTest\VoltTest;

final class FakeCloud
{
    private const RECEIPT = __DIR__ . '/../Units/files/cloud/receipt.json';

    /**
     * A test named Checkout and its fake engine, which answers dispatch(). Then give $engine what the
     * next call reads, with setMockOutput() and setMockExitCode().
     *
     * @return array{VoltTest, TestableProcessManager}
     */
    public static function test(): array
    {
        $engine = new TestableProcessManager();
        $engine->setMockEngineVersion(0, '{"engine_version":"9.9.9","protocol_version":3,"supported_schema_versions":["1","2.0"]}');
        $engine->setMockOutput((string) file_get_contents(self::RECEIPT));
        $test = VoltTest::create('Checkout');
        $test->scenario('Buyer')->step('Home')->get('https://example.com/');
        // As Engine::at() would, for an engine that is a PHP script.
        (fn () => $this->processManager = $engine)->call($test);

        return [$test, $engine];
    }
}
