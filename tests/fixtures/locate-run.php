<?php

// Runs a test without engine(), as a user script does, so run() installs the engine first.
// Usage: php locate-run.php <autoload.php> <engine source> <download log> <target url>
//   engine source: the file the fake downloader copies, in place of GitHub
//   download log:  gets one line per download
// Set COMPOSER_VENDOR_DIR to an empty temp vendor dir. Anything on stdout or stderr is what
// the SDK printed.

use VoltTest\Load\Load;
use VoltTest\Platform;
use VoltTest\Result\Result;
use VoltTest\VoltTest;

$argv = is_array($_SERVER['argv'] ?? null) ? array_map(static fn (mixed $a): string => is_string($a) ? $a : '', $_SERVER['argv']) : [];
[, $autoload, $source, $downloadLog, $url] = $argv + ['', '', '', '', ''];
require $autoload;

Platform::useDownloader(static function (string $downloadUrl, string $file) use ($source, $downloadLog): void {
    file_put_contents($downloadLog, $downloadUrl . "\n", FILE_APPEND);
    if (! copy($source, $file)) {
        throw new RuntimeException("Could not copy $source");
    }
});

$test = VoltTest::create('Located');
$test->load(Load::constant(virtualUsers: 1, duration: '1s'));
$test->scenario('Browse')->step('Home')->get($url)->thinkTime('20ms');

$result = $test->run();
if (! $result instanceof Result || ! $result->passed()) {
    exit(3);
}
