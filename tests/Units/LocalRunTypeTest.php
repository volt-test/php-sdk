<?php

namespace Tests\Units;

use PHPUnit\Framework\TestCase;
use Tests\Support\TestableProcessManager;
use VoltTest\Exceptions\ErrorHandler;
use VoltTest\VoltTest;

/**
 * run() is typed Result, so its properties read with no narrowing. PHPStan analyses this file:
 * widening the return type (to ?Result or a union) fails `composer analyze` here.
 */
class LocalRunTypeTest extends TestCase
{
    // samples/ from volt-test/contract v0.10.0, unchanged.
    private const SAMPLE = __DIR__ . '/files/contract-v0.10.0/samples/passed/result.json';

    protected function tearDown(): void
    {
        ErrorHandler::unregister();
        parent::tearDown();
    }

    public function testRunResultReadsWithoutNarrowing(): void
    {
        $test = VoltTest::create('T');
        $test->scenario('Browse')->step('Home')->get('https://example.com/');
        $processManager = new TestableProcessManager();
        $processManager->setMockOutput((string) file_get_contents(self::SAMPLE));
        (new \ReflectionProperty(VoltTest::class, 'processManager'))->setValue($test, $processManager);

        $result = $test->run();

        $this->assertSame('51.679ms', (string) $result->summary->p95);
        $this->assertTrue($result->passed());
    }
}
