<?php

namespace Tests\Support;

use VoltTest\Cloud\CloudRun;
use VoltTest\VoltTest;

/**
 * A run on the fake engine that writes progress events, for the tests of the line on stderr. Used by
 * the scripts those tests start, because there is no line in a PHPUnit process.
 */
final class LiveRun
{
    /** The fake engine's document for a run that passed, and the text run() prints for it. */
    public const DOCUMENT = __DIR__ . '/../Units/files/result/printed/passed.json';

    public const TEXT = __DIR__ . '/../Units/files/result/printed/passed.txt';

    private const CLOUD_FILES = __DIR__ . '/../Units/files/cloud/';

    /**
     * A test named Checkout, whose fake engine writes the started event of a load of $seconds, does
     * $steps and then writes the document.
     *
     * @param list<array<string, string|int>> $steps see fake-engine.php
     * @param string|null $signals a folder for the signal mode of fake-engine.php
     */
    public static function test(int $seconds, array $steps = [], int $exitCode = 0, ?string $signals = null): VoltTest
    {
        $manager = new TestableProcessManager();
        $manager->setMockSteps([
            ['stderr' => self::event('started', ['load' => ['duration_ms' => $seconds * 1000, 'stop_grace_ms' => 30000]])],
            ...$steps,
            ['stdout' => $exitCode === 2 ? '' : (string) file_get_contents(self::DOCUMENT)],
        ]);
        $manager->setMockExitCode($exitCode);
        self::stopsOnASignal($manager, $signals, self::DOCUMENT);
        $test = VoltTest::create('Checkout');
        $test->scenario('Buyer')->step('Home')->get('http://127.0.0.1:9/');
        // As Engine::at() would, for an engine that is a PHP script.
        (fn () => $this->processManager = $manager)->call($test);

        return $test;
    }

    /**
     * A started cloud run of a test named Checkout. Its wait() reads what the fake engine writes: $steps,
     * and then the document $file.
     *
     * @param list<array<string, string|int>> $steps see fake-engine.php
     * @param string|null $signals a folder for the signal mode of fake-engine.php
     */
    public static function cloud(array $steps, string $file = 'document-completed-passed.json', int $exitCode = 0, ?string $signals = null): CloudRun
    {
        [$test, $engine] = FakeCloud::test();
        $run = $test->cloud('vt_key')->dispatch();
        $engine->setMockSteps([...$steps, ['stdout' => (string) file_get_contents(self::CLOUD_FILES . $file)]]);
        $engine->setMockExitCode($exitCode);
        self::stopsOnASignal($engine, $signals, self::CLOUD_FILES . $file);

        return $run;
    }

    private static function stopsOnASignal(TestableProcessManager $engine, ?string $signals, string $document): void
    {
        if ($signals !== null) {
            $engine->setMockScript([
                'signal_file' => $signals . '/signals',
                'on_signal' => [['sleep_ms' => 500], ['stdout' => (string) file_get_contents($document)]],
            ]);
        }
    }

    /**
     * Fills stderr until not one byte more fits.
     */
    public static function fillStderr(): void
    {
        stream_set_blocking(STDERR, false);
        foreach ([4096, 1] as $bytes) {
            // Silenced: PHP reports a write that doesn't fit. A terminal can take a little more after a while.
            for ($full = 0; $full < 50; $full = @fwrite(STDERR, str_repeat('x', $bytes)) > 0 ? 0 : $full + 1) {
                usleep($full * 10);
            }
        }
        stream_set_blocking(STDERR, true);
    }

    /**
     * @param array<string, mixed> $fields
     */
    public static function event(string $name, array $fields): string
    {
        return json_encode(['event' => $name] + $fields, JSON_THROW_ON_ERROR) . "\n";
    }

    public static function window(int $users, int $requests, int $failed): string
    {
        return self::event('window', [
            'window_start' => '2027-01-01T20:00:00Z',
            'window_end' => '2027-01-01T20:00:01Z',
            'phase' => 'load',
            'active_virtual_users' => $users,
            'total_requests' => $requests,
            'failed_requests' => $failed,
            'requests_per_second' => $requests,
            'error_rate' => 0,
        ]);
    }

    public static function log(string $message): string
    {
        return self::event('log', ['message' => $message]);
    }
}
