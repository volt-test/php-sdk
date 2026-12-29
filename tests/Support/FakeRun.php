<?php

namespace Tests\Support;

use VoltTest\VoltTest;

final class FakeRun
{
    /**
     * A test named Checkout whose run() starts the fake engine, which ends with this exit code and
     * writes $document to stdout.
     */
    public static function test(string $document, int $exitCode = 1): VoltTest
    {
        $manager = new TestableProcessManager();
        $manager->setMockOutput($document);
        $manager->setMockExitCode($exitCode);
        $test = VoltTest::create('Checkout');
        $test->scenario('Buyer')->step('Home')->get('http://127.0.0.1:9/');
        // As Engine::at() would, for an engine that is a PHP script.
        (fn () => $this->processManager = $manager)->call($test);

        return $test;
    }
}
